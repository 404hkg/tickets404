<?php

namespace HiEvents\Services\Domain\Ferry;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\Helper\Url;
use HiEvents\Mail\Ferry\FerryWaitlistMail;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FerryWaitlistService
{
    private const OFFER_DURATION_HOURS = 12;

    public function __construct(
        private readonly EventRepositoryInterface $eventRepository,
    ) {}

    public function join(int $eventId, int $sailingId, array $attendeeShortIds, string $preference): array
    {
        return DB::transaction(function () use ($eventId, $sailingId, $attendeeShortIds, $preference) {
            $sailing = $this->lockSailing($eventId, $sailingId);
            $this->assertSailingVisible($eventId, $sailing);
            $this->assertNotDeparted($eventId, $sailing);
            $attendees = $this->eligibleAttendees($eventId, $sailing, $attendeeShortIds);

            if ($attendees->isEmpty() || $attendees->count() !== count(array_unique($attendeeShortIds))) {
                abort(404);
            }

            if ($attendees->pluck('order_id')->unique()->count() !== 1) {
                throw ValidationException::withMessages([
                    'attendee_short_ids' => __('Attendees must belong to the same order.'),
                ]);
            }
            if (trim((string) $attendees->first()->order_email) === '') {
                throw ValidationException::withMessages([
                    'attendee_short_ids' => __('The order needs a contact email to join the ferry waitlist.'),
                ]);
            }

            if ($this->availableSeatsLocked($eventId, $sailing) > 0) {
                throw ValidationException::withMessages([
                    'sailing_id' => __('The selected ferry sailing is not full.'),
                ]);
            }

            $attendeeIds = $attendees->pluck('id')->map(fn ($id) => (int) $id)->all();
            $existing = DB::table('ferry_waitlist_entries')
                ->where('event_id', $eventId)
                ->where('ferry_sailing_id', $sailingId)
                ->whereIn('status', ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST', 'PAUSED'])
                ->lockForUpdate()
                ->get(['attendee_ids']);
            foreach ($existing as $entry) {
                if (array_intersect($attendeeIds, json_decode($entry->attendee_ids, true) ?? [])) {
                    throw ValidationException::withMessages([
                        'attendee_short_ids' => __('An attendee is already on this sailing waitlist.'),
                    ]);
                }
            }

            $manageToken = Str::random(64);
            $position = $this->nextPosition($sailingId);
            $id = DB::table('ferry_waitlist_entries')->insertGetId([
                'event_id' => $eventId,
                'ferry_sailing_id' => $sailingId,
                'order_id' => $attendees->first()->order_id,
                'attendee_ids' => json_encode($attendeeIds),
                'email' => $attendees->first()->order_email,
                'token_hash' => hash('sha256', $manageToken),
                'manage_token_encrypted' => Crypt::encryptString($manageToken),
                'preference' => $preference,
                'status' => 'WAITING',
                'position' => $position,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $queuePosition = $this->queuePosition($sailingId, $position, $id);
            $this->queueEmail(
                DB::table('ferry_waitlist_entries')->where('id', $id)->first(),
                $sailing,
                'JOINED',
                null,
                $queuePosition,
            );

            return ['id' => $id, 'position' => $queuePosition, 'manage_token' => $manageToken];
        });
    }

    public function joinFromCheckout(int $eventId, int $sailingId, int $orderId, array $attendeeIds, string $preference): ?int
    {
        if ($attendeeIds === []) {
            return null;
        }

        return DB::transaction(function () use ($eventId, $sailingId, $orderId, $attendeeIds, $preference) {
            $sailing = $this->lockSailing($eventId, $sailingId);
            $this->assertSailingVisible($eventId, $sailing);
            $this->assertNotDeparted($eventId, $sailing);
            $attendees = FerryBookingRepository::activeBookingsQuery($eventId)
                ->where('attendee_ferry_bookings.order_id', $orderId)
                ->where('attendee_ferry_bookings.direction', $sailing->direction)
                ->where('attendee_ferry_bookings.ferry_sailing_id', '!=', $sailingId)
                ->whereIn('attendee_ferry_bookings.attendee_id', $attendeeIds)
                ->orderBy('attendee_ferry_bookings.attendee_id')
                ->get([
                    'attendee_ferry_bookings.attendee_id',
                    'orders.email as order_email',
                ]);
            if ($attendees->count() !== count(array_unique($attendeeIds))) {
                abort(404);
            }

            $existing = DB::table('ferry_waitlist_entries')
                ->where('event_id', $eventId)
                ->where('ferry_sailing_id', $sailingId)
                ->where('order_id', $orderId)
                ->whereIn('status', ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST'])
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                if (in_array($existing->status, ['WAITING', 'EXPIRED_KEPT_FIRST'], true)) {
                    DB::table('ferry_waitlist_entries')
                        ->where('id', $existing->id)
                        ->update([
                            'attendee_ids' => json_encode($attendees->pluck('attendee_id')->map(fn ($id) => (int) $id)->all()),
                            'preference' => $preference,
                            'updated_at' => now(),
                        ]);
                }

                return $this->queuePosition($sailingId, (int) $existing->position, (int) $existing->id);
            }
            if ($this->availableSeatsLocked($eventId, $sailing) > 0) {
                return null;
            }

            $manageToken = Str::random(64);
            $position = $this->nextPosition($sailingId);
            $id = DB::table('ferry_waitlist_entries')->insertGetId([
                'event_id' => $eventId,
                'ferry_sailing_id' => $sailingId,
                'order_id' => $orderId,
                'attendee_ids' => json_encode($attendees->pluck('attendee_id')->map(fn ($id) => (int) $id)->all()),
                'email' => $attendees->first()->order_email,
                'token_hash' => hash('sha256', $manageToken),
                'manage_token_encrypted' => Crypt::encryptString($manageToken),
                'preference' => $preference,
                'status' => 'WAITING',
                'position' => $position,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $queuePosition = $this->queuePosition($sailingId, $position, $id);
            $this->queueEmail(
                DB::table('ferry_waitlist_entries')->where('id', $id)->first(),
                $sailing,
                'JOINED',
                null,
                $queuePosition,
            );

            return $queuePosition;
        });
    }

    public function leave(string $manageToken, int $eventId): void
    {
        DB::transaction(function () use ($manageToken, $eventId) {
            $entry = DB::table('ferry_waitlist_entries')->where('token_hash', hash('sha256', $manageToken))->first();
            if ($entry === null) {
                abort(404);
            }
            if ((int) $entry->event_id !== $eventId) {
                abort(404);
            }

            $sailing = $this->lockSailing((int) $entry->event_id, (int) $entry->ferry_sailing_id);
            $entry = DB::table('ferry_waitlist_entries')->where('id', $entry->id)->lockForUpdate()->first();
            $this->closeCurrentOffers((int) $entry->id, 'RELEASED');
            DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                'status' => 'LEFT',
                'updated_at' => now(),
            ]);
            $this->offerAvailableSeatsLocked((int) $entry->event_id, $sailing);
        });
    }

    public function rejoin(string $manageToken, int $eventId): array
    {
        return DB::transaction(function () use ($manageToken, $eventId) {
            $entry = DB::table('ferry_waitlist_entries')->where('token_hash', hash('sha256', $manageToken))->first();
            if ($entry === null) {
                abort(404);
            }
            if ((int) $entry->event_id !== $eventId) {
                abort(404);
            }

            $sailing = $this->lockSailing((int) $entry->event_id, (int) $entry->ferry_sailing_id);
            $entry = DB::table('ferry_waitlist_entries')->where('id', $entry->id)->lockForUpdate()->first();
            if ($entry->status !== 'PAUSED') {
                throw ValidationException::withMessages(['waitlist' => __('This waitlist entry cannot be rejoined.')]);
            }
            $this->assertNotDeparted($eventId, $sailing);

            $position = $this->nextPosition((int) $entry->ferry_sailing_id);
            DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                'position' => $position,
                'missed_offers_count' => 0,
                'status' => 'WAITING',
                'updated_at' => now(),
            ]);
            $this->offerAvailableSeatsLocked((int) $entry->event_id, $sailing);

            return ['position' => $this->queuePosition((int) $entry->ferry_sailing_id, $position, (int) $entry->id)];
        });
    }

    public function processOfferAction(string $token, int $eventId, string $action, array $selectedAttendeeShortIds = []): array
    {
        return DB::transaction(function () use ($token, $eventId, $action, $selectedAttendeeShortIds) {
            $offer = DB::table('ferry_waitlist_offers')->where('token_hash', hash('sha256', $token))->first();
            if ($offer === null) {
                abort(404);
            }
            $entry = DB::table('ferry_waitlist_entries')->where('id', $offer->ferry_waitlist_entry_id)->first() ?? abort(404);
            if ((int) $entry->event_id !== $eventId) {
                abort(404);
            }
            $sailing = $this->lockSailing((int) $entry->event_id, (int) $entry->ferry_sailing_id);
            $offer = DB::table('ferry_waitlist_offers')->where('id', $offer->id)->lockForUpdate()->first();
            $entry = DB::table('ferry_waitlist_entries')->where('id', $entry->id)->lockForUpdate()->first();

            if ($action === 'release') {
                if ($offer->status !== 'OFFERED') {
                    throw ValidationException::withMessages(['offer' => __('This ferry offer is no longer active.')]);
                }
                $this->closeCurrentOffers((int) $entry->id, 'RELEASED');
                DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                    'status' => 'LEFT',
                    'updated_at' => now(),
                ]);
                $this->offerAvailableSeatsLocked((int) $entry->event_id, $sailing, [(int) $entry->id]);

                return ['status' => 'LEFT'];
            }

            if ($action !== 'claim') {
                throw ValidationException::withMessages(['action' => __('The requested waitlist action is invalid.')]);
            }

            if ($this->hasDeparted($eventId, $sailing)) {
                return ['status' => 'UNAVAILABLE', 'message' => __('This ferry sailing has already departed. Please choose a later sailing.')];
            }

            if (FerryDeparture::isClosedToChanges($sailing, $this->event($eventId))) {
                return ['status' => 'UNAVAILABLE', 'message' => __('This sailing is no longer available.')];
            }

            if ($offer->status !== 'OFFERED' && $offer->status !== 'EXPIRED') {
                return ['status' => 'UNAVAILABLE', 'message' => __('This ferry offer is no longer available.')];
            }
            if ($offer->status === 'EXPIRED' || Carbon::parse($offer->expires_at)->isPast()) {
                return $this->handleLateClaim($offer, $entry, $sailing);
            }

            $offeredIds = json_decode($offer->attendee_ids, true) ?? [];
            $attendees = $this->attendeesForClaim(
                $entry,
                $offeredIds,
                $selectedAttendeeShortIds,
                (int) $offer->held_seats,
            );
            if ($attendees->isEmpty() || $attendees->count() > (int) $offer->held_seats) {
                throw ValidationException::withMessages(['attendee_short_ids' => __('Select attendees covered by this ferry offer.')]);
            }

            if ($entry->preference === 'WHOLE_GROUP' && $attendees->count() !== count($offeredIds)) {
                throw ValidationException::withMessages(['attendee_short_ids' => __('This offer must be claimed for the whole group.')]);
            }

            $sourceSailingIds = $attendees->pluck('ferry_sailing_id')->map(fn ($id) => (int) $id)->unique()->all();
            $this->lockSailings((int) $entry->event_id, [...$sourceSailingIds, (int) $sailing->id]);
            if ($this->isLeavingBlocked((int) $entry->event_id, $sourceSailingIds, $sailing)
                || $this->availableSeatsLocked((int) $entry->event_id, $sailing, (int) $offer->id) < $attendees->count()) {
                return ['status' => 'UNAVAILABLE', 'message' => __('This sailing is no longer available.')];
            }

            DB::table('attendee_ferry_bookings')
                ->where('event_id', $entry->event_id)
                ->whereIn('attendee_id', $attendees->pluck('id'))
                ->where('direction', $sailing->direction)
                ->whereIn('status', ['RESERVED', 'CONFIRMED'])
                ->update([
                    'ferry_sailing_id' => $sailing->id,
                    'price_fixed' => true,
                    'updated_at' => now(),
                ]);
            DB::table('ferry_waitlist_offers')->where('id', $offer->id)->update(['status' => 'CLAIMED', 'updated_at' => now()]);
            DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update(['status' => 'CLAIMED', 'updated_at' => now()]);
            $this->offerAvailableSeatsLocked((int) $entry->event_id, $sailing);

            foreach (array_unique($sourceSailingIds) as $sourceSailingId) {
                if ($sourceSailingId !== (int) $sailing->id) {
                    $source = DB::table('event_ferry_sailings')
                        ->where('event_id', $entry->event_id)
                        ->where('id', $sourceSailingId)
                        ->first();
                    if ($source !== null) {
                        $this->offerAvailableSeatsLocked((int) $entry->event_id, $source);
                    }
                }
            }

            $this->queueEmail($entry, $sailing, 'CLAIMED', null);

            return ['status' => 'CLAIMED'];
        });
    }

    public function offerPage(string $token, int $eventId): array
    {
        $offer = DB::table('ferry_waitlist_offers')
            ->where('token_hash', hash('sha256', $token))
            ->first() ?? abort(404);
        $entry = DB::table('ferry_waitlist_entries')->where('id', $offer->ferry_waitlist_entry_id)->first() ?? abort(404);
        if ((int) $entry->event_id !== $eventId) {
            abort(404);
        }
        $event = DB::table('events')->where('id', $entry->event_id)->first() ?? abort(404);
        $sailing = DB::table('event_ferry_sailings')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->where('event_ferry_sailings.id', $entry->ferry_sailing_id)
            ->first([
                'event_ferry_sailings.direction',
                'event_ferry_sailings.departs_at',
                'event_ferry_sailings.arrival_label',
                'event_ferry_piers.name as departure_pier_name',
            ]);
        $attendees = DB::table('attendees')->whereIn('id', json_decode($offer->attendee_ids, true) ?? [])
            ->orderBy('id')
            ->get(['short_id', 'first_name', 'last_name'])
            ->map(fn ($attendee) => [
                'short_id' => $attendee->short_id,
                'name' => trim(($attendee->first_name ?? '').' '.($attendee->last_name ?? '')),
            ])->all();

        return [
            'event_title' => $event->title,
            'sailing' => $sailing,
            'attendees' => $attendees,
            'held_seats' => (int) $offer->held_seats,
            'preference' => $entry->preference,
            'action' => request()->query('action', 'claim'),
            'departure_date' => Carbon::parse($sailing->departs_at, 'UTC')
                ->setTimezone($event->timezone ?: 'UTC')
                ->isoFormat('dddd, MMMM D [at] h:mm A z'),
            'expires_at' => Carbon::parse($offer->expires_at)->setTimezone($event->timezone ?: 'UTC')->isoFormat('MMMM D, YYYY [at] h:mm A z'),
            'claim_url' => Url::getApiUrl("public/events/{$entry->event_id}/ferry/waitlist/{$token}/confirm"),
        ];
    }

    /**
     * @return int[] sailings whose held seats may have been freed
     */
    public function releaseEntriesForMovedAttendees(
        int $eventId,
        int $orderId,
        string $direction,
        int $targetSailingId,
        array $attendeeIds,
    ): array {
        $affectedSailingIds = [];
        $entries = DB::table('ferry_waitlist_entries')
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'ferry_waitlist_entries.ferry_sailing_id')
            ->where('ferry_waitlist_entries.event_id', $eventId)
            ->where('ferry_waitlist_entries.order_id', $orderId)
            ->where('event_ferry_sailings.direction', $direction)
            ->whereNull('event_ferry_sailings.deleted_at')
            ->whereIn('ferry_waitlist_entries.status', ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST', 'PAUSED'])
            ->orderBy('ferry_waitlist_entries.id')
            ->lockForUpdate()
            ->get(['ferry_waitlist_entries.*']);

        foreach ($entries as $entry) {
            $entryAttendeeIds = array_map('intval', json_decode($entry->attendee_ids, true) ?? []);
            $remainingIds = array_values(array_diff($entryAttendeeIds, $attendeeIds));
            if (count($remainingIds) === count($entryAttendeeIds)) {
                continue;
            }
            $affectedSailingIds[] = (int) $entry->ferry_sailing_id;

            if ($entry->preference === 'WHOLE_GROUP' || $remainingIds === []) {
                $this->closeCurrentOffers((int) $entry->id, 'RELEASED');
                DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                    'status' => 'LEFT',
                    'updated_at' => now(),
                ]);

                continue;
            }

            $status = $entry->status;
            $offers = DB::table('ferry_waitlist_offers')
                ->where('ferry_waitlist_entry_id', $entry->id)
                ->where('status', 'OFFERED')
                ->lockForUpdate()
                ->get();
            foreach ($offers as $offer) {
                $offeredIds = array_map('intval', json_decode($offer->attendee_ids, true) ?? []);
                $remainingOfferedIds = array_values(array_diff($offeredIds, $attendeeIds));
                $movedOfferedCount = count($offeredIds) - count($remainingOfferedIds);
                $heldSeats = (int) $offer->held_seats;
                if ((int) $entry->ferry_sailing_id === $targetSailingId) {
                    $heldSeats = max(0, $heldSeats - $movedOfferedCount);
                }
                $heldSeats = min($heldSeats, count($remainingOfferedIds));
                if ($heldSeats === 0) {
                    $status = 'WAITING';
                }
                DB::table('ferry_waitlist_offers')->where('id', $offer->id)->update([
                    'attendee_ids' => json_encode($remainingOfferedIds),
                    'held_seats' => $heldSeats,
                    'status' => $heldSeats === 0 ? 'RELEASED' : 'OFFERED',
                    'updated_at' => now(),
                ]);
            }
            DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                'attendee_ids' => json_encode($remainingIds),
                'status' => $status,
                'updated_at' => now(),
            ]);
        }

        return array_values(array_unique($affectedSailingIds));
    }

    public function availableSeats(int $eventId, int $sailingId, ?int $excludeOfferId = null): int
    {
        return $this->capacitySnapshot($eventId, $sailingId, $excludeOfferId)['public_available'];
    }

    public function capacitySnapshot(int $eventId, int $sailingId, ?int $excludeOfferId = null): array
    {
        return DB::transaction(function () use ($eventId, $sailingId, $excludeOfferId) {
            $sailing = $this->lockSailing($eventId, $sailingId);

            return $this->availabilityLocked($eventId, $sailing, $excludeOfferId);
        });
    }

    public function processExpiredOffers(): void
    {
        $offerIds = DB::table('ferry_waitlist_offers')
            ->where('status', 'OFFERED')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->limit(500)
            ->pluck('id');

        foreach ($offerIds as $offerId) {
            DB::transaction(function () use ($offerId) {
                $offer = DB::table('ferry_waitlist_offers')->where('id', $offerId)->first();
                if ($offer === null) {
                    return;
                }
                $entry = DB::table('ferry_waitlist_entries')->where('id', $offer->ferry_waitlist_entry_id)->first();
                if ($entry === null) {
                    return;
                }
                $sailing = $this->lockSailing((int) $entry->event_id, (int) $entry->ferry_sailing_id);
                $offer = DB::table('ferry_waitlist_offers')->where('id', $offerId)->lockForUpdate()->first();
                if ($offer === null || $offer->status !== 'OFFERED' || Carbon::parse($offer->expires_at)->isFuture()) {
                    return;
                }
                $entry = DB::table('ferry_waitlist_entries')->where('id', $entry->id)->lockForUpdate()->first();
                DB::table('ferry_waitlist_offers')->where('id', $offerId)->update(['status' => 'EXPIRED', 'updated_at' => now()]);
                if ($this->hasDeparted((int) $entry->event_id, $sailing)) {
                    DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                        'status' => 'EXPIRED_KEPT_FIRST',
                        'updated_at' => now(),
                    ]);

                    return;
                }
                $misses = (int) $entry->missed_offers_count + 1;
                $status = $misses >= 2 ? 'PAUSED' : 'EXPIRED_KEPT_FIRST';
                DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                    'missed_offers_count' => $misses,
                    'status' => $status,
                    'updated_at' => now(),
                ]);
                if ($status === 'PAUSED') {
                    $this->queueEmail($entry, $sailing, 'PAUSED', null);
                }
                $this->offerAvailableSeatsLocked((int) $entry->event_id, $sailing, [(int) $entry->id]);
            });
        }

        $reminderIds = DB::table('ferry_waitlist_offers')
            ->where('status', 'OFFERED')
            ->whereNull('reminder_sent_at')
            ->where('expires_at', '<=', now()->addHours(2))
            ->where('expires_at', '>', now())
            ->orderBy('id')
            ->limit(500)
            ->pluck('id');
        foreach ($reminderIds as $offerId) {
            DB::transaction(function () use ($offerId) {
                $offer = DB::table('ferry_waitlist_offers')->where('id', $offerId)->lockForUpdate()->first();
                if ($offer === null || $offer->status !== 'OFFERED' || $offer->reminder_sent_at !== null
                    || Carbon::parse($offer->expires_at)->isPast()) {
                    return;
                }
                $entry = DB::table('ferry_waitlist_entries')->where('id', $offer->ferry_waitlist_entry_id)->first();
                if ($entry === null || $entry->status !== 'OFFERED') {
                    return;
                }
                $sailing = DB::table('event_ferry_sailings')->where('id', $entry->ferry_sailing_id)->first();
                if ($sailing === null || $this->hasDeparted((int) $entry->event_id, $sailing)) {
                    return;
                }
                DB::table('ferry_waitlist_offers')->where('id', $offerId)->update([
                    'reminder_sent_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->queueEmail($entry, $sailing, 'REMINDER', $offer);
            });
        }

        $eventIds = DB::table('event_ferry_sailings')->distinct()->pluck('event_id');
        foreach ($eventIds as $eventId) {
            app(FerryCheckoutService::class)->releaseInactiveBookings((int) $eventId);
        }
    }

    public function processAvailableSeats(int $eventId, int $sailingId): void
    {
        DB::transaction(function () use ($eventId, $sailingId) {
            $sailing = $this->lockSailing($eventId, $sailingId);
            $this->offerAvailableSeatsLocked($eventId, $sailing);
        });
    }

    public function waitingCount(int $sailingId): int
    {
        return (int) DB::table('ferry_waitlist_entries')
            ->where('ferry_sailing_id', $sailingId)
            ->whereIn('status', ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST'])
            ->count();
    }

    public function adminQueue(int $eventId, int $sailingId, bool $includeOrderReference): array
    {
        DB::table('event_ferry_sailings')
            ->where('event_id', $eventId)
            ->where('id', $sailingId)
            ->whereNull('deleted_at')
            ->first() ?? abort(404);
        $entries = DB::table('ferry_waitlist_entries')
            ->join('orders', 'orders.id', '=', 'ferry_waitlist_entries.order_id')
            ->where('ferry_waitlist_entries.event_id', $eventId)
            ->where('ferry_waitlist_entries.ferry_sailing_id', $sailingId)
            ->orderBy('ferry_waitlist_entries.position')
            ->orderBy('ferry_waitlist_entries.id')
            ->get(['ferry_waitlist_entries.*', 'orders.short_id as order_short_id']);

        $position = 0;

        return $entries->map(function ($entry) use ($includeOrderReference, &$position) {
            $ids = json_decode($entry->attendee_ids, true) ?? [];
            $attendees = DB::table('attendees')->whereIn('id', $ids)
                ->orderBy('id')
                ->get(['id', 'first_name', 'last_name'])
                ->map(fn ($attendee) => [
                    'id' => (int) $attendee->id,
                    'name' => trim(($attendee->first_name ?? '').' '.($attendee->last_name ?? '')),
                ])->all();
            $offer = DB::table('ferry_waitlist_offers')
                ->where('ferry_waitlist_entry_id', $entry->id)
                ->orderByDesc('id')
                ->first(['expires_at']);

            $data = [
                'id' => (int) $entry->id,
                'position' => in_array($entry->status, ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST'], true)
                    ? ++$position
                    : (int) $entry->position,
                'attendees' => $attendees,
                'preference' => $entry->preference,
                'missed_offers_count' => (int) $entry->missed_offers_count,
                'status' => $entry->status,
                'offer_expires_at' => $entry->status === 'OFFERED' ? $offer?->expires_at : null,
            ];
            if ($includeOrderReference) {
                $data['order_short_id'] = $entry->order_short_id;
            }

            return $data;
        })->all();
    }

    public function updateAdminEntry(int $eventId, int $entryId, string $status): void
    {
        DB::transaction(function () use ($eventId, $entryId, $status) {
            $entry = DB::table('ferry_waitlist_entries')
                ->where('event_id', $eventId)
                ->where('id', $entryId)
                ->first() ?? abort(404);
            $sailing = $this->lockSailing($eventId, (int) $entry->ferry_sailing_id);
            $entry = DB::table('ferry_waitlist_entries')->where('id', $entryId)->lockForUpdate()->first();

            if ($status === 'LEFT') {
                $this->closeCurrentOffers($entryId, 'RELEASED');
                DB::table('ferry_waitlist_entries')->where('id', $entryId)->update(['status' => 'LEFT', 'updated_at' => now()]);
            } else {
                if (! in_array($entry->status, ['LEFT', 'PAUSED'], true)) {
                    throw ValidationException::withMessages(['status' => __('Only left or paused entries can rejoin the waitlist.')]);
                }
                $this->assertNotDeparted($eventId, $sailing);
                $position = $this->nextPosition((int) $entry->ferry_sailing_id);
                DB::table('ferry_waitlist_entries')->where('id', $entryId)->update([
                    'position' => $position,
                    'missed_offers_count' => 0,
                    'status' => 'WAITING',
                    'updated_at' => now(),
                ]);
            }

            $this->offerAvailableSeatsLocked($eventId, $sailing);
        });
    }

    private function offerAvailableSeatsLocked(int $eventId, object $sailing, array $skipEntryIds = []): void
    {
        $event = $this->event($eventId);
        if (FerryDeparture::isClosedToChanges($sailing, $event)
            || FerryDeparture::departsWithin($sailing, $event->timezone ?: 'UTC', FerryDeparture::WAITLIST_FREEZE_HOURS)) {
            return;
        }

        $entries = DB::table('ferry_waitlist_entries')
            ->where('event_id', $eventId)
            ->where('ferry_sailing_id', $sailing->id)
            ->whereIn('status', ['WAITING', 'EXPIRED_KEPT_FIRST'])
            ->orderBy('position')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($entries as $entry) {
            if ($this->hasDeparted($eventId, $sailing)) {
                return;
            }
            if (in_array((int) $entry->id, $skipEntryIds, true)) {
                continue;
            }
            $available = $this->availableSeatsLocked($eventId, $sailing);
            if ($available < 1) {
                return;
            }
            $eligible = $this->activeAttendeeIds($entry);
            $groupSize = count($eligible);
            if ($groupSize === 0 || ($entry->preference === 'WHOLE_GROUP' && $available < $groupSize)) {
                continue;
            }
            $heldSeats = $entry->preference === 'WHOLE_GROUP'
                ? $groupSize
                : min($available, count($eligible));
            $token = Str::random(64);
            $expiresAt = now()->addHours(self::OFFER_DURATION_HOURS);
            $offerId = DB::table('ferry_waitlist_offers')->insertGetId([
                'ferry_waitlist_entry_id' => $entry->id,
                'token_hash' => hash('sha256', $token),
                'token_encrypted' => Crypt::encryptString($token),
                'held_seats' => $heldSeats,
                'attendee_ids' => json_encode($eligible),
                'status' => 'OFFERED',
                'expires_at' => $expiresAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                'attendee_ids' => json_encode($eligible),
                'status' => 'OFFERED',
                'updated_at' => now(),
            ]);
            $this->queueEmail($entry, $sailing, 'OFFER', (object) [
                'id' => $offerId,
                'token' => $token,
                'expires_at' => $expiresAt,
                'attendee_ids' => json_encode($eligible),
                'held_seats' => $heldSeats,
            ]);
        }
    }

    private function availableSeatsLocked(int $eventId, object $sailing, ?int $excludeOfferId = null): int
    {
        return $this->availabilityLocked($eventId, $sailing, $excludeOfferId)['public_available'];
    }

    private function availabilityLocked(int $eventId, object $sailing, ?int $excludeOfferId = null): array
    {
        $booked = FerryBookingRepository::activeBookingsQuery($eventId)
            ->where('attendee_ferry_bookings.ferry_sailing_id', $sailing->id)
            ->count();
        $holds = (int) DB::table('ferry_waitlist_offers')
            ->join('ferry_waitlist_entries', 'ferry_waitlist_entries.id', '=', 'ferry_waitlist_offers.ferry_waitlist_entry_id')
            ->where('ferry_waitlist_entries.event_id', $eventId)
            ->where('ferry_waitlist_entries.ferry_sailing_id', $sailing->id)
            ->where('ferry_waitlist_offers.status', 'OFFERED')
            ->where('ferry_waitlist_entries.status', 'OFFERED')
            ->when($excludeOfferId !== null, fn ($query) => $query->where('ferry_waitlist_offers.id', '!=', $excludeOfferId))
            ->sum('ferry_waitlist_offers.held_seats');

        $bookable = max(0, (int) $sailing->capacity - (int) $sailing->staff_hold);

        return [
            'bookable_capacity' => $bookable,
            'active_booked_seats' => $booked,
            'active_waitlist_holds' => $holds,
            'public_available' => max(0, $bookable - $booked - $holds),
        ];
    }

    private function eligibleAttendees(int $eventId, object $sailing, array $shortIds)
    {
        return FerryBookingRepository::activeBookingsQuery($eventId)
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->where('attendees.event_id', $eventId)
            ->whereIn('attendees.short_id', $shortIds)
            ->where('attendee_ferry_bookings.direction', $sailing->direction)
            ->where('attendee_ferry_bookings.ferry_sailing_id', '!=', $sailing->id)
            ->orderBy('attendees.id')
            ->get([
                'attendees.id',
                'attendees.short_id',
                'attendee_ferry_bookings.order_id',
                'orders.email as order_email',
            ]);
    }

    private function activeAttendeeIds(object $entry): array
    {
        $ids = json_decode($entry->attendee_ids, true) ?? [];
        $direction = DB::table('event_ferry_sailings')
            ->where('id', $entry->ferry_sailing_id)
            ->value('direction');
        $rows = FerryBookingRepository::activeBookingsQuery((int) $entry->event_id)
            ->where('attendee_ferry_bookings.order_id', $entry->order_id)
            ->whereIn('attendee_ferry_bookings.attendee_id', $ids)
            ->where('attendee_ferry_bookings.direction', $direction)
            ->where('attendee_ferry_bookings.ferry_sailing_id', '!=', $entry->ferry_sailing_id)
            ->pluck('attendee_ferry_bookings.attendee_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $rows;
    }

    private function attendeesForClaim(object $entry, array $offeredIds, array $selectedShortIds, int $heldSeats)
    {
        $selectedShortIds = array_values(array_unique($selectedShortIds));
        if ($selectedShortIds === []) {
            $selectedShortIds = DB::table('attendees')->whereIn('id', array_slice($offeredIds, 0, $heldSeats))
                ->pluck('short_id')->all();
        }
        $direction = DB::table('event_ferry_sailings')
            ->where('id', $entry->ferry_sailing_id)
            ->value('direction');
        $attendees = FerryBookingRepository::activeBookingsQuery((int) $entry->event_id)
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->whereIn('attendee_ferry_bookings.attendee_id', $offeredIds)
            ->whereIn('attendees.short_id', $selectedShortIds)
            ->where('attendee_ferry_bookings.order_id', $entry->order_id)
            ->where('attendee_ferry_bookings.direction', $direction)
            ->get([
                'attendees.id',
                'attendees.short_id',
                'attendee_ferry_bookings.ferry_sailing_id',
            ]);

        if ($attendees->count() !== count($selectedShortIds)) {
            abort(404);
        }

        return $attendees;
    }

    private function handleLateClaim(object $offer, object $entry, object $sailing): array
    {
        $justExpired = $offer->status === 'OFFERED';
        if ($justExpired) {
            DB::table('ferry_waitlist_offers')->where('id', $offer->id)->update(['status' => 'EXPIRED', 'updated_at' => now()]);
        }

        if ($entry->status === 'PAUSED') {
            return ['status' => 'PAUSED', 'message' => __('Your waitlist spot is paused. Rejoin to receive future offers.')];
        }

        $otherWaiting = DB::table('ferry_waitlist_entries')
            ->where('ferry_sailing_id', $entry->ferry_sailing_id)
            ->where('id', '!=', $entry->id)
            ->whereIn('status', ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST'])
            ->exists();
        $otherOffer = DB::table('ferry_waitlist_offers')
            ->join('ferry_waitlist_entries', 'ferry_waitlist_entries.id', '=', 'ferry_waitlist_offers.ferry_waitlist_entry_id')
            ->where('ferry_waitlist_entries.ferry_sailing_id', $entry->ferry_sailing_id)
            ->where('ferry_waitlist_entries.id', '!=', $entry->id)
            ->where('ferry_waitlist_offers.status', 'OFFERED')
            ->where('ferry_waitlist_offers.expires_at', '>', now())
            ->exists();

        if (! $otherWaiting && ! $otherOffer && in_array($entry->status, ['OFFERED', 'EXPIRED_KEPT_FIRST'], true)) {
            $attendeeIds = $this->activeAttendeeIds($entry);
            $selectedIds = $entry->preference === 'WHOLE_GROUP' ? $attendeeIds : array_slice($attendeeIds, 0, 1);
            $sourceSailingIds = FerryBookingRepository::activeBookingsQuery((int) $entry->event_id)
                ->whereIn('attendee_ferry_bookings.attendee_id', $selectedIds)
                ->where('attendee_ferry_bookings.direction', $sailing->direction)
                ->pluck('attendee_ferry_bookings.ferry_sailing_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();
            $this->lockSailings((int) $entry->event_id, [...$sourceSailingIds, (int) $sailing->id]);
            if ($selectedIds === [] || $this->isLeavingBlocked((int) $entry->event_id, $sourceSailingIds, $sailing)
                || $this->availableSeatsLocked(
                (int) $entry->event_id,
                $sailing,
                (int) $offer->id,
            ) < count($selectedIds)) {
                $selectedIds = [];
            }
            if ($selectedIds !== []) {
                $updated = DB::table('attendee_ferry_bookings')
                    ->whereIn('attendee_id', $selectedIds)
                    ->where('event_id', $entry->event_id)
                    ->where('direction', $sailing->direction)
                    ->whereIn('status', ['RESERVED', 'CONFIRMED'])
                    ->update(['ferry_sailing_id' => $sailing->id, 'price_fixed' => true, 'updated_at' => now()]);
                if ($updated === count($selectedIds)) {
                    DB::table('ferry_waitlist_offers')->where('id', $offer->id)->update([
                        'status' => 'CLAIMED',
                        'updated_at' => now(),
                    ]);
                    DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update(['status' => 'CLAIMED', 'updated_at' => now()]);
                    foreach ($sourceSailingIds as $sourceSailingId) {
                        if ($sourceSailingId !== (int) $sailing->id) {
                            $source = DB::table('event_ferry_sailings')
                                ->where('event_id', $entry->event_id)
                                ->where('id', $sourceSailingId)
                                ->first();
                            if ($source !== null) {
                                $this->offerAvailableSeatsLocked((int) $entry->event_id, $source);
                            }
                        }
                    }
                    $this->queueEmail($entry, $sailing, 'CLAIMED', null);

                    return ['status' => 'CLAIMED', 'message' => __('The sailing was still available, so your booking was updated.')];
                }
            }
        }

        if ($justExpired) {
            $misses = (int) $entry->missed_offers_count + 1;
            $entry->missed_offers_count = $misses;
            $entry->status = $misses >= 2 ? 'PAUSED' : 'EXPIRED_KEPT_FIRST';
            DB::table('ferry_waitlist_entries')->where('id', $entry->id)->update([
                'missed_offers_count' => $misses,
                'status' => $entry->status,
                'updated_at' => now(),
            ]);
            if ($entry->status === 'PAUSED') {
                $this->queueEmail($entry, $sailing, 'PAUSED', null);

                return ['status' => 'PAUSED', 'message' => __('Your waitlist spot is paused. Rejoin to receive future offers.')];
            }
        }

        $this->offerAvailableSeatsLocked((int) $entry->event_id, $sailing, [(int) $entry->id]);
        $this->queueEmail($entry, $sailing, 'MISSED', null);

        return [
            'status' => 'MISSED',
            'message' => __('Your 12-hour window passed and this seat has been offered to the next guest. You are still first for the next seat that opens up.'),
            'position' => (int) $entry->position,
        ];
    }

    private function lockSailing(int $eventId, int $sailingId): object
    {
        DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);

        return DB::table('event_ferry_sailings')
            ->where('event_id', $eventId)
            ->where('id', $sailingId)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first() ?? abort(404);
    }

    private function assertSailingVisible(int $eventId, object $sailing): void
    {
        if (filter_var($sailing->is_hidden, FILTER_VALIDATE_BOOLEAN)
            || DB::table('event_ferry_piers')
                ->where('event_id', $eventId)
                ->where('id', $sailing->departure_pier_id)
                ->whereNull('deleted_at')
                ->doesntExist()) {
            abort(404);
        }
    }

    private function event(int $eventId): object
    {
        return DB::table('events')->where('id', $eventId)->first() ?? abort(404);
    }

    private function isLeavingBlocked(int $eventId, array $sourceSailingIds, object $target): bool
    {
        $event = $this->event($eventId);

        return DB::table('event_ferry_sailings')
            ->where('event_id', $eventId)
            ->whereIn('id', $sourceSailingIds)
            ->get()
            ->contains(fn (object $source) => FerryDeparture::isInsideChangeCutoff($source, $event)
                ? $target->departs_at <= $source->departs_at
                : filter_var($source->manifest_locked, FILTER_VALIDATE_BOOLEAN));
    }

    private function hasDeparted(int $eventId, object $sailing): bool
    {
        $timezone = DB::table('events')->where('id', $eventId)->value('timezone') ?: 'UTC';

        return FerryDeparture::hasDeparted($sailing, $timezone);
    }

    private function assertNotDeparted(int $eventId, object $sailing): void
    {
        if ($this->hasDeparted($eventId, $sailing)) {
            throw ValidationException::withMessages([
                'sailing_id' => __('This ferry sailing has already departed. Please choose a later sailing.'),
            ]);
        }
    }

    private function lockSailings(int $eventId, array $sailingIds): void
    {
        $ids = array_values(array_unique($sailingIds));
        sort($ids);
        DB::table('event_ferry_sailings')
            ->where('event_id', $eventId)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function closeCurrentOffers(int $entryId, string $status): void
    {
        DB::table('ferry_waitlist_offers')
            ->where('ferry_waitlist_entry_id', $entryId)
            ->where('status', 'OFFERED')
            ->update(['status' => $status, 'updated_at' => now()]);
    }

    private function nextPosition(int $sailingId): int
    {
        return (int) DB::table('ferry_waitlist_entries')
            ->where('ferry_sailing_id', $sailingId)
            ->max('position') + 1;
    }

    private function queuePosition(int $sailingId, int $position, int $entryId): int
    {
        return (int) DB::table('ferry_waitlist_entries')
            ->where('ferry_sailing_id', $sailingId)
            ->whereIn('status', ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST'])
            ->where(fn ($query) => $query
                ->where('position', '<', $position)
                ->orWhere(fn ($same) => $same->where('position', $position)->where('id', '<=', $entryId)))
            ->count();
    }

    private function queueEmail(object $entry, object $sailing, string $type, ?object $offer, ?int $position = null): void
    {
        $event = DB::table('events')->where('id', $entry->event_id)->first();
        if ($event === null || empty($entry->email)) {
            return;
        }
        $eventDomain = $this->eventRepository
            ->loadRelation(new Relationship(EventSettingDomainObject::class))
            ->findById((int) $entry->event_id);
        $mailSailing = DB::table('event_ferry_sailings')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->where('event_ferry_sailings.id', $sailing->id)
            ->first([
                'event_ferry_sailings.*',
                'event_ferry_piers.name as departure_pier_name',
            ]);
        $deadline = $offer?->expires_at;
        $token = $offer?->token
            ?? ($offer?->token_encrypted ? Crypt::decryptString($offer->token_encrypted) : null);
        $actionUrl = $token === null ? null : Url::getApiUrl(
            "public/events/{$entry->event_id}/ferry/waitlist/{$token}/confirm",
            ['action' => 'claim'],
        );
        $releaseUrl = $token === null ? null : Url::getApiUrl(
            "public/events/{$entry->event_id}/ferry/waitlist/{$token}/confirm",
            ['action' => 'release'],
        );
        $manageUrl = $type === 'JOINED'
            ? Url::getApiUrl("public/events/{$entry->event_id}/ferry/waitlist/".Crypt::decryptString($entry->manage_token_encrypted).'/leave')
            : null;
        $rejoinUrl = $type === 'PAUSED'
            ? Url::getApiUrl("public/events/{$entry->event_id}/ferry/waitlist/".Crypt::decryptString($entry->manage_token_encrypted).'/rejoin')
            : null;
        $timezone = $event->timezone ?: 'UTC';
        $deadlineFormatted = $deadline === null
            ? null
            : Carbon::parse($deadline)->setTimezone($timezone)->isoFormat('MMMM D, YYYY [at] h:mm A z');
        $heldSeats = $offer?->held_seats;

        DB::afterCommit(function () use ($entry, $mailSailing, $type, $actionUrl, $releaseUrl, $manageUrl, $rejoinUrl, $deadlineFormatted, $timezone, $eventDomain, $position, $heldSeats) {
            Mail::to($entry->email)->queue(new FerryWaitlistMail(
                type: $type,
                event: $eventDomain,
                eventSettings: $eventDomain->getEventSettings(),
                sailing: $mailSailing,
                deadline: $deadlineFormatted,
                timezone: $timezone,
                actionUrl: $actionUrl,
                releaseUrl: $releaseUrl,
                manageUrl: $manageUrl,
                rejoinUrl: $rejoinUrl,
                position: $position,
                heldSeats: $heldSeats === null ? null : (int) $heldSeats,
            ));
        });
    }
}

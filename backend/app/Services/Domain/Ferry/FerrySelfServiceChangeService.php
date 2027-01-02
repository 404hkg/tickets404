<?php

namespace HiEvents\Services\Domain\Ferry;

use Carbon\Carbon;
use HiEvents\DomainObjects\Enums\ProductPriceType;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Repository\FerryBookingRepository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FerrySelfServiceChangeService
{
    public function __construct(
        private readonly FerryWaitlistService $waitlist,
        private readonly FerryService $ferries,
        private readonly FerrySailingChangeNotificationService $notifications,
    ) {}

    public function options(string $email, string $orderShortId): array
    {
        $order = $this->paidOrder($email, $orderShortId);
        $event = DB::table('events')->where('id', $order->event_id)->first() ?? abort(404);
        $sailings = $this->sailings((int) $event->id);

        $bookings = $this->bookings($order)->get()->groupBy('direction');

        $options = ['sailings' => [], 'whole_group_waitlist_attendee_ids' => [], 'attendees' => []];
        foreach (['OUTBOUND', 'RETURN'] as $direction) {
            $directionBookings = $bookings->get($direction, collect());
            $future = $directionBookings->isEmpty() ? collect() : $sailings->filter(
                fn (object $sailing) => $sailing->direction === $direction
                    && $this->isOffered($sailing)
                    && ! FerryDeparture::hasDeparted($sailing, $event->timezone ?: 'UTC'),
            );
            $data = $future->map(fn (object $sailing) => $this->sailingData($event, $sailing));

            $options['sailings'][$direction] = $data->values()->all();
            $options['whole_group_waitlist_attendee_ids'][$direction] = $this->wholeGroupWaitlistAttendeeIds($order, $direction);
            $options['attendees'][$direction] = $directionBookings
                ->map(fn (object $booking) => $this->attendeeData($event, $booking, $sailings, $data))
                ->values()->all();
        }

        return $options;
    }

    public function change(string $email, string $orderShortId, int $targetSailingId, array $attendeeShortIds): array
    {
        DB::transaction(function () use ($email, $orderShortId, $targetSailingId, $attendeeShortIds) {
            $eventId = (int) $this->paidOrder($email, $orderShortId)->event_id;
            $event = DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
            $order = $this->paidOrder($email, $orderShortId, lock: true);
            $direction = DB::table('event_ferry_sailings')->where('event_id', $eventId)
                ->where('id', $targetSailingId)->value('direction');
            if ($direction === null) {
                $this->rejectTarget(__('Please select an available ferry sailing.'));
            }

            DB::table('event_ferry_sailings')->where('event_id', $eventId)->where('direction', $direction)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $sailings = $this->sailings($eventId);
            $bookings = $this->bookings($order)
                ->where('attendee_ferry_bookings.direction', $direction)
                ->whereIn('attendees.short_id', $attendeeShortIds)
                ->lockForUpdate()
                ->get();
            if ($bookings->count() !== count($attendeeShortIds)) {
                abort(404);
            }

            $target = $sailings->get($targetSailingId);
            foreach ($bookings as $booking) {
                $current = $sailings->get($booking->ferry_sailing_id) ?? abort(404);
                if ($target === null || ! $this->canMove($event, $current, $target)) {
                    $this->rejectTarget(__('Please select an available ferry sailing.'));
                }
            }

            $attendeeIds = $bookings->pluck('attendee_id')->map(fn ($id) => (int) $id)->all();
            if ($this->waitlist->availableSeats($eventId, $targetSailingId) < $bookings->count()) {
                $this->rejectTarget(__('The selected ferry sailing is full.'));
            }
            $waitlistSailingIds = $this->waitlist->releaseEntriesForMovedAttendees(
                $eventId,
                (int) $order->id,
                $direction,
                $attendeeIds,
            );

            foreach ($bookings as $booking) {
                $this->moveBooking($booking, $targetSailingId);
            }

            $sourceSailingIds = $bookings->pluck('ferry_sailing_id')->map(fn ($id) => (int) $id);
            foreach ($sourceSailingIds->merge($waitlistSailingIds)->unique()->sort() as $sailingId) {
                $this->waitlist->processAvailableSeats($eventId, $sailingId);
            }

            $newSailing = $this->ferries->sailing($eventId, $targetSailingId);
            foreach ($bookings->groupBy('ferry_sailing_id') as $sourceSailingId => $moved) {
                $this->notifications->queueMovedGuestAfterCommit(
                    $eventId,
                    $moved->pluck('id')->map(fn ($id) => (int) $id)->all(),
                    $this->ferries->sailing($eventId, (int) $sourceSailingId),
                    $newSailing,
                );
            }
        });

        return $this->options($email, $orderShortId);
    }

    public function assignments(int $eventId, string $orderShortId): array
    {
        $order = $this->paidEventOrder($eventId, $orderShortId);
        $event = DB::table('events')->where('id', $eventId)->first() ?? abort(404);
        $sailings = $this->sailings($eventId);
        $bookings = $this->guestBookings($order)->get();

        if ($bookings->unique('attendee_id')->count() < 2) {
            return ['directions' => []];
        }

        $directions = $bookings->groupBy('direction')->sortKeys()->map(function (Collection $rows, string $direction) use ($event, $sailings) {
            $heldSeats = $rows->countBy('ferry_sailing_id');

            return [
                'direction' => $direction,
                'attendees' => $rows->sortBy('attendee_id')->map(fn (object $booking) => [
                    'short_id' => $booking->short_id,
                    'first_name' => $booking->first_name,
                    'last_name' => $booking->last_name,
                    'sailing_id' => (int) $booking->ferry_sailing_id,
                ])->values()->all(),
                'sailings' => $sailings
                    ->filter(fn (object $sailing) => $sailing->direction === $direction
                        && ($heldSeats->has($sailing->id)
                            || ($this->isOffered($sailing) && ! FerryDeparture::isClosedToChanges($sailing, $event))))
                    ->map(fn (object $sailing) => [
                        ...$this->sailingData($event, $sailing),
                        'held_seats' => $heldSeats->get($sailing->id, 0),
                        'is_offered' => $this->isOffered($sailing),
                    ])->values()->all(),
            ];
        });

        return ['directions' => $directions->values()->all()];
    }

    /**
     * @param  array<int, array{attendee_short_id: string, sailing_id: int}>  $assignments
     *
     * @throws ValidationException
     */
    public function reassign(int $eventId, string $orderShortId, array $assignments): array
    {
        DB::transaction(function () use ($eventId, $orderShortId, $assignments) {
            $event = DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
            $order = $this->paidEventOrder($eventId, $orderShortId, lock: true);
            DB::table('event_ferry_sailings')->where('event_id', $eventId)->orderBy('id')->lockForUpdate()->get(['id']);
            $sailings = $this->sailings($eventId);
            $bookings = $this->guestBookings($order)->lockForUpdate()->get();
            if ($bookings->unique('attendee_id')->count() < 2) {
                abort(404);
            }

            $plans = collect($assignments)
                ->groupBy(fn (array $assignment) => $sailings->get($assignment['sailing_id'])?->direction
                    ?? $this->rejectAssignment(__('Please select an available ferry sailing.')))
                ->map(fn (Collection $requested, string $direction) => $this->planReassignment(
                    $event,
                    $sailings,
                    $bookings->where('direction', $direction),
                    $requested,
                ))
                ->filter(fn (Collection $moves) => $moves->isNotEmpty());

            $relocations = $plans->flatten(1)->filter(fn (array $move) => (int) $move['seat']->ferry_sailing_id !== $move['to']);
            foreach ($relocations->countBy('to') as $sailingId => $seats) {
                if ($this->waitlist->availableSeats($eventId, $sailingId) < $seats) {
                    $this->rejectAssignment(__('The selected ferry sailing is full.'));
                }
            }

            $waitlistSailingIds = collect();
            foreach ($plans as $direction => $moves) {
                $waitlistSailingIds = $waitlistSailingIds->merge($this->waitlist->releaseEntriesForMovedAttendees(
                    $eventId,
                    (int) $order->id,
                    $direction,
                    $moves->pluck('attendee_id')->all(),
                ));
            }

            foreach ($relocations as $move) {
                $this->moveBooking($move['seat'], $move['to']);
            }
            $this->handOverSeats($plans->flatten(1));

            $freedSailingIds = $relocations->map(fn (array $move) => (int) $move['seat']->ferry_sailing_id);
            foreach ($freedSailingIds->merge($waitlistSailingIds)->unique()->sort() as $sailingId) {
                $this->waitlist->processAvailableSeats($eventId, $sailingId);
            }

            foreach ($plans->flatten(1)->groupBy(fn (array $move) => $move['from'].':'.$move['to']) as $moved) {
                $this->notifications->queueMovedGuestAfterCommit(
                    $eventId,
                    $moved->map(fn (array $move) => (int) $move['seat']->id)->all(),
                    $this->ferries->sailing($eventId, $moved->first()['from']),
                    $this->ferries->sailing($eventId, $moved->first()['to']),
                );
            }
        });

        return $this->assignments($eventId, $orderShortId);
    }

    private function planReassignment(object $event, Collection $sailings, Collection $bookings, Collection $requested): Collection
    {
        if ($requested->pluck('attendee_short_id')->duplicates()->isNotEmpty()) {
            $this->rejectAssignment(__('Attendees must not be duplicated.'));
        }
        $bookingsByShortId = $bookings->keyBy('short_id');
        $movers = $requested->map(function (array $assignment) use ($bookingsByShortId) {
            $booking = $bookingsByShortId->get($assignment['attendee_short_id']) ?? abort(404);

            return [
                'attendee_id' => (int) $booking->attendee_id,
                'from' => (int) $booking->ferry_sailing_id,
                'to' => (int) $assignment['sailing_id'],
                'seat' => $booking,
            ];
        })->filter(fn (array $move) => $move['from'] !== $move['to'])->values();

        foreach ($movers as $move) {
            foreach ([$sailings->get($move['from']), $sailings->get($move['to'])] as $sailing) {
                if ($sailing === null || $sailing->deleted_at !== null || FerryDeparture::isClosedToChanges($sailing, $event)) {
                    $this->rejectAssignment(__('Ferry assignments can no longer be changed because the change cutoff has passed.'));
                }
            }
        }

        $heldSeats = $movers->pluck('seat')->groupBy('ferry_sailing_id');
        $planned = $movers->map(fn (array $move) => [
            ...$move,
            'seat' => $heldSeats->get($move['to'])?->shift(),
        ]);
        $spareSeats = $heldSeats->flatten(1);

        return $planned->map(function (array $move) use ($sailings, $spareSeats) {
            if ($move['seat'] !== null) {
                return $move;
            }
            if (! $this->isOffered($sailings->get($move['to']))) {
                $this->rejectAssignment(__('Please select an available ferry sailing.'));
            }

            return [...$move, 'seat' => $spareSeats->shift()];
        });
    }

    private function handOverSeats(Collection $moves): void
    {
        DB::table('ferry_provisional_action_tokens')
            ->whereIn('booking_id', $moves->pluck('seat.id')->all())
            ->whereNull('used_at')
            ->update(['used_at' => now(), 'updated_at' => now()]);

        DB::table('attendee_ferry_bookings')
            ->whereIn('id', $moves->map(fn (array $move) => $move['seat']->id))
            ->update(['status' => 'RELEASED']);

        foreach ($moves as $move) {
            DB::table('attendee_ferry_bookings')->where('id', $move['seat']->id)->update([
                'attendee_id' => $move['attendee_id'],
                'status' => $move['seat']->status,
                'updated_at' => now(),
            ]);
        }
    }

    private function guestBookings(object $order): Builder
    {
        return $this->bookings($order)
            ->join('products', 'products.id', '=', 'attendees.product_id')
            ->where('products.is_addon_only', false)
            ->where('products.type', '!=', ProductPriceType::DONATION->name);
    }

    private function paidEventOrder(int $eventId, string $orderShortId, bool $lock = false): object
    {
        $email = DB::table('orders')->where('short_id', $orderShortId)->where('event_id', $eventId)->value('email') ?? abort(404);

        return $this->paidOrder($email, $orderShortId, $lock);
    }

    private function paidOrder(string $email, string $orderShortId, bool $lock = false): object
    {
        $query = DB::table('orders')
            ->where('short_id', $orderShortId)
            ->where('email', $email)
            ->where('status', OrderStatus::COMPLETED->name)
            ->whereIn('payment_status', [
                OrderPaymentStatus::PAYMENT_RECEIVED->name,
                OrderPaymentStatus::NO_PAYMENT_REQUIRED->name,
            ])
            ->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? abort(404);
    }

    private function bookings(object $order): Builder
    {
        return FerryBookingRepository::activeBookingsQuery((int) $order->event_id)
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->where('attendee_ferry_bookings.order_id', $order->id)
            ->where('attendees.order_id', $order->id)
            ->where('attendees.status', AttendeeStatus::ACTIVE->name)
            ->orderBy('attendee_ferry_bookings.id')
            ->select([
                'attendee_ferry_bookings.id', 'attendee_ferry_bookings.attendee_id',
                'attendee_ferry_bookings.direction', 'attendee_ferry_bookings.ferry_sailing_id',
                'attendee_ferry_bookings.status',
                'attendee_ferry_bookings.provisional_sailing_id', 'attendee_ferry_bookings.backup_sailing_id',
                'attendees.short_id', 'attendees.first_name', 'attendees.last_name',
            ]);
    }

    private function sailings(int $eventId): Collection
    {
        return DB::table('event_ferry_sailings')
            ->join('event_ferry_piers', 'event_ferry_piers.id', '=', 'event_ferry_sailings.departure_pier_id')
            ->where('event_ferry_sailings.event_id', $eventId)
            ->orderBy('event_ferry_sailings.departs_at')
            ->orderBy('event_ferry_sailings.id')
            ->get([
                'event_ferry_sailings.*',
                'event_ferry_piers.name as pier_name',
                'event_ferry_piers.colour as pier_colour',
                'event_ferry_piers.symbol as pier_symbol',
                'event_ferry_piers.is_tbc as pier_is_tbc',
                'event_ferry_piers.deleted_at as pier_deleted_at',
            ])
            ->keyBy('id');
    }

    private function isOffered(object $sailing): bool
    {
        return $sailing->deleted_at === null
            && $sailing->pier_deleted_at === null
            && ! filter_var($sailing->is_hidden, FILTER_VALIDATE_BOOLEAN)
            && $sailing->confirmation_status === 'CONFIRMED';
    }

    private function canMove(object $event, object $current, object $target): bool
    {
        if (! $this->isOffered($target) || $target->id === $current->id || $target->direction !== $current->direction
            || FerryDeparture::isClosedToChanges($target, $event)) {
            return false;
        }

        if (FerryDeparture::isInsideChangeCutoff($current, $event)) {
            return $target->departs_at > $current->departs_at;
        }

        return ! filter_var($current->manifest_locked, FILTER_VALIDATE_BOOLEAN);
    }

    private function moveBooking(object $booking, int $targetSailingId): void
    {
        DB::table('attendee_ferry_bookings')->where('id', $booking->id)->update([
            'ferry_sailing_id' => $targetSailingId,
            'backup_sailing_id' => $booking->provisional_sailing_id === null ? null : $targetSailingId,
            'price_fixed' => true,
            'updated_at' => now(),
        ]);
        DB::table('ferry_provisional_action_tokens')
            ->where('booking_id', $booking->id)
            ->whereNull('used_at')
            ->update(['used_at' => now(), 'updated_at' => now()]);
    }

    private function attendeeData(object $event, object $booking, Collection $sailings, Collection $options): array
    {
        $current = $sailings->get($booking->ferry_sailing_id) ?? abort(404);
        $missed = FerryDeparture::isInsideChangeCutoff($current, $event);
        $eligibleIds = $options
            ->filter(fn (array $option) => $option['online_status'] === 'AVAILABLE'
                && $this->canMove($event, $current, $sailings->get($option['id'])))
            ->pluck('id')->values()->all();

        return [
            'short_id' => $booking->short_id,
            'first_name' => $booking->first_name,
            'last_name' => $booking->last_name,
            'current_sailing' => $this->sailingData($event, $current),
            'backup_sailing_id' => $booking->backup_sailing_id,
            'provisional_sailing_id' => $booking->provisional_sailing_id,
            'missed_current_sailing' => $missed,
            'can_change' => $eligibleIds !== [],
            'unavailable_reason' => match (true) {
                $eligibleIds !== [] => null,
                ! $missed && filter_var($current->manifest_locked, FILTER_VALIDATE_BOOLEAN) => 'MANIFEST_LOCKED',
                default => 'NO_AVAILABLE_SAILINGS',
            },
            'eligible_sailing_ids' => $eligibleIds,
        ];
    }

    private function sailingData(object $event, object $sailing): array
    {
        $timezone = $event->timezone ?: 'UTC';
        $remaining = $sailing->deleted_at === null
            ? $this->waitlist->availableSeats((int) $event->id, (int) $sailing->id)
            : 0;

        return [
            'id' => (int) $sailing->id,
            'direction' => $sailing->direction,
            'departs_at' => Carbon::parse($sailing->departs_at, $timezone)->toIso8601String(),
            'departure_pier' => ['name' => $sailing->pier_name],
            'remaining_seats' => $remaining,
            'online_status' => match (true) {
                FerryDeparture::isClosedToChanges($sailing, $event) => 'CLOSED',
                $remaining < 1 => 'FULL',
                default => 'AVAILABLE',
            },
        ];
    }

    private function wholeGroupWaitlistAttendeeIds(object $order, string $direction): array
    {
        $attendeeIds = DB::table('ferry_waitlist_entries')
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'ferry_waitlist_entries.ferry_sailing_id')
            ->where('ferry_waitlist_entries.event_id', $order->event_id)
            ->where('ferry_waitlist_entries.order_id', $order->id)
            ->where('ferry_waitlist_entries.preference', 'WHOLE_GROUP')
            ->where('event_ferry_sailings.direction', $direction)
            ->whereNull('event_ferry_sailings.deleted_at')
            ->whereIn('ferry_waitlist_entries.status', ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST', 'PAUSED'])
            ->pluck('ferry_waitlist_entries.attendee_ids')
            ->flatMap(fn (string $ids) => json_decode($ids, true) ?? []);

        return DB::table('attendees')->where('order_id', $order->id)->whereIn('id', $attendeeIds)
            ->orderBy('id')->pluck('short_id')->all();
    }

    /**
     * @throws ValidationException
     */
    private function rejectAssignment(string $message): never
    {
        throw ValidationException::withMessages(['assignments' => $message]);
    }

    /**
     * @throws ValidationException
     */
    private function rejectTarget(string $message): never
    {
        throw ValidationException::withMessages(['target_sailing_id' => $message]);
    }
}

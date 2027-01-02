<?php

namespace HiEvents\Repository;

use HiEvents\Services\Domain\Ferry\FerryDeparture;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FerryBookingRepository
{
    public function __construct(private readonly FerryWaitlistService $waitlist) {}

    public function notificationRecipients(int $eventId, int|array|null $bookingId = null, ?int $sailingId = null): Collection
    {
        return $this->activeBookings($eventId)
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->whereNull('attendees.deleted_at')
            ->when($bookingId !== null, fn ($query) => $query->whereIn('attendee_ferry_bookings.id', (array) $bookingId))
            ->when($sailingId !== null, fn ($query) => $query->where('attendee_ferry_bookings.ferry_sailing_id', $sailingId))
            ->orderBy('attendees.id')
            ->get(['attendees.id', 'attendees.order_id', 'attendees.email', 'attendees.locale', 'orders.email as order_email']);
    }

    public function notificationOrderAttendees(int $eventId, array $orderIds): Collection
    {
        return DB::table('attendees')
            ->where('event_id', $eventId)
            ->whereIn('order_id', $orderIds)
            ->whereNull('deleted_at')
            ->where('status', '!=', 'CANCELLED')
            ->orderBy('id')
            ->get(['id', 'order_id', 'first_name', 'last_name', 'email']);
    }

    public function activeBookings(int $eventId): Builder
    {
        return self::activeBookingsQuery($eventId);
    }

    public static function activeBookingsQuery(int $eventId): Builder
    {
        return DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->where('attendee_ferry_bookings.event_id', $eventId)
            ->whereIn('attendee_ferry_bookings.status', ['RESERVED', 'CONFIRMED'])
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('attendees')
                ->whereColumn('attendees.id', 'attendee_ferry_bookings.attendee_id')
                ->where(fn ($attendee) => $attendee
                    ->where('attendees.status', 'CANCELLED')
                    ->orWhereNotNull('attendees.deleted_at')))
            ->where(fn ($query) => $query->whereNull('orders.refund_status')
                ->orWhere('orders.refund_status', '!=', 'REFUNDED')
                ->orWhereExists(fn ($requests) => $requests->selectRaw('1')->from('order_refund_requests')
                    ->whereColumn('order_refund_requests.order_id', 'orders.id')
                    ->where('order_refund_requests.status', 'COMPLETED')
                    ->where('order_refund_requests.keeps_ferry_bookings', true)))
            ->where(function ($query) {
                $query->where(fn ($reserved) => $reserved->where('orders.status', 'RESERVED')->where('orders.reserved_until', '>', now()))
                    ->orWhere('orders.status', 'AWAITING_OFFLINE_PAYMENT')
                    ->orWhere(fn ($completed) => $completed->where('orders.status', 'COMPLETED')->whereIn('orders.payment_status', ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED']));
            });
    }

    public function attendeeSailings(int $eventId, int $attendeeId): Collection
    {
        return $this->activeBookings($eventId)
            ->join('event_ferry_sailings', 'event_ferry_sailings.id', '=', 'attendee_ferry_bookings.ferry_sailing_id')
            ->join('events', 'events.id', '=', 'attendee_ferry_bookings.event_id')
            ->where('attendee_ferry_bookings.attendee_id', $attendeeId)
            ->get([
                'event_ferry_sailings.departs_at',
                'event_ferry_sailings.change_cutoff_hours',
                'event_ferry_sailings.manifest_locked',
                'events.timezone',
                'events.ferry_change_cutoff_hours',
            ]);
    }

    public function counts(int $eventId): Collection
    {
        return $this->activeBookings($eventId)
            ->select('attendee_ferry_bookings.ferry_sailing_id')
            ->selectRaw('count(*) as aggregate')
            ->groupBy('attendee_ferry_bookings.ferry_sailing_id')
            ->pluck('aggregate', 'attendee_ferry_bookings.ferry_sailing_id');
    }

    public function count(int $eventId, int $sailingId): int
    {
        return $this->activeBookings($eventId)->where('attendee_ferry_bookings.ferry_sailing_id', $sailingId)->count();
    }

    public function bookings(int $eventId, int $sailingId, ?string $search, bool $includeOrderReference, ?int $bookingId = null): Collection
    {
        $activeIds = $this->activeBookings($eventId)->select('attendee_ferry_bookings.id');

        return DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
            ->leftJoin('products', 'products.id', '=', 'attendees.product_id')
            ->leftJoin('event_ferry_sailings as pending_sailing', fn ($join) => $join
                ->on('pending_sailing.id', '=', 'attendee_ferry_bookings.provisional_sailing_id')
                ->on('pending_sailing.event_id', '=', 'attendee_ferry_bookings.event_id'))
            ->leftJoin('event_ferry_piers as pending_pier', fn ($join) => $join
                ->on('pending_pier.id', '=', 'pending_sailing.departure_pier_id')
                ->on('pending_pier.event_id', '=', 'attendee_ferry_bookings.event_id'))
            ->leftJoin('event_ferry_sailings as assigned_sailing', fn ($join) => $join
                ->on('assigned_sailing.id', '=', 'attendee_ferry_bookings.ferry_sailing_id')
                ->on('assigned_sailing.event_id', '=', 'attendee_ferry_bookings.event_id'))
            ->leftJoin('event_ferry_piers as assigned_pier', fn ($join) => $join
                ->on('assigned_pier.id', '=', 'assigned_sailing.departure_pier_id')
                ->on('assigned_pier.event_id', '=', 'attendee_ferry_bookings.event_id'))
            ->where('attendee_ferry_bookings.event_id', $eventId)
            ->where(fn ($query) => $query->where('attendee_ferry_bookings.ferry_sailing_id', $sailingId)
                ->orWhere('attendee_ferry_bookings.provisional_sailing_id', $sailingId))
            ->where(fn ($query) => $query->whereIn('attendee_ferry_bookings.id', $activeIds)
                ->orWhere(fn ($cancelled) => $cancelled
                    ->where('attendee_ferry_bookings.status', 'RELEASED')
                    ->where('attendee_ferry_bookings.refund_if_not_running', true)
                    ->whereExists(fn ($sailing) => $sailing->selectRaw('1')->from('event_ferry_sailings')
                        ->whereColumn('event_ferry_sailings.id', 'attendee_ferry_bookings.ferry_sailing_id')
                        ->where('event_ferry_sailings.confirmation_status', 'CANCELLED_NOT_MET'))))
            ->when($bookingId !== null, fn ($query) => $query->where('attendee_ferry_bookings.id', $bookingId))
            ->when($search !== null && $search !== '', function ($query) use ($search, $includeOrderReference) {
                $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $name = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
                    ? "CONCAT(COALESCE(attendees.first_name, ''), ' ', COALESCE(attendees.last_name, ''))"
                    : "COALESCE(attendees.first_name, '') || ' ' || COALESCE(attendees.last_name, '')";
                $query->where(function ($match) use ($term, $includeOrderReference, $name) {
                    $match->whereRaw("LOWER($name) LIKE ? ESCAPE '!'", [mb_strtolower($term)])
                        ->orWhereRaw("LOWER(COALESCE(attendees.email, '')) LIKE ? ESCAPE '!'", [mb_strtolower($term)]);
                    if ($includeOrderReference) {
                        $match->orWhereRaw("LOWER(COALESCE(orders.short_id, '')) LIKE ? ESCAPE '!'", [mb_strtolower($term)]);
                    }
                });
            })
            ->orderBy('attendee_ferry_bookings.id')
            ->get([
                'attendee_ferry_bookings.id', 'attendee_ferry_bookings.attendee_id',
                'attendee_ferry_bookings.ferry_sailing_id', 'attendee_ferry_bookings.direction',
                'attendee_ferry_bookings.created_at', 'attendees.first_name', 'attendees.last_name',
                'attendees.email', 'orders.short_id as order_short_id', 'orders.status as order_status',
                'attendee_ferry_bookings.status as booking_status', 'products.title as ticket_name',
                'attendee_ferry_bookings.refund_if_not_running', 'attendee_ferry_bookings.provisional_sailing_id',
                'attendee_ferry_bookings.backup_sailing_id', 'attendee_ferry_bookings.provisional_paid_at',
                'pending_sailing.id as pending_id', 'pending_sailing.departs_at as pending_departs_at',
                'pending_sailing.confirmation_status as pending_confirmation_status', 'pending_sailing.confirmation_deadline_at',
                'pending_pier.name as pending_pier_name', 'assigned_sailing.departs_at as assigned_departs_at',
                'assigned_sailing.confirmation_status as assigned_confirmation_status', 'assigned_pier.name as assigned_pier_name',
            ])->map(fn ($row) => [
                'id' => (int) $row->id,
                'attendee_id' => (int) $row->attendee_id,
                'ferry_sailing_id' => (int) $row->ferry_sailing_id,
                'direction' => $row->direction,
                'created_at' => $row->created_at,
                'attendee_name' => trim(($row->first_name ?? '').' '.($row->last_name ?? '')),
                'email' => $row->email,
                'order_short_id' => $includeOrderReference ? $row->order_short_id : null,
                'order_status' => $row->order_status,
                'booking_status' => $row->booking_status,
                'refund_if_not_running' => (bool) filter_var($row->refund_if_not_running, FILTER_VALIDATE_BOOLEAN),
                'ticket_name' => $row->ticket_name,
                'provisional_status' => (int) $row->provisional_sailing_id !== 0
                    ? ($row->provisional_paid_at !== null && $row->order_status === 'COMPLETED' ? 'OPTED_IN' : 'PENDING_CONFIRMATION')
                    : ($row->booking_status === 'RELEASED' && filter_var($row->refund_if_not_running, FILTER_VALIDATE_BOOLEAN)
                        && (int) $row->ferry_sailing_id === $sailingId
                        && $row->assigned_confirmation_status === 'CANCELLED_NOT_MET' ? 'CANCELLED_NOT_MET' : null),
                'backup_sailing_id' => (int) $row->provisional_sailing_id !== 0 && $row->backup_sailing_id !== null
                    ? (int) $row->backup_sailing_id : null,
                'pending_sailing' => (int) $row->provisional_sailing_id !== 0
                    ? [
                        'id' => (int) $row->pending_id,
                        'pier_name' => $row->pending_pier_name,
                        'departs_at' => $row->pending_departs_at,
                    ]
                    : ($row->booking_status === 'RELEASED' && filter_var($row->refund_if_not_running, FILTER_VALIDATE_BOOLEAN)
                        && (int) $row->ferry_sailing_id === $sailingId
                        && $row->assigned_confirmation_status === 'CANCELLED_NOT_MET'
                        ? [
                            'id' => $sailingId,
                            'pier_name' => $row->assigned_pier_name,
                            'departs_at' => $row->assigned_departs_at,
                        ] : null),
                'can_edit_backup_choice' => boolval((int) $row->provisional_sailing_id !== 0
                    && $row->pending_confirmation_status === 'PROVISIONAL'
                    && $row->confirmation_deadline_at !== null
                    && now()->lessThan($row->confirmation_deadline_at)),
            ]);
    }

    public function move(int $eventId, int $bookingId, int $targetId, bool $allowOverbook): int
    {
        return DB::transaction(function () use ($eventId, $bookingId, $targetId, $allowOverbook) {
            DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
            $sailingId = DB::table('attendee_ferry_bookings')->where('event_id', $eventId)->where('id', $bookingId)->value('ferry_sailing_id') ?? abort(404);
            $sailingId = (int) $sailingId;
            $ids = array_values(array_unique([$sailingId, $targetId]));
            sort($ids);
            $sailings = DB::table('event_ferry_sailings')->where('event_id', $eventId)
                ->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $sailings->get($sailingId) ?? abort(404);
            $target = $sailings->get($targetId);
            if ($target === null) {
                throw ValidationException::withMessages(['target_sailing_id' => __('validation.exists', ['attribute' => 'target sailing'])]);
            }
            $booking = DB::table('attendee_ferry_bookings')->where('event_id', $eventId)
                ->where('ferry_sailing_id', $sailingId)->where('id', $bookingId)->lockForUpdate()->first() ?? abort(404);
            if (! $this->activeBookings($eventId)->where('attendee_ferry_bookings.id', $bookingId)->exists()) {
                throw ValidationException::withMessages(['booking_id' => __('validation.prohibited', ['attribute' => 'booking'])]);
            }
            if ($source->direction !== $target->direction || $booking->direction !== $target->direction) {
                throw ValidationException::withMessages(['target_sailing_id' => __('validation.same', ['attribute' => 'target sailing direction', 'other' => 'booking direction'])]);
            }
            if ($sailingId === $targetId) {
                return $sailingId;
            }
            $capacity = $this->waitlist->capacitySnapshot($eventId, $targetId);
            if ((! $allowOverbook || $capacity['active_waitlist_holds'] > 0) && $capacity['public_available'] < 1) {
                throw ValidationException::withMessages(['target_sailing_id' => __('The selected ferry sailing is full.')]);
            }
            DB::table('attendee_ferry_bookings')->where('id', $bookingId)->update([
                'ferry_sailing_id' => $targetId,
                'provisional_sailing_id' => filter_var($booking->refund_if_not_running, FILTER_VALIDATE_BOOLEAN) ? null : $booking->provisional_sailing_id,
                'provisional_paid_at' => filter_var($booking->refund_if_not_running, FILTER_VALIDATE_BOOLEAN) ? null : $booking->provisional_paid_at,
                'price_fixed' => true,
                'updated_at' => now(),
            ]);

            return $sailingId;
        });
    }

    public function updateBackupChoice(int $eventId, int $bookingId, ?int $backupSailingId): void
    {
        DB::transaction(function () use ($eventId, $bookingId, $backupSailingId) {
            $event = DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
            $booking = DB::table('attendee_ferry_bookings')->where('event_id', $eventId)
                ->where('id', $bookingId)->lockForUpdate()->first() ?? abort(404);
            if (! in_array($booking->status, ['RESERVED', 'CONFIRMED'], true)
                || $booking->provisional_sailing_id === null
                || ! $this->activeBookings($eventId)->where('attendee_ferry_bookings.id', $bookingId)->exists()) {
                throw ValidationException::withMessages(['booking_id' => __('This booking has no editable pending sailing choice.')]);
            }

            $pendingSailingId = (int) $booking->provisional_sailing_id;
            $ids = array_values(array_unique(array_filter([
                $pendingSailingId,
                (int) $booking->ferry_sailing_id,
                $backupSailingId,
            ])));
            sort($ids);
            $lockedSailings = DB::table('event_ferry_sailings')
                ->where('event_id', $eventId)
                ->whereIn('id', $ids)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $pending = $lockedSailings->get($pendingSailingId);
            if ($pending === null || $pending->confirmation_status !== 'PROVISIONAL'
                || $pending->confirmation_deadline_at === null || now()->greaterThan($pending->confirmation_deadline_at)) {
                throw ValidationException::withMessages(['booking_id' => __('The pending sailing choice can no longer be changed.')]);
            }

            $assignedSailingId = $backupSailingId ?? $pendingSailingId;
            if ($backupSailingId !== null) {
                $backup = $lockedSailings->get($backupSailingId);
                if ($backup === null || $backup->confirmation_status !== 'CONFIRMED'
                    || $backup->direction !== $pending->direction || $backupSailingId === $pendingSailingId
                    || FerryDeparture::hasDeparted($backup, $event->timezone ?: 'UTC')) {
                    throw ValidationException::withMessages(['backup_sailing_id' => __('Select an available confirmed backup sailing.')]);
                }
                if ((int) $booking->ferry_sailing_id !== $backupSailingId
                    && $this->waitlist->capacitySnapshot($eventId, $backupSailingId)['public_available'] < 1) {
                    throw ValidationException::withMessages(['backup_sailing_id' => __('The selected ferry sailing is full.')]);
                }
            }

            $oldSailingId = (int) $booking->ferry_sailing_id;
            DB::table('attendee_ferry_bookings')->where('id', $bookingId)->update([
                'ferry_sailing_id' => $assignedSailingId,
                'backup_sailing_id' => $backupSailingId,
                'refund_if_not_running' => $backupSailingId === null,
                'updated_at' => now(),
            ]);
            if ($oldSailingId !== $assignedSailingId) {
                DB::afterCommit(fn () => $this->waitlist->processAvailableSeats($eventId, $oldSailingId));
            }
        });
    }
}

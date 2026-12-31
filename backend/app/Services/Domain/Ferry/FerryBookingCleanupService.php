<?php

namespace HiEvents\Services\Domain\Ferry;

use Illuminate\Support\Facades\DB;

class FerryBookingCleanupService
{
    public function __construct(
        private readonly FerryWaitlistService $waitlist,
    ) {}

    public function releaseInactiveBookings(int $eventId): void
    {
        DB::transaction(function () use ($eventId) {
            DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
            $inactiveOrders = DB::table('orders')->select('id')->where(function ($query) {
                $query->whereIn('status', ['CANCELLED', 'ABANDONED'])
                    ->orWhere(fn ($refunded) => $refunded->where('refund_status', 'REFUNDED')
                        ->whereNotExists(fn ($requests) => $requests->selectRaw('1')->from('order_refund_requests')
                            ->whereColumn('order_refund_requests.order_id', 'orders.id')
                            ->where('order_refund_requests.status', 'COMPLETED')
                            ->where('order_refund_requests.keeps_ferry_bookings', true)))
                    ->orWhere(function ($reserved) {
                        $reserved->where('status', 'RESERVED')
                            ->where(function ($expired) {
                                $expired->whereNull('reserved_until')
                                    ->orWhere('reserved_until', '<=', now());
                            });
                    });
            });
            $releasedSailingIds = DB::table('attendee_ferry_bookings')
                ->where('event_id', $eventId)
                ->whereIn('status', ['RESERVED', 'CONFIRMED'])
                ->whereIn('order_id', clone $inactiveOrders)
                ->pluck('ferry_sailing_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values();
            $cancelledWaitlistEntryIds = DB::table('ferry_waitlist_entries')
                ->where('event_id', $eventId)
                ->whereIn('order_id', clone $inactiveOrders)
                ->whereIn('status', ['WAITING', 'OFFERED', 'EXPIRED_KEPT_FIRST', 'PAUSED'])
                ->pluck('id');
            $waitlistSailingIds = DB::table('ferry_waitlist_entries')
                ->whereIn('id', $cancelledWaitlistEntryIds)
                ->pluck('ferry_sailing_id')
                ->map(fn ($id) => (int) $id);

            DB::table('attendee_ferry_bookings')
                ->where('event_id', $eventId)
                ->whereIn('status', ['RESERVED', 'CONFIRMED'])
                ->whereIn('order_id', clone $inactiveOrders)
                ->update(['status' => 'RELEASED', 'updated_at' => now()]);

            if ($cancelledWaitlistEntryIds->isNotEmpty()) {
                DB::table('ferry_waitlist_offers')
                    ->whereIn('ferry_waitlist_entry_id', $cancelledWaitlistEntryIds)
                    ->where('status', 'OFFERED')
                    ->update(['status' => 'RELEASED', 'updated_at' => now()]);
                DB::table('ferry_waitlist_entries')
                    ->whereIn('id', $cancelledWaitlistEntryIds)
                    ->update(['status' => 'LEFT', 'updated_at' => now()]);
            }

            foreach ($releasedSailingIds->merge($waitlistSailingIds)->unique()->sort()->values() as $sailingId) {
                $this->waitlist->processAvailableSeats($eventId, $sailingId);
            }
        });
    }
}

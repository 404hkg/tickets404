<?php

namespace HiEvents\Repository;

use HiEvents\Repository\Interfaces\FerryRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FerryRepository implements FerryRepositoryInterface
{
    public function lockEvent(int $eventId): void
    {
        DB::table('events')->where('id', $eventId)->lockForUpdate()->first() ?? abort(404);
    }

    public function piers(int $eventId): Collection
    {
        return DB::table('event_ferry_piers')->where('event_id', $eventId)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->get();
    }

    public function piersIncludingDeleted(int $eventId): Collection
    {
        return DB::table('event_ferry_piers')->where('event_id', $eventId)->get();
    }

    public function pier(int $eventId, int $id, bool $lock = false): object
    {
        $query = DB::table('event_ferry_piers')->where('event_id', $eventId)->where('id', $id)->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? abort(404);
    }

    public function sailings(int $eventId): Collection
    {
        return DB::table('event_ferry_sailings')->where('event_id', $eventId)->whereNull('deleted_at')->orderBy('departs_at')->orderBy('sort_order')->orderBy('id')->get();
    }

    public function sailing(int $eventId, int $id, bool $lock = false): object
    {
        $query = DB::table('event_ferry_sailings')->where('event_id', $eventId)->where('id', $id)->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? abort(404);
    }

    public function createPier(int $eventId, array $data): object
    {
        $id = DB::table('event_ferry_piers')->insertGetId([...$data, 'event_id' => $eventId, 'created_at' => now(), 'updated_at' => now()]);

        return $this->pier($eventId, $id);
    }

    public function updatePier(int $eventId, int $id, array $data): object
    {
        $this->pier($eventId, $id, true);
        DB::table('event_ferry_piers')->where('event_id', $eventId)->where('id', $id)->update([...$data, 'updated_at' => now()]);

        return $this->pier($eventId, $id);
    }

    public function deletePier(int $eventId, int $id): void
    {
        DB::table('event_ferry_piers')->where('event_id', $eventId)->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    public function pierInUse(int $eventId, int $id): bool
    {
        return DB::table('event_ferry_sailings')->where('event_id', $eventId)->where('departure_pier_id', $id)->whereNull('deleted_at')->exists();
    }

    public function createSailing(int $eventId, array $data): object
    {
        $id = DB::table('event_ferry_sailings')->insertGetId([...$data, 'event_id' => $eventId, 'created_at' => now(), 'updated_at' => now()]);

        return $this->sailing($eventId, $id);
    }

    public function updateSailing(int $eventId, int $id, array $data): object
    {
        $this->sailing($eventId, $id, true);
        DB::table('event_ferry_sailings')->where('event_id', $eventId)->where('id', $id)->whereNull('deleted_at')->update([...$data, 'updated_at' => now()]);

        return $this->sailing($eventId, $id);
    }

    public function deleteSailing(int $eventId, int $id): void
    {
        $this->sailing($eventId, $id, true);
        DB::table('event_ferry_sailings')->where('event_id', $eventId)->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    public function sailingHasActiveBookings(int $eventId, int $id): bool
    {
        return DB::table('attendee_ferry_bookings')
            ->join('orders', 'orders.id', '=', 'attendee_ferry_bookings.order_id')
            ->where('attendee_ferry_bookings.event_id', $eventId)
            ->where('attendee_ferry_bookings.ferry_sailing_id', $id)
            ->whereIn('attendee_ferry_bookings.status', ['RESERVED', 'CONFIRMED'])
            ->where(function ($refund) {
                $refund->whereNull('orders.refund_status')->orWhere('orders.refund_status', '!=', 'REFUNDED');
            })
            ->where(function ($query) {
                $query->where(function ($reserved) {
                    $reserved->where('orders.status', 'RESERVED')->where('orders.reserved_until', '>', now());
                })
                    ->orWhere('orders.status', 'AWAITING_OFFLINE_PAYMENT')
                    ->orWhere(function ($completed) {
                        $completed->where('orders.status', 'COMPLETED')
                            ->whereIn('orders.payment_status', ['PAYMENT_RECEIVED', 'NO_PAYMENT_REQUIRED'])
                            ->where(function ($refund) {
                                $refund->whereNull('orders.refund_status')->orWhere('orders.refund_status', '!=', 'REFUNDED');
                            });
                    });
            })
            ->exists();
    }

    public function timezone(int $eventId): string
    {
        return DB::table('events')->where('id', $eventId)->value('timezone') ?? 'UTC';
    }
}

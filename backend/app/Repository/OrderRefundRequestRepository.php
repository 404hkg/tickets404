<?php

namespace HiEvents\Repository;

use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Support\Facades\DB;

class OrderRefundRequestRepository
{
    public function __construct(
        private readonly TransactionLockService $locks,
        private readonly FerryWaitlistService $waitlist,
    ) {}

    public function lockOrder(int $eventId, int $orderId): ?object
    {
        $shortId = DB::table('orders')->where('event_id', $eventId)->where('id', $orderId)->value('short_id');
        if ($shortId === null) {
            return null;
        }
        $this->locks->lockOrder($shortId);

        return DB::table('orders')->where('event_id', $eventId)->where('id', $orderId)->lockForUpdate()->first();
    }

    public function find(int $orderId, string $requestId): ?object
    {
        return DB::table('order_refund_requests')->where('order_id', $orderId)->where('request_id', $requestId)->first();
    }

    public function hasPending(int $orderId): bool
    {
        return DB::table('order_refund_requests')->where('order_id', $orderId)->where('status', 'PENDING')->exists();
    }

    public function pending(int $orderId): ?object
    {
        return DB::table('order_refund_requests')->where('order_id', $orderId)->where('status', 'PENDING')->first();
    }

    public function latestFailed(int $orderId): ?object
    {
        return DB::table('order_refund_requests')->where('order_id', $orderId)->where('status', 'FAILED')
            ->orderByDesc('id')->first();
    }

    public function create(int $orderId, string $requestId, array $payload, int $amountMinor): void
    {
        DB::table('order_refund_requests')->insert([
            'order_id' => $orderId,
            'request_id' => $requestId,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'amount_minor' => $amountMinor,
            'status' => 'PENDING',
            'keeps_ferry_bookings' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function complete(int $orderId, string $requestId, bool $keepsFerryBookings): void
    {
        DB::table('order_refund_requests')->where('order_id', $orderId)->where('request_id', $requestId)
            ->update(['status' => 'COMPLETED', 'keeps_ferry_bookings' => $keepsFerryBookings, 'updated_at' => now()]);
    }

    public function fail(int $orderId, string $requestId): bool
    {
        return DB::table('order_refund_requests')->where('order_id', $orderId)->where('request_id', $requestId)
            ->where('status', 'PENDING')->update(['status' => 'FAILED', 'updated_at' => now()]) === 1;
    }

    public function clearFerryValidity(int $orderId): void
    {
        DB::table('order_refund_requests')->where('order_id', $orderId)
            ->update(['keeps_ferry_bookings' => false, 'updated_at' => now()]);
    }

    public function releaseFerryBookings(int $orderId, array $attendeeIds): void
    {
        $bookings = DB::table('attendee_ferry_bookings')->where('order_id', $orderId)
            ->whereIn('attendee_id', $attendeeIds)->whereIn('status', ['RESERVED', 'CONFIRMED']);
        $sailings = (clone $bookings)->distinct()->get(['event_id', 'ferry_sailing_id']);
        $bookings->update(['status' => 'RELEASED', 'updated_at' => now()]);

        if ($sailings->isNotEmpty()) {
            DB::afterCommit(function () use ($sailings) {
                foreach ($sailings as $sailing) {
                    $this->waitlist->processAvailableSeats((int) $sailing->event_id, (int) $sailing->ferry_sailing_id);
                }
            });
        }
    }
}

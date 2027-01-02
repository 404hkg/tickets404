<?php

namespace HiEvents\Repository;

use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use HiEvents\Values\MoneyValue;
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

    public function pendingAmounts(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $pendingOrderIds = DB::table('orders')
            ->whereIn('id', $orderIds)
            ->whereIn('refund_status', ['REFUND_PENDING', 'REFUND_FAILED'])
            ->pluck('id')
            ->all();
        if ($pendingOrderIds === []) {
            return [];
        }

        $amounts = DB::table('order_refunds')
            ->whereIn('order_id', $pendingOrderIds)
            ->where('status', 'pending_manual')
            ->selectRaw('order_id, SUM(amount) as amount')
            ->groupBy('order_id')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->order_id => (float) $row->amount])
            ->all();
        $requests = DB::table('order_refund_requests')
            ->join('orders', 'orders.id', '=', 'order_refund_requests.order_id')
            ->whereIn('order_refund_requests.order_id', $pendingOrderIds)
            ->whereIn('order_refund_requests.status', ['PENDING', 'FAILED', 'COMPLETED'])
            ->orderBy('order_refund_requests.id')
            ->get(['order_refund_requests.order_id', 'order_refund_requests.amount_minor', 'orders.currency'])
            ->groupBy('order_id');
        foreach ($pendingOrderIds as $orderId) {
            $amounts[(int) $orderId] ??= $requests->get($orderId)?->last()
                ? MoneyValue::fromMinorUnit(
                    (int) $requests->get($orderId)->last()->amount_minor,
                    $requests->get($orderId)->last()->currency,
                )->toFloat()
                : null;
        }

        return array_filter($amounts, fn (?float $amount) => $amount !== null);
    }

    public function pendingAttendeeIds(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $latestRequests = DB::table('order_refund_requests')
            ->whereIn('order_id', $orderIds)
            ->selectRaw('MAX(id)')
            ->groupBy('order_id');

        return DB::table('orders')
            ->join('order_refund_requests', 'order_refund_requests.order_id', '=', 'orders.id')
            ->whereIn('orders.id', $orderIds)
            ->where('orders.refund_status', 'REFUND_PENDING')
            ->whereIn('order_refund_requests.id', $latestRequests)
            ->whereIn('order_refund_requests.status', ['PENDING', 'COMPLETED'])
            ->get(['order_refund_requests.payload'])
            ->flatMap(fn (object $request) => json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR)['affected_attendee_ids'] ?? [])
            ->map(fn (int|string $id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function manualRefundAmount(int $orderId): ?float
    {
        $amount = (float) DB::table('order_refunds')->where('order_id', $orderId)
            ->where('status', 'pending_manual')->sum('amount');
        if ($amount > 0) {
            return $amount;
        }

        $request = $this->pending($orderId) ?? $this->latestFailed($orderId);
        if ($request === null) {
            return null;
        }
        $payload = json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR);
        if (! ($payload['manual_payout'] ?? false)) {
            return null;
        }

        $currency = DB::table('orders')->where('id', $orderId)->value('currency');

        return MoneyValue::fromMinorUnit((int) $request->amount_minor, $currency)->toFloat();
    }

    public function manualRefundRequests(int $orderId): array
    {
        $refunds = DB::table('order_refunds')->where('order_id', $orderId)
            ->where('status', 'pending_manual')->get(['refund_id']);
        if ($refunds->isNotEmpty()) {
            $requestIds = $refunds->map(fn (object $refund) => str_starts_with($refund->refund_id, 'offline_manual_')
                ? substr($refund->refund_id, strlen('offline_manual_'))
                : null)->filter()->all();

            return $requestIds === [] ? [] : DB::table('order_refund_requests')
                ->where('order_id', $orderId)->whereIn('request_id', $requestIds)->get()->all();
        }

        $request = $this->pending($orderId) ?? $this->latestFailed($orderId);
        if ($request === null || ! (json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR)['manual_payout'] ?? false)) {
            return [];
        }

        return [$request];
    }

    public function completePendingManualRefunds(int $orderId, ?string $note): bool
    {
        $updates = ['status' => 'succeeded', 'updated_at' => now()];
        if ($note !== null && $note !== '') {
            $updates['reason'] = $note;
        }

        return DB::table('order_refunds')->where('order_id', $orderId)
            ->where('status', 'pending_manual')->update($updates) > 0;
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

<?php

namespace HiEvents\Jobs\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderCancelService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExpireOfflinePaymentOrdersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(
        OrderRepositoryInterface $orders,
        TransactionLockService $lockService,
        DatabaseManager $database,
        OrderCancelService $cancelService,
    ): void {
        $now = Carbon::now('UTC');
        $expiredOrders = $orders->findWhere([
            OrderDomainObjectAbstract::STATUS => OrderStatus::AWAITING_OFFLINE_PAYMENT->name,
            ['payment_due_at', '<=', $now->toDateTimeString()],
            ['payment_due_at', '!=', null],
            ['payment_proof_submitted_at', '=', null],
        ], limit: 100);

        foreach ($expiredOrders as $expiredOrder) {
            try {
                $database->transaction(function () use ($orders, $lockService, $cancelService, $expiredOrder, $now) {
                    $lockService->lockOrder($expiredOrder->getShortId());
                    $order = $orders->findById($expiredOrder->getId());

                    if (
                        ! $order instanceof OrderDomainObject
                        || $order->getStatus() !== OrderStatus::AWAITING_OFFLINE_PAYMENT->name
                        || $order->getPaymentProofSubmittedAt() !== null
                        || $order->getPaymentDueAt() === null
                        || Carbon::parse($order->getPaymentDueAt())->isAfter($now)
                    ) {
                        return;
                    }

                    $cancelService->cancelOrder($order, paymentHoldExpired: true);
                });
            } catch (Throwable $exception) {
                Log::error('Failed to expire an offline payment order', [
                    'order_id' => $expiredOrder->getId(),
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}

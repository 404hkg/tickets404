<?php

namespace HiEvents\Services\Domain\Order;

use Brick\Money\Money;
use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\OrderRefundStatus;
use HiEvents\Repository\Interfaces\OrderRefundRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsRefundService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use HiEvents\Values\MoneyValue;
use Illuminate\Support\Str;

class OfflineOrderRefundService
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderRefundRepositoryInterface $orderRefundRepository,
        private readonly EventStatisticsRefundService $eventStatisticsRefundService,
        private readonly DomainEventDispatcherService $domainEventDispatcherService,
    ) {}

    public function refundOrder(
        OrderDomainObject $order,
        MoneyValue $amount,
        bool $manualPayout = false,
        ?string $requestId = null,
    ): void {
        $refundedAmount = $amount->toFloat();

        $this->orderRefundRepository->create([
            'order_id' => $order->getId(),
            'payment_provider' => PaymentProviders::OFFLINE->value,
            'refund_id' => $manualPayout
                ? 'offline_manual_'.($requestId ?? Str::uuid()->toString())
                : 'offline_'.Str::uuid()->toString(),
            'amount' => $refundedAmount,
            'currency' => $order->getCurrency(),
            'status' => $manualPayout ? 'pending_manual' : 'succeeded',
        ]);

        if ($manualPayout) {
            $this->orderRepository->updateFromArray($order->getId(), [
                OrderDomainObjectAbstract::REFUND_STATUS => OrderRefundStatus::REFUND_PENDING->name,
            ]);

            return;
        }

        $this->orderRepository->increment(
            id: $order->getId(),
            column: OrderDomainObjectAbstract::TOTAL_REFUNDED,
            amount: $refundedAmount,
        );

        $refundStatus = $amount->getMoney()->plus(Money::of((string) $order->getTotalRefunded(), $order->getCurrency()))
            ->isGreaterThanOrEqualTo(Money::of((string) $order->getTotalGross(), $order->getCurrency()))
            ? OrderRefundStatus::REFUNDED->name
            : OrderRefundStatus::PARTIALLY_REFUNDED->name;

        $this->orderRepository->updateFromArray($order->getId(), [
            OrderDomainObjectAbstract::REFUND_STATUS => $refundStatus,
        ]);

        $this->eventStatisticsRefundService->updateForRefund($order, $amount);

        $this->domainEventDispatcherService->dispatch(
            new OrderEvent(
                type: DomainEventType::ORDER_REFUNDED,
                orderId: $order->getId(),
            ),
        );
    }
}

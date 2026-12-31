<?php

namespace HiEvents\Listeners\Ferry;

use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\Events\OrderStatusChangedEvent;
use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;

class ProcessProvisionalFerryOnOrderStatusChanged
{
    public function __construct(private readonly ProvisionalFerrySailingService $sailings) {}

    public function handle(OrderStatusChangedEvent $event): void
    {
        if ($event->order->isOrderCompleted()
            && in_array($event->order->getPaymentStatus(), [
                OrderPaymentStatus::PAYMENT_RECEIVED->name,
                OrderPaymentStatus::NO_PAYMENT_REQUIRED->name,
            ], true)) {
            $this->sailings->processPaidOrder($event->order->getId());
        }
    }
}

<?php

declare(strict_types=1);

namespace HiEvents\Services\Domain\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class RefundPolicyAcknowledgementService
{
    public function __construct(
        private readonly EventRepositoryInterface $eventRepository,
        private readonly OrderRepositoryInterface $orderRepository,
    ) {}

    public function accept(OrderDomainObject $order, bool $acknowledged): void
    {
        $event = $this->eventRepository->findById($order->getEventId());
        if ($event === null) {
            throw new ResourceNotFoundException(__('Event not found'));
        }

        $hasPolicy = trim($event->getRefundPolicy() ?? '') !== '';

        if ($hasPolicy && $event->getRequireRefundPolicyAcknowledgement() && ! $acknowledged) {
            throw ValidationException::withMessages([
                'refund_policy_acknowledged' => __('Customers must acknowledge the policy before completing their order.'),
            ]);
        }

        if ($hasPolicy && $acknowledged && $order->getRefundPolicyAcknowledgedAt() === null) {
            $this->orderRepository->updateFromArray($order->getId(), [
                'refund_policy_acknowledged_at' => Carbon::now('UTC')->toDateTimeString(),
            ]);
        }
    }
}

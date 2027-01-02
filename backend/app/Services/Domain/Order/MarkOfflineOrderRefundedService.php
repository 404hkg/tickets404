<?php

namespace HiEvents\Services\Domain\Order;

use Brick\Money\Money;
use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\DomainObjects\Status\OrderRefundStatus;
use HiEvents\Exceptions\ResourceNotFoundException;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRefundRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\OrderRefundRequestRepository;
use HiEvents\Services\Application\Handlers\Attendee\DTO\PartialEditAttendeeDTO;
use HiEvents\Services\Application\Handlers\Attendee\PartialEditAttendeeHandler;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsRefundService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use HiEvents\Values\MoneyValue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Validation\ValidationException;

class MarkOfflineOrderRefundedService
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderRefundRepositoryInterface $orderRefunds,
        private readonly OrderRefundRequestRepository $refundRequests,
        private readonly AttendeeRepositoryInterface $attendees,
        private readonly PartialEditAttendeeHandler $attendeeHandler,
        private readonly EventStatisticsRefundService $eventStatistics,
        private readonly DomainEventDispatcherService $domainEvents,
    ) {}

    public function mark(int $eventId, int $orderId, ?string $note): OrderDomainObject
    {
        return $this->database->transaction(function () use ($eventId, $orderId, $note) {
            $row = $this->refundRequests->lockOrder($eventId, $orderId);
            if ($row === null) {
                throw new ResourceNotFoundException(__('Order not found'));
            }
            if (! in_array($row->refund_status, [
                OrderRefundStatus::REFUND_PENDING->name,
                OrderRefundStatus::REFUND_FAILED->name,
            ], true)) {
                throw ValidationException::withMessages(['refund_status' => __('This order has no pending or failed refund.')]);
            }

            $order = $this->orders->findFirstWhere([
                OrderDomainObjectAbstract::ID => $orderId,
                OrderDomainObjectAbstract::EVENT_ID => $eventId,
            ]);
            if ($order === null || ! $order->isPaidOutsidePlatform()) {
                throw ValidationException::withMessages(['refund_status' => __('Only offline refunds can be marked as refunded manually.')]);
            }

            $amount = $this->refundRequests->manualRefundAmount($orderId);
            if ($amount === null || $amount <= 0) {
                throw ValidationException::withMessages(['refund_status' => __('No manual refund amount was found for this order.')]);
            }

            $refundAmount = MoneyValue::fromFloat($amount, $order->getCurrency());
            $totalRefunded = Money::of((string) $order->getTotalRefunded(), $order->getCurrency())
                ->plus($refundAmount->getMoney());
            if ($totalRefunded->isGreaterThan(Money::of((string) $order->getTotalGross(), $order->getCurrency()))) {
                throw ValidationException::withMessages(['refund_status' => __('The refund amount exceeds the order total.')]);
            }

            if (! $this->refundRequests->completePendingManualRefunds($orderId, $note)) {
                $this->orderRefunds->create([
                    'order_id' => $orderId,
                    'payment_provider' => $order->getPaymentProvider() ?? PaymentProviders::OFFLINE->value,
                    'refund_id' => 'offline_manual_completed_'.$orderId.'_'.now()->timestamp,
                    'amount' => $amount,
                    'currency' => $order->getCurrency(),
                    'status' => 'succeeded',
                    'reason' => $note,
                ]);
            }

            $attendeeIds = [];
            foreach ($this->refundRequests->manualRefundRequests($orderId) as $request) {
                $payload = json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR);
                $this->refundRequests->complete($orderId, $request->request_id, false);
                $attendeeIds = array_merge($attendeeIds, array_map('intval', $payload['affected_attendee_ids'] ?? []));
            }
            $attendeeIds = array_values(array_unique($attendeeIds));
            $activeAttendees = $this->attendees
                ->findWhere(['order_id' => $orderId, 'event_id' => $eventId])
                ->filter(fn (AttendeeDomainObject $attendee) => in_array($attendee->getId(), $attendeeIds, true)
                    && $attendee->getStatus() === AttendeeStatus::ACTIVE->name);
            foreach ($activeAttendees as $attendee) {
                $this->attendeeHandler->handle(new PartialEditAttendeeDTO(
                    attendee_id: $attendee->getId(),
                    event_id: $eventId,
                    first_name: null,
                    last_name: null,
                    email: null,
                    status: AttendeeStatus::CANCELLED->name,
                ));
            }
            $this->refundRequests->releaseFerryBookings($orderId, $attendeeIds);

            $this->orders->updateFromArray($orderId, [
                OrderDomainObjectAbstract::TOTAL_REFUNDED => $totalRefunded->getAmount()->toFloat(),
                OrderDomainObjectAbstract::REFUND_STATUS => $totalRefunded->isEqualTo(
                    Money::of((string) $order->getTotalGross(), $order->getCurrency())
                ) ? OrderRefundStatus::REFUNDED->name : OrderRefundStatus::PARTIALLY_REFUNDED->name,
            ]);
            $this->eventStatistics->updateForRefund($order, $refundAmount);
            $this->domainEvents->dispatch(new OrderEvent(
                type: DomainEventType::ORDER_REFUNDED,
                orderId: $orderId,
            ));

            return $this->orders->findById($orderId);
        });
    }
}

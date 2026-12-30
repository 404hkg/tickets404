<?php

namespace HiEvents\Services\Application\Handlers\Order;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Exceptions\RefundRequestFailedException;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\OrderRefundRequestRepository;
use HiEvents\Services\Application\Handlers\Order\DTO\CancelOrderDTO;
use HiEvents\Services\Domain\Order\GroupRefundNotificationService;
use HiEvents\Services\Domain\Order\OrderCancelService;
use HiEvents\Values\MoneyValue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

class CancelOrderHandler
{
    public function __construct(
        private readonly OrderCancelService $orderCancelService,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly DatabaseManager $databaseManager,
        private readonly OrderRefundRequestRepository $requests,
        private readonly AttendeeRepositoryInterface $attendees,
        private readonly GroupRefundNotificationService $notifications,
        private readonly GroupRefundOrderHandler $groupRefunds,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws Throwable
     * @throws ResourceConflictException
     */
    public function handle(CancelOrderDTO $cancelOrderDTO): OrderDomainObject
    {
        if ($cancelOrderDTO->refund) {
            $order = $this->orderRepository->findFirstWhere([
                OrderDomainObjectAbstract::EVENT_ID => $cancelOrderDTO->eventId,
                OrderDomainObjectAbstract::ID => $cancelOrderDTO->orderId,
            ]);
            if (! $order) {
                throw new ResourceNotFoundException(__('Order not found'));
            }
            $pending = $this->requests->pending($order->getId());
            $pendingPayload = $pending ? json_decode($pending->payload, true, flags: JSON_THROW_ON_ERROR) : null;
            $failed = $pending === null && $order->isOrderCancelled() ? $this->requests->latestFailed($order->getId()) : null;
            $failedPayload = $failed ? json_decode($failed->payload, true, flags: JSON_THROW_ON_ERROR) : null;
            if (($pendingPayload['cancel_order_refund'] ?? false) || ($failedPayload['cancel_order_refund'] ?? false)
                || (! $order->isOrderCancelled() && $order->isRefundable())) {
                return $this->cancelWithRefund($cancelOrderDTO, $pending, $pendingPayload, $failed);
            }
        }

        return $this->databaseManager->transaction(function () use ($cancelOrderDTO) {
            if ($this->requests->lockOrder($cancelOrderDTO->eventId, $cancelOrderDTO->orderId) === null) {
                throw new ResourceNotFoundException(__('Order not found'));
            }
            if ($this->requests->hasPending($cancelOrderDTO->orderId)) {
                throw new ResourceConflictException(__('There is already a refund pending for this order.'));
            }

            $order = $this->orderRepository
                ->findFirstWhere([
                    OrderDomainObjectAbstract::EVENT_ID => $cancelOrderDTO->eventId,
                    OrderDomainObjectAbstract::ID => $cancelOrderDTO->orderId,
                ]);

            if (! $order) {
                throw new ResourceNotFoundException(__('Order not found'));
            }

            if ($order->isOrderCancelled()) {
                throw new ResourceConflictException(__('Order already cancelled'));
            }
            if ($cancelOrderDTO->refund && $order->isRefundable()) {
                throw new ResourceConflictException(__('The order changed. Please retry.'));
            }

            $affected = $cancelOrderDTO->notifyBuyer === true
                ? $this->attendees->findWhere(['order_id' => $order->getId(), 'event_id' => $order->getEventId()])
                    ->filter(fn (AttendeeDomainObject $attendee) => $attendee->getStatus() === AttendeeStatus::ACTIVE->name)
                    ->map(fn (AttendeeDomainObject $attendee) => $attendee->getId())->values()->all()
                : [];
            $this->orderCancelService->cancelOrder($order, $cancelOrderDTO->notifyBuyer === null);

            if ($cancelOrderDTO->notifyBuyer === true && (! $cancelOrderDTO->refund || ! $order->isRefundable())) {
                $this->notifications->notify($this->orderRepository->findById($order->getId()), $affected, MoneyValue::zero($order->getCurrency()));
            }

            return $this->orderRepository->findById($order->getId());
        });
    }

    private function cancelWithRefund(CancelOrderDTO $dto, ?object $pending, ?array $pendingPayload, ?object $failed): OrderDomainObject
    {
        $input = [
            'request_id' => ($pendingPayload['cancel_order_refund'] ?? false) ? $pending->request_id : (string) Str::uuid(),
            'refund_type' => 'FULL',
            'ticket_action' => 'VOID_ALL',
            'notify_buyer' => $dto->notifyBuyer ?? true,
            'cancel_order_refund' => true,
            'retry_cancel_request_id' => ($pendingPayload['cancel_order_refund'] ?? false)
                ? ($pendingPayload['retry_cancel_request_id'] ?? null) : $failed?->request_id,
        ];
        $this->groupRefunds->prepare($dto->eventId, $dto->orderId, $input);

        $stripeRefundId = null;
        try {
            return $this->databaseManager->transaction(function () use ($dto, $input, &$stripeRefundId) {
                $this->requests->lockOrder($dto->eventId, $dto->orderId) ?? throw new ResourceNotFoundException;
                $order = $this->orderRepository->findFirstWhere([
                    OrderDomainObjectAbstract::EVENT_ID => $dto->eventId,
                    OrderDomainObjectAbstract::ID => $dto->orderId,
                ]) ?? throw new ResourceNotFoundException;
                $request = $this->requests->find($dto->orderId, $input['request_id']);
                if ($request->status === 'COMPLETED') {
                    return $order;
                }
                if (! $order->isOrderCancelled()) {
                    $this->orderCancelService->cancelOrder($order, false);
                }

                return $this->groupRefunds->execute(
                    $dto->eventId,
                    $dto->orderId,
                    $input,
                    function (string $refundId) use (&$stripeRefundId) {
                        $stripeRefundId = $refundId;
                    },
                );
            });
        } catch (RefundRequestFailedException $exception) {
            $this->groupRefunds->markFailed($dto->eventId, $dto->orderId, $input['request_id']);

            throw $exception;
        } catch (Throwable $exception) {
            if ($stripeRefundId !== null) {
                $this->logger->error('Stripe refund succeeded but local cancellation changes failed', [
                    'order_id' => $dto->orderId,
                    'request_id' => $input['request_id'],
                    'stripe_refund_id' => $stripeRefundId,
                    'exception' => $exception,
                ]);
                throw new RefundNotPossibleException(__('The refund was submitted but local updates failed. Retry with the same request ID.'));
            }

            throw $exception;
        }
    }
}

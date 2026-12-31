<?php

namespace HiEvents\Services\Application\Handlers\Order;

use Brick\Math\Exception\MathException;
use Brick\Money\Money;
use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\DomainObjects\Status\OrderRefundStatus;
use HiEvents\DomainObjects\StripePaymentDomainObject;
use HiEvents\Enterprise\Seating\Services\Domain\SeatingEventLockService;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Exceptions\RefundRequestFailedException;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\OrderRefundRequestRepository;
use HiEvents\Services\Application\Handlers\Attendee\DTO\PartialEditAttendeeDTO;
use HiEvents\Services\Application\Handlers\Attendee\PartialEditAttendeeHandler;
use HiEvents\Services\Domain\Order\GroupRefundNotificationService;
use HiEvents\Services\Domain\Order\OfflineOrderRefundService;
use HiEvents\Services\Domain\Order\OrderCancelService;
use HiEvents\Services\Domain\Order\RefundProcessingFeeService;
use HiEvents\Services\Domain\Payment\Stripe\StripePaymentIntentRefundService;
use HiEvents\Services\Infrastructure\Stripe\StripeClientFactory;
use HiEvents\Values\MoneyValue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Psr\Log\LoggerInterface;
use Stripe\Exception\ApiErrorException;
use Stripe\Refund;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

class GroupRefundOrderHandler
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly OrderRepositoryInterface $orders,
        private readonly AttendeeRepositoryInterface $attendees,
        private readonly OrderRefundRequestRepository $requests,
        private readonly PartialEditAttendeeHandler $attendeeHandler,
        private readonly OfflineOrderRefundService $offlineRefunds,
        private readonly StripePaymentIntentRefundService $stripeRefunds,
        private readonly StripeClientFactory $stripeClients,
        private readonly GroupRefundNotificationService $notifications,
        private readonly LoggerInterface $logger,
        private readonly SeatingEventLockService $seatingEventLock,
        private readonly OrderCancelService $orderCancelService,
        private readonly RefundProcessingFeeService $refundProcessingFeeService,
    ) {}

    public function handle(int $eventId, int $orderId, array $input): OrderDomainObject
    {
        $this->prepare($eventId, $orderId, $input);

        return $this->execute($eventId, $orderId, $input);
    }

    public function prepare(int $eventId, int $orderId, array $input): void
    {
        $requestId = $input['request_id'];
        $payload = $this->payload($input);

        $this->database->transaction(function () use ($eventId, $orderId, $requestId, $payload, $input) {
            $row = $this->requests->lockOrder($eventId, $orderId);
            if ($row === null) {
                throw new ResourceNotFoundException;
            }

            $existing = $this->requests->find($orderId, $requestId);
            if ($existing !== null) {
                $existingPayload = json_decode($existing->payload, true, flags: JSON_THROW_ON_ERROR);
                unset($existingPayload['affected_attendee_ids']);
                $existingPayload['cancel_order_refund'] ??= false;
                $existingPayload['retry_cancel_request_id'] ??= null;
                $existingPayload['include_processing_fee'] ??= null;
                $existingPayload['manual_payout'] ??= false;
                if ($existingPayload !== $payload) {
                    throw ValidationException::withMessages(['request_id' => __('The request ID has already been used with different refund details.')]);
                }
                if ($existing->status === 'FAILED') {
                    throw new RefundRequestFailedException(__('This refund has failed.'));
                }
                if ($existing->status === 'PENDING' && isset($existing->created_at)
                    && Carbon::parse($existing->created_at)->addHours(23)->isPast()) {
                    throw new RefundNotPossibleException(__('This refund requires manual reconciliation before it can be retried.'));
                }

                return;
            }

            if ($this->requests->hasPending($orderId) || $row->refund_status === OrderRefundStatus::REFUND_PENDING->name) {
                throw new RefundNotPossibleException(__('There is already a refund pending for this order.'));
            }

            $order = $this->fetchOrder($eventId, $orderId);
            $retrySnapshot = null;
            if ($payload['cancel_order_refund'] && $order->isOrderCancelled()) {
                $previous = $payload['retry_cancel_request_id'] === null
                    ? null : $this->requests->find($orderId, $payload['retry_cancel_request_id']);
                $previousPayload = $previous === null ? null : json_decode($previous->payload, true, flags: JSON_THROW_ON_ERROR);
                if ($previous === null || $previous->status !== 'FAILED' || ! ($previousPayload['cancel_order_refund'] ?? false)) {
                    throw new ResourceConflictException(__('Order already cancelled'));
                }
                $retrySnapshot = $previousPayload['affected_attendee_ids'];
            }
            if ($order->isOrderAwaitingOfflinePayment() || $order->getRefundStatus() === OrderRefundStatus::REFUNDED->name) {
                throw new RefundNotPossibleException(__('This order cannot be refunded.'));
            }
            if (! $order->isPaidOutsidePlatform() && ! $order->getStripePayment()) {
                throw new RefundNotPossibleException(__('There is no Stripe data associated with this order.'));
            }

            $remaining = Money::of((string) $row->total_gross, $row->currency)
                ->minus(Money::of((string) $row->total_refunded, $row->currency))->getMinorAmount()->toInt();
            $available = $remaining;
            if ($payload['include_processing_fee'] === false) {
                $fee = MoneyValue::fromFloat(
                    $this->refundProcessingFeeService->forOrder($order),
                    $order->getCurrency(),
                )->toMinorUnit();
                $available = max(0, $available - $fee);
            }
            try {
                $amount = $payload['refund_type'] === 'FULL'
                    ? (isset($input['amount'])
                        ? Money::of((string) $input['amount'], $row->currency)->getMinorAmount()->toInt()
                        : $available)
                    : Money::of((string) ($input['amount'] ?? ''), $row->currency)->getMinorAmount()->toInt();
                if ($payload['refund_type'] === 'FULL' && $amount !== $available) {
                    throw ValidationException::withMessages(['amount' => __('The full refund amount must equal the amount available to refund.')]);
                }
            } catch (MathException $exception) {
                throw ValidationException::withMessages(['amount' => __('The refund amount is invalid for this currency.')]);
            }
            if ($amount <= 0 || $amount > $available) {
                throw new RefundNotPossibleException(__('The refund amount cannot exceed the amount available to refund.'));
            }

            $this->seatingEventLock->lock($eventId);
            $snapshot = $payload;
            $snapshot['affected_attendee_ids'] = $retrySnapshot ?? $this->affectedAttendees($order, $payload);
            $this->requests->create($orderId, $requestId, $snapshot, $amount);
        });
    }

    public function execute(int $eventId, int $orderId, array $input, ?callable $stripeAccepted = null): OrderDomainObject
    {
        $requestId = $input['request_id'];
        $stripeRefundId = null;
        $stripeFailed = false;
        try {
            $result = $this->database->transaction(function () use ($eventId, $orderId, $requestId, &$stripeRefundId, &$stripeFailed, $stripeAccepted) {
                $this->requests->lockOrder($eventId, $orderId) ?? throw new ResourceNotFoundException;
                $request = $this->requests->find($orderId, $requestId);
                $order = $this->fetchOrder($eventId, $orderId);
                if ($request->status === 'COMPLETED') {
                    return $order;
                }
                if ($request->status === 'FAILED') {
                    throw new RefundRequestFailedException(__('This refund has failed.'));
                }

                $amount = MoneyValue::fromMinorUnit((int) $request->amount_minor, $order->getCurrency());

                if ($order->isPaidOutsidePlatform()) {
                    $requestPayload = json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR);
                    $this->offlineRefunds->refundOrder(
                        $order,
                        $amount,
                        (bool) ($requestPayload['manual_payout'] ?? false),
                        $requestId,
                    );
                } else {
                    $payment = $order->getStripePayment();
                    $refund = $this->stripeRefunds->refundPayment(
                        amount: $amount,
                        alreadyRefunded: MoneyValue::zero($order->getCurrency()),
                        failedRefundCount: 0,
                        payment: $payment,
                        stripeClient: $this->stripeClients->createForPlatform($payment->getStripePlatformEnum()),
                        notifyBuyer: false,
                        requestId: $requestId,
                        orderId: $orderId,
                    );
                    $stripeRefundId = $refund->id;
                    if ($stripeAccepted !== null && ! in_array($refund->status, [Refund::STATUS_FAILED, Refund::STATUS_CANCELED], true)) {
                        $stripeAccepted($stripeRefundId);
                    }
                    $this->orders->updateFromArray($orderId, [OrderDomainObjectAbstract::REFUND_STATUS => OrderRefundStatus::REFUND_PENDING->name]);
                    if (in_array($refund->status, [Refund::STATUS_FAILED, Refund::STATUS_CANCELED], true)) {
                        $this->requests->fail($orderId, $requestId);
                        $this->orders->updateFromArray($orderId, [OrderDomainObjectAbstract::REFUND_STATUS => OrderRefundStatus::REFUND_FAILED->name]);
                        $stripeFailed = true;

                        return $this->orders->findById($orderId);
                    }

                    return $this->orders->findById($orderId);
                }

                $this->complete($order, $requestId, json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR), $amount);

                return $this->orders->findById($orderId);
            });
            if ($stripeFailed) {
                throw new RefundRequestFailedException(__('This refund has failed.'));
            }

            return $result;
        } catch (Throwable $exception) {
            if ($stripeRefundId === null && $exception instanceof ApiErrorException
                && $exception->getHttpStatus() >= 400 && $exception->getHttpStatus() < 500
                && ! in_array($exception->getHttpStatus(), [409, 429], true)) {
                $this->markFailed($eventId, $orderId, $requestId);
                throw new RefundRequestFailedException(__('This refund has failed.'), previous: $exception);
            }
            if ($stripeRefundId !== null && ! $stripeFailed) {
                $this->logger->error('Stripe refund succeeded but local refund changes failed', [
                    'order_id' => $orderId,
                    'request_id' => $requestId,
                    'stripe_refund_id' => $stripeRefundId,
                    'exception' => $exception,
                ]);
                throw new RefundNotPossibleException(__('The refund was submitted but local updates failed. Retry with the same request ID.'));
            }

            throw $exception;
        }
    }

    public function markFailed(int $eventId, int $orderId, string $requestId): void
    {
        $this->database->transaction(function () use ($eventId, $orderId, $requestId) {
            $this->requests->lockOrder($eventId, $orderId) ?? throw new ResourceNotFoundException;
            if ($this->requests->fail($orderId, $requestId)) {
                $this->orders->updateFromArray($orderId, [
                    OrderDomainObjectAbstract::REFUND_STATUS => OrderRefundStatus::REFUND_FAILED->name,
                ]);
            }
        });
    }

    public function handleStripeResult(OrderDomainObject $order, string $requestId, bool $succeeded): void
    {
        $request = $this->requests->find($order->getId(), $requestId);
        if ($request === null || $request->status !== 'PENDING') {
            return;
        }
        if (! $succeeded) {
            $this->requests->fail($order->getId(), $requestId);

            return;
        }

        $this->complete(
            $order,
            $requestId,
            json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR),
            MoneyValue::fromMinorUnit((int) $request->amount_minor, $order->getCurrency()),
        );
    }

    private function complete(OrderDomainObject $order, string $requestId, array $payload, MoneyValue $amount): void
    {
        if (($payload['cancel_order_refund'] ?? false) && ! $order->isOrderCancelled()) {
            $this->orderCancelService->cancelOrder($order, false);
        }
        $affected = $payload['affected_attendee_ids'];
        $active = $affected === [] ? [] : $this->affectedAttendees($order, [
            'ticket_action' => 'VOID_SELECTED',
            'attendee_ids' => $affected,
        ], false);
        foreach ($active as $attendeeId) {
            $this->attendeeHandler->handle(new PartialEditAttendeeDTO(
                attendee_id: $attendeeId,
                event_id: $order->getEventId(),
                first_name: null,
                last_name: null,
                email: null,
                status: AttendeeStatus::CANCELLED->name,
            ));
        }
        $this->requests->releaseFerryBookings($order->getId(), $affected);
        $this->requests->complete($order->getId(), $requestId, $payload['ticket_action'] !== 'VOID_ALL');
        if ($payload['notify']) {
            $this->notifications->notify($this->orders->findById($order->getId()), $affected, $amount);
        }
    }

    private function fetchOrder(int $eventId, int $orderId): OrderDomainObject
    {
        return $this->orders->loadRelation(new Relationship(StripePaymentDomainObject::class, name: 'stripe_payment'))
            ->findFirstWhere(['event_id' => $eventId, 'id' => $orderId]) ?? throw new ResourceNotFoundException;
    }

    private function payload(array $input): array
    {
        $ids = array_map('intval', $input['attendee_ids'] ?? []);
        sort($ids);
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['attendee_ids' => __('Duplicate attendees are not allowed.')]);
        }

        return [
            'refund_type' => $input['refund_type'],
            'ticket_action' => $input['ticket_action'],
            'attendee_ids' => $ids,
            'amount' => isset($input['amount']) ? (string) $input['amount'] : null,
            'notify' => (bool) ($input['notify'] ?? $input['notify_buyer'] ?? true),
            'include_processing_fee' => array_key_exists('include_processing_fee', $input)
                ? (bool) $input['include_processing_fee']
                : null,
            'cancel_order_refund' => (bool) ($input['cancel_order_refund'] ?? false),
            'retry_cancel_request_id' => $input['retry_cancel_request_id'] ?? null,
            'manual_payout' => (bool) ($input['manual_payout'] ?? false),
        ];
    }

    private function affectedAttendees(OrderDomainObject $order, array $payload, bool $requireActive = true): array
    {
        if ($payload['ticket_action'] === 'KEEP_VALID' && $payload['attendee_ids'] === []) {
            return [];
        }

        $attendees = $this->attendees->findWhere(['order_id' => $order->getId(), 'event_id' => $order->getEventId()]);
        $allIds = $attendees->map(fn (AttendeeDomainObject $attendee) => $attendee->getId())->values()->all();
        if ($requireActive && array_diff($payload['attendee_ids'], $allIds) !== []) {
            throw ValidationException::withMessages(['attendee_ids' => __('The selected attendees must belong to this order and have valid tickets.')]);
        }
        if ($payload['ticket_action'] === 'KEEP_VALID') {
            return [];
        }
        $activeIds = $attendees->filter(fn (AttendeeDomainObject $attendee) => $attendee->getStatus() === AttendeeStatus::ACTIVE->name)
            ->map(fn (AttendeeDomainObject $attendee) => $attendee->getId())->values()->all();
        if ($payload['ticket_action'] === 'VOID_ALL') {
            return $activeIds;
        }
        if ($requireActive && array_diff($payload['attendee_ids'], $activeIds) !== []) {
            throw ValidationException::withMessages(['attendee_ids' => __('The selected attendees must belong to this order and have valid tickets.')]);
        }

        return array_values(array_intersect($payload['attendee_ids'], $activeIds));
    }
}

<?php

namespace HiEvents\Services\Application\Handlers\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\ProductDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\ProductPriceDomainObject;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Enterprise\Seating\Services\Domain\SeatedOrderCompletionGuard;
use HiEvents\Events\OrderStatusChangedEvent;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\DTO\TransitionOrderToOfflinePaymentPublicDTO;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryPaymentIntentCancellationService;
use HiEvents\Services\Domain\Order\OccurrenceStatusValidator;
use HiEvents\Services\Domain\Order\OfflinePaymentDeadlineService;
use HiEvents\Services\Domain\Order\OrderPaymentMethodPricingService;
use HiEvents\Services\Domain\Order\PaymentLink\OrderCheckoutAccessService;
use HiEvents\Services\Domain\Order\RefundPolicyAcknowledgementService;
use HiEvents\Services\Domain\Product\ProductQuantityUpdateService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Database\DatabaseManager;

class TransitionOrderToOfflinePaymentHandler
{
    public function __construct(
        private readonly ProductQuantityUpdateService $productQuantityUpdateService,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly DatabaseManager $databaseManager,
        private readonly EventSettingsRepositoryInterface $eventSettingsRepository,
        private readonly OccurrenceStatusValidator $occurrenceStatusValidator,
        private readonly DomainEventDispatcherService $domainEventDispatcherService,
        private readonly OrderCheckoutAccessService $checkoutAccessService,
        private readonly SeatedOrderCompletionGuard $seatedOrderCompletionGuard,
        private readonly TransactionLockService $transactionLockService,
        private readonly FerryCheckoutService $ferryCheckoutService,
        private readonly OfflinePaymentDeadlineService $offlinePaymentDeadlineService,
        private readonly OrderPaymentMethodPricingService $pricingService,
        private readonly FerryPaymentIntentCancellationService $paymentIntentCancellationService,
        private readonly RefundPolicyAcknowledgementService $refundPolicyAcknowledgementService,
    ) {}

    public function handle(TransitionOrderToOfflinePaymentPublicDTO $dto): OrderDomainObject
    {
        return $this->databaseManager->transaction(function () use ($dto) {
            $this->transactionLockService->lockOrder($dto->orderShortId);

            /** @var OrderDomainObjectAbstract $order */
            $order = $this->orderRepository
                ->loadRelation(new Relationship(
                    domainObject: OrderItemDomainObject::class,
                    nested: [
                        new Relationship(ProductDomainObject::class, name: ProductDomainObjectAbstract::SINGULAR_NAME),
                        new Relationship(ProductPriceDomainObject::class, name: ProductPriceDomainObject::SINGULAR_NAME),
                    ],
                ))
                ->findByShortId($dto->orderShortId);

            if ($order === null || ($dto->eventId !== null && $order->getEventId() !== $dto->eventId)) {
                throw new ResourceConflictException(__('Order not found'));
            }

            if (! $this->checkoutAccessService->resolve($order)->canPay()) {
                throw new UnauthorizedException(
                    __('Sorry, we could not verify your session. Please restart your order.')
                );
            }

            $this->ferryCheckoutService->assertCheckoutRequirementsMet($order);

            /** @var EventSettingDomainObject $eventSettings */
            $eventSettings = $this->eventSettingsRepository->findFirstWhere([
                'event_id' => $order->getEventId(),
            ]);

            $this->validateOfflinePayment($order, $eventSettings);
            $this->refundPolicyAcknowledgementService->accept($order, $dto->refundPolicyAcknowledged);

            $this->occurrenceStatusValidator->assertOrderOccurrencesArePurchasable($order);

            $this->seatedOrderCompletionGuard->assertSeatsHeld($order);

            $tierDeadlines = [];
            foreach ($order->getOrderItems() ?? [] as $orderItem) {
                $tierDeadlines[] = $orderItem->getProduct()?->getSaleEndDate();
                $tierDeadlines[] = $orderItem->getProductPrice()?->getSaleEndDate();
            }

            $paymentDueAt = $this->offlinePaymentDeadlineService->calculate(
                createdAt: $order->getCreatedAt(),
                tierDeadlines: $tierDeadlines,
                holdHours: $eventSettings->getOfflinePaymentHoldHours(),
            );
            $this->pricingService->reprice($order, PaymentProviders::OFFLINE);
            $this->paymentIntentCancellationService->cancelForOrder($order->getId());

            $this->updateOrderStatuses($order->getId(), $paymentDueAt->toDateTimeString());

            $this->productQuantityUpdateService->updateQuantitiesFromOrder($order);

            $order = $this->orderRepository
                ->loadRelation(OrderItemDomainObject::class)
                ->findById($order->getId());

            event(new OrderStatusChangedEvent(
                order: $order,
                sendEmails: true,
                createInvoice: $eventSettings->getEnableInvoicing(),
            ));

            $this->domainEventDispatcherService->dispatch(
                new OrderEvent(
                    type: DomainEventType::ORDER_CREATED,
                    orderId: $order->getId(),
                ),
            );

            return $order;
        });
    }

    private function updateOrderStatuses(int $orderId, string $paymentDueAt): void
    {
        $this->orderRepository
            ->updateFromArray($orderId, [
                OrderDomainObjectAbstract::PAYMENT_STATUS => OrderPaymentStatus::AWAITING_OFFLINE_PAYMENT->name,
                OrderDomainObjectAbstract::STATUS => OrderStatus::AWAITING_OFFLINE_PAYMENT->name,
                OrderDomainObjectAbstract::PAYMENT_PROVIDER => PaymentProviders::OFFLINE->value,
                'payment_due_at' => $paymentDueAt,
                'payment_proof_token_created_at' => Carbon::now('UTC')->toDateTimeString(),
            ]);
    }

    /**
     * @throws ResourceConflictException
     */
    public function validateOfflinePayment(
        OrderDomainObject $order,
        EventSettingDomainObject $settings,
    ): void {
        if (! $order->isOrderReserved()) {
            throw new ResourceConflictException(__('Order is not in the correct status to transition to offline payment'));
        }

        if ($order->isReservedOrderExpired()) {
            throw new ResourceConflictException(__('Order reservation has expired'));
        }

        if (collect($settings->getPaymentProviders())->contains(PaymentProviders::OFFLINE->value) === false) {
            throw new UnauthorizedException(__('Offline payments are not enabled for this event'));
        }
    }
}

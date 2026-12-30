<?php

namespace HiEvents\Services\Application\Handlers\Order;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\DomainObjects\StripePaymentDomainObject;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryPaymentIntentCancellationService;
use HiEvents\Services\Domain\Order\OrderPaymentMethodPricingService;
use HiEvents\Services\Domain\Order\PaymentLink\OrderCheckoutAccessService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Database\DatabaseManager;

class SelectOrderPaymentMethodPublicHandler
{
    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly EventSettingsRepositoryInterface $eventSettingsRepository,
        private readonly OrderCheckoutAccessService $checkoutAccessService,
        private readonly OrderPaymentMethodPricingService $pricingService,
        private readonly FerryPaymentIntentCancellationService $paymentIntentCancellationService,
        private readonly FerryCheckoutService $ferryCheckoutService,
        private readonly TransactionLockService $transactionLockService,
        private readonly DatabaseManager $databaseManager,
    ) {}

    public function handle(int $eventId, string $orderShortId, PaymentProviders $paymentProvider): OrderDomainObject
    {
        return $this->databaseManager->transaction(function () use ($eventId, $orderShortId, $paymentProvider) {
            $this->transactionLockService->lockOrder($orderShortId);

            $order = $this->findOrder($eventId, $orderShortId);

            if (! $this->checkoutAccessService->resolve($order)->canPay()) {
                throw new UnauthorizedException(__('Sorry, we could not verify your session. Please restart your order.'));
            }

            if ($order->getStatus() !== OrderStatus::RESERVED->name || $order->isReservedOrderExpired()) {
                throw new ResourceConflictException(__('This order has expired. Please start a new order.'));
            }

            /** @var EventSettingDomainObject|null $settings */
            $settings = $this->eventSettingsRepository->findFirstWhere([
                'event_id' => $eventId,
            ]);

            if (! in_array($paymentProvider->value, $settings?->getPaymentProviders() ?? [], true)) {
                throw new UnauthorizedException(__('This payment method is not enabled for this event.'));
            }

            $this->ferryCheckoutService->assertCheckoutRequirementsMet($order);

            $pricingChanged = $this->pricingService->reprice($order, $paymentProvider);

            if ($paymentProvider === PaymentProviders::OFFLINE || $pricingChanged) {
                $this->paymentIntentCancellationService->cancelForOrder($order->getId());
            }

            return $this->orderRepository
                ->loadRelation(OrderItemDomainObject::class)
                ->findById($order->getId());
        });
    }

    private function findOrder(int $eventId, string $orderShortId): OrderDomainObject
    {
        $order = $this->orderRepository
            ->loadRelation(OrderItemDomainObject::class)
            ->loadRelation(new Relationship(StripePaymentDomainObject::class, name: 'stripe_payment'))
            ->findFirstWhere([
                'event_id' => $eventId,
                'short_id' => $orderShortId,
            ]);

        if ($order === null) {
            throw new ResourceConflictException(__('Order not found'));
        }

        return $order;
    }
}

<?php

namespace Tests\Unit\Services\Application\Handlers\Order;

use HiEvents\DomainObjects\Enums\OrderCheckoutAccess;
use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\SelectOrderPaymentMethodPublicHandler;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryPaymentIntentCancellationService;
use HiEvents\Services\Domain\Order\OrderPaymentMethodPricingService;
use HiEvents\Services\Domain\Order\PaymentLink\OrderCheckoutAccessService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Database\DatabaseManager;
use Mockery;
use Tests\TestCase;

class SelectOrderPaymentMethodPublicHandlerTest extends TestCase
{
    public function test_reprices_both_switch_directions_and_cancels_the_old_intent_under_the_order_lock(): void
    {
        [$handler, $order, $locks, $pricing, $cancellation] = $this->makeHandler();
        $pricing->shouldReceive('reprice')->once()->with($order, PaymentProviders::OFFLINE)
            ->andReturn(true);
        $pricing->shouldReceive('reprice')->once()->with($order, PaymentProviders::STRIPE)
            ->andReturn(true);
        $cancellation->shouldReceive('cancelForOrder')->twice()->with(11);
        $locks->shouldReceive('lockOrder')->twice()->with('ord_test');

        $handler->handle(7, 'ord_test', PaymentProviders::OFFLINE);
        $handler->handle(7, 'ord_test', PaymentProviders::STRIPE);
    }

    public function test_does_not_complete_a_method_switch_when_intent_cancellation_fails(): void
    {
        [$handler, $order, $locks, $pricing, $cancellation] = $this->makeHandler();
        $locks->shouldReceive('lockOrder')->once()->with('ord_test');
        $pricing->shouldReceive('reprice')->once()->with($order, PaymentProviders::OFFLINE)
            ->andReturn(true);
        $cancellation->shouldReceive('cancelForOrder')->once()->with(11)
            ->andThrow(new ResourceConflictException('The payment is still processing.'));

        $this->expectException(ResourceConflictException::class);
        $handler->handle(7, 'ord_test', PaymentProviders::OFFLINE);
    }

    private function makeHandler(): array
    {
        $order = (new OrderDomainObject)
            ->setId(11)
            ->setEventId(7)
            ->setShortId('ord_test')
            ->setStatus(OrderStatus::RESERVED->name)
            ->setReservedUntil(now()->addHour()->toDateTimeString())
            ->setOrderItems(collect());
        $settings = (new EventSettingDomainObject)
            ->setEventId(7)
            ->setPaymentProviders([PaymentProviders::STRIPE->value, PaymentProviders::OFFLINE->value]);

        $orderRepository = Mockery::mock(OrderRepositoryInterface::class);
        $orderRepository->shouldReceive('loadRelation')->andReturnSelf();
        $orderRepository->shouldReceive('findFirstWhere')->andReturn($order);
        $orderRepository->shouldReceive('findById')->andReturn($order);

        $eventSettingsRepository = Mockery::mock(EventSettingsRepositoryInterface::class);
        $eventSettingsRepository->shouldReceive('findFirstWhere')->andReturn($settings);

        $checkoutAccessService = Mockery::mock(OrderCheckoutAccessService::class);
        $checkoutAccessService->shouldReceive('resolve')->andReturn(OrderCheckoutAccess::OWNER);

        $pricingService = Mockery::mock(OrderPaymentMethodPricingService::class);
        $cancellationService = Mockery::mock(FerryPaymentIntentCancellationService::class);
        $ferryCheckoutService = Mockery::mock(FerryCheckoutService::class);
        $ferryCheckoutService->shouldReceive('assertCheckoutRequirementsMet');

        $locks = Mockery::mock(TransactionLockService::class);
        $databaseManager = Mockery::mock(DatabaseManager::class);
        $databaseManager->shouldReceive('transaction')->andReturnUsing(static fn (callable $callback) => $callback());

        return [
            new SelectOrderPaymentMethodPublicHandler(
                $orderRepository,
                $eventSettingsRepository,
                $checkoutAccessService,
                $pricingService,
                $cancellationService,
                $ferryCheckoutService,
                $locks,
                $databaseManager,
            ),
            $order,
            $locks,
            $pricingService,
            $cancellationService,
        ];
    }
}

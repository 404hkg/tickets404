<?php

namespace Tests\Unit\Services\Domain\Order;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\Repository\Interfaces\OrderItemRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderManagementService;
use HiEvents\Services\Domain\Order\OrderPaymentMethodPricingService;
use HiEvents\Services\Domain\Order\OrderPlatformFeePassThroughService;
use HiEvents\Services\Infrastructure\CurrencyConversion\CurrencyConversionClientInterface;
use Illuminate\Config\Repository;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

class OrderPaymentMethodPricingServiceTest extends TestCase
{
    public function test_reprices_scoped_fees_taxes_and_platform_pass_through_from_order_snapshot(): void
    {
        $item = (new OrderItemDomainObject)
            ->setId(8)
            ->setPrice(100)
            ->setQuantity(2)
            ->setTotalBeforeAdditions(200)
            ->setTotalTax(0)
            ->setTotalServiceFee(0)
            ->setTotalGross(200)
            ->setTaxesAndFeesRollup([])
            ->setFeePricingSnapshot([
                'fees' => [
                    [
                        'name' => 'Card fee',
                        'rate' => 5,
                        'type' => 'PERCENTAGE',
                        'payment_method_scope' => 'STRIPE_ONLY',
                    ],
                    [
                        'name' => 'Offline fee',
                        'rate' => 2,
                        'type' => 'FIXED',
                        'payment_method_scope' => 'OFFLINE_ONLY',
                    ],
                ],
                'taxes' => [
                    ['name' => 'Sales tax', 'rate' => 10, 'type' => 'PERCENTAGE'],
                ],
                'platform_fee' => ['fixed_fee' => 1, 'percentage_rate' => 0.1],
            ]);
        $order = (new OrderDomainObject)->setOrderItems(new Collection([$item]));

        $itemRepository = Mockery::mock(OrderItemRepositoryInterface::class);
        $itemRepository
            ->shouldReceive('updateFromArray')
            ->once()
            ->with(8, Mockery::on(static function (array $pricing): bool {
                return $pricing['total_before_additions'] === 200.0
                    && $pricing['total_tax'] === 20.4
                    && $pricing['total_service_fee'] === 31.16
                    && $pricing['total_gross'] === 251.56
                    && $pricing['taxes_and_fees_rollup']['fees'][0]['name'] === 'Offline fee';
            }))
            ->andReturnUsing(static function (int $id, array $pricing) use ($item): OrderItemDomainObject {
                foreach ($pricing as $field => $value) {
                    $setter = 'set'.str_replace(' ', '', ucwords(str_replace('_', ' ', $field)));
                    $item->$setter($value);
                }

                return $item;
            });

        $orderManagementService = Mockery::mock(OrderManagementService::class);
        $orderManagementService
            ->shouldReceive('updateOrderTotals')
            ->once()
            ->with($order, Mockery::type(Collection::class))
            ->andReturn($order);

        $currencyConversionClient = Mockery::mock(CurrencyConversionClientInterface::class);
        $platformFeeService = new OrderPlatformFeePassThroughService(
            new Repository([]),
            $currencyConversionClient,
        );

        $service = new OrderPaymentMethodPricingService(
            $itemRepository,
            $orderManagementService,
            $platformFeeService,
        );

        $result = $service->reprice($order, PaymentProviders::OFFLINE);

        self::assertTrue($result);
        self::assertSame(251.56, $item->getTotalGross());
    }

    public function test_preserves_legacy_order_items_without_a_pricing_snapshot(): void
    {
        $order = (new OrderDomainObject)->setOrderItems(new Collection([
            (new OrderItemDomainObject)
                ->setId(8)
                ->setTotalGross(42.5),
        ]));

        $itemRepository = Mockery::mock(OrderItemRepositoryInterface::class);
        $itemRepository->shouldNotReceive('updateFromArray');

        $orderManagementService = Mockery::mock(OrderManagementService::class);
        $orderManagementService->shouldNotReceive('updateOrderTotals');

        $service = new OrderPaymentMethodPricingService(
            $itemRepository,
            $orderManagementService,
            new OrderPlatformFeePassThroughService(
                new Repository([]),
                Mockery::mock(CurrencyConversionClientInterface::class),
            ),
        );

        $result = $service->reprice($order, PaymentProviders::OFFLINE);

        self::assertFalse($result);
        self::assertSame(42.5, $order->getOrderItems()->first()->getTotalGross());
    }

    public function test_applies_all_and_provider_scoped_fees_when_switching_in_both_directions(): void
    {
        $item = (new OrderItemDomainObject)
            ->setId(8)
            ->setPrice(100)
            ->setQuantity(1)
            ->setTotalBeforeAdditions(100)
            ->setTotalTax(0)
            ->setTotalServiceFee(0)
            ->setTotalGross(100)
            ->setTaxesAndFeesRollup([])
            ->setFeePricingSnapshot([
                'fees' => [
                    ['name' => 'Default fee', 'rate' => 1, 'type' => 'FIXED', 'payment_method_scope' => 'ALL'],
                    ['name' => 'Card fee', 'rate' => 5, 'type' => 'PERCENTAGE', 'payment_method_scope' => 'STRIPE_ONLY'],
                    ['name' => 'Offline fee', 'rate' => 2, 'type' => 'FIXED', 'payment_method_scope' => 'OFFLINE_ONLY'],
                ],
                'taxes' => [
                    ['name' => 'Sales tax', 'rate' => 10, 'type' => 'PERCENTAGE'],
                ],
                'platform_fee' => null,
            ]);
        $order = (new OrderDomainObject)->setOrderItems(new Collection([$item]));

        $itemRepository = Mockery::mock(OrderItemRepositoryInterface::class);
        $itemRepository->shouldReceive('updateFromArray')
            ->once()
            ->with(8, Mockery::on(static fn (array $pricing): bool => $pricing['total_service_fee'] === 3.0
                && $pricing['total_tax'] === 10.3
                && $pricing['total_gross'] === 113.3))
            ->andReturnUsing($this->updateItem($item));
        $itemRepository->shouldReceive('updateFromArray')
            ->once()
            ->with(8, Mockery::on(static fn (array $pricing): bool => $pricing['total_service_fee'] === 6.0
                && $pricing['total_tax'] === 10.6
                && $pricing['total_gross'] === 116.6))
            ->andReturnUsing($this->updateItem($item));

        $orderManagementService = Mockery::mock(OrderManagementService::class);
        $orderManagementService->shouldReceive('updateOrderTotals')->twice()->andReturn($order);

        $service = new OrderPaymentMethodPricingService(
            $itemRepository,
            $orderManagementService,
            new OrderPlatformFeePassThroughService(
                new Repository([]),
                Mockery::mock(CurrencyConversionClientInterface::class),
            ),
        );

        $offlinePricing = $service->reprice($order, PaymentProviders::OFFLINE);
        self::assertTrue($offlinePricing);
        self::assertSame(113.3, $item->getTotalGross());

        $stripePricing = $service->reprice($order, PaymentProviders::STRIPE);
        self::assertTrue($stripePricing);
        self::assertSame(116.6, $item->getTotalGross());
    }

    private function updateItem(OrderItemDomainObject $item): callable
    {
        return static function (int $id, array $pricing) use ($item): OrderItemDomainObject {
            foreach ($pricing as $field => $value) {
                $setter = 'set'.str_replace(' ', '', ucwords(str_replace('_', ' ', $field)));
                $item->$setter($value);
            }

            return $item;
        };
    }
}

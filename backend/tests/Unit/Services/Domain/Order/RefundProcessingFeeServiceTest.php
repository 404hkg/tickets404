<?php

namespace Tests\Unit\Services\Domain\Order;

use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderPaymentPlatformFeeDomainObject;
use HiEvents\Repository\Interfaces\OrderPaymentPlatformFeeRepositoryInterface;
use HiEvents\Services\Domain\Order\RefundProcessingFeeService;
use Mockery;
use Tests\TestCase;

class RefundProcessingFeeServiceTest extends TestCase
{
    public function test_it_prefers_the_stripe_balance_transaction_fee(): void
    {
        $this->assertSame(3.75, $this->feeFor('USD', 'USD', ['total_fee' => 375]));
        $this->assertSame(0.0, $this->feeFor('USD', 'USD', ['total_fee' => 0]));
        $this->assertSame(375.0, $this->feeFor('JPY', 'JPY', ['total_fee' => 375]));
        $this->assertSame(3.125, $this->feeFor('KWD', 'KWD', ['total_fee' => 3125]));
    }

    public function test_it_falls_back_when_the_fee_is_missing_or_in_another_currency(): void
    {
        $this->assertSame(2.5, $this->feeFor('USD', 'EUR', ['total_fee' => 375]));
        $this->assertSame(2.5, $this->feeFor('USD', 'USD', []));
        $this->assertSame(2.5, $this->feeFor('USD', null, null));
    }

    private function feeFor(string $currency, ?string $feeCurrency, ?array $rollup): float
    {
        $order = (new OrderDomainObject)->setId(1)->setCurrency($currency)->setTotalFee(2.5);
        $fee = $feeCurrency === null ? null : (new OrderPaymentPlatformFeeDomainObject)
            ->setCurrency($feeCurrency)
            ->setFeeRollup($rollup);
        $repository = Mockery::mock(OrderPaymentPlatformFeeRepositoryInterface::class);
        $repository->shouldReceive('findFirstWhere')
            ->once()
            ->with(['order_id' => 1, 'payment_platform' => 'STRIPE'])
            ->andReturn($fee);

        return (new RefundProcessingFeeService($repository))->forOrder($order);
    }
}

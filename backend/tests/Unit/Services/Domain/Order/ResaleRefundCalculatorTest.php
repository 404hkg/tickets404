<?php

declare(strict_types=1);

namespace HiEvents\Tests\Unit\Services\Domain\Order;

use HiEvents\Services\Domain\Order\ResaleRefundCalculator;
use PHPUnit\Framework\TestCase;

class ResaleRefundCalculatorTest extends TestCase
{
    public function test_allocates_fee_proportionally_with_deterministic_remainder(): void
    {
        $calculator = new ResaleRefundCalculator;

        $allocations = $calculator->allocateProcessingFee(10, [
            3 => 100,
            1 => 100,
            2 => 100,
        ]);

        self::assertSame([1 => 4, 2 => 3, 3 => 3], $allocations);
    }

    public function test_caps_fee_allocation_at_total_item_gross(): void
    {
        $calculator = new ResaleRefundCalculator;

        self::assertSame(
            [10 => 4, 20 => 6],
            $calculator->allocateProcessingFee(20, [10 => 4, 20 => 6]),
        );
    }

    public function test_uses_only_positive_gross_amounts(): void
    {
        $calculator = new ResaleRefundCalculator;

        self::assertSame(
            [10 => 0, 20 => 5, 30 => 0],
            $calculator->allocateProcessingFee(5, [10 => 0, 20 => 100, 30 => -1]),
        );
    }

    public function test_calculates_refund_with_optional_fee_and_balance_caps(): void
    {
        $calculator = new ResaleRefundCalculator;

        self::assertSame(850, $calculator->calculateRefundAmount(1000, 100, 250, false, 2000));
        self::assertSame(1100, $calculator->calculateRefundAmount(1000, 100, 250, true, 2000));
        self::assertSame(500, $calculator->calculateRefundAmount(1000, 100, 250, true, 500));
        self::assertSame(0, $calculator->calculateRefundAmount(100, 0, 250, false, 1000));
    }
}

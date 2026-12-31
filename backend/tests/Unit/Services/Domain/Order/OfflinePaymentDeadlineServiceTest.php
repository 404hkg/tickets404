<?php

namespace Tests\Unit\Services\Domain\Order;

use HiEvents\Services\Domain\Order\OfflinePaymentDeadlineService;
use PHPUnit\Framework\TestCase;

class OfflinePaymentDeadlineServiceTest extends TestCase
{
    public function test_payment_deadline_is_the_earlier_of_hold_or_tier_deadline(): void
    {
        $service = new OfflinePaymentDeadlineService;

        $this->assertSame(
            '2026-01-01 20:00:00',
            $service->calculate('2026-01-01 12:00:00', ['2026-01-01 20:00:00'])->toDateTimeString(),
        );
        $this->assertSame(
            '2026-01-02 12:00:00',
            $service->calculate('2026-01-01 12:00:00', ['2026-01-03 12:00:00'])->toDateTimeString(),
        );
        $this->assertSame(
            '2026-01-02 12:00:00',
            $service->calculate('2026-01-01 12:00:00')->toDateTimeString(),
        );
    }
}

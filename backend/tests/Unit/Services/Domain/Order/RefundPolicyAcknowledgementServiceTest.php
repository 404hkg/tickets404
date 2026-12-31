<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Domain\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\RefundPolicyAcknowledgementService;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RefundPolicyAcknowledgementServiceTest extends TestCase
{
    #[DataProvider('policyCases')]
    public function test_acknowledgement_is_enforced_and_recorded(
        ?string $policy,
        bool $required,
        bool $accepted,
        bool $reject,
        bool $record,
        ?string $existing = null,
    ): void {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $event = (new EventDomainObject)->setRefundPolicy($policy)->setRequireRefundPolicyAcknowledgement($required);
        $order = (new OrderDomainObject)->setId(3)->setEventId(7)->setRefundPolicyAcknowledgedAt($existing);
        $events = Mockery::mock(EventRepositoryInterface::class);
        $events->shouldReceive('findById')->once()->with(7)->andReturn($event);
        $orders = Mockery::mock(OrderRepositoryInterface::class);
        if ($record) {
            $orders->shouldReceive('updateFromArray')->once()->with(3, [
                'refund_policy_acknowledged_at' => '2026-01-01 12:00:00',
            ]);
        } else {
            $orders->shouldNotReceive('updateFromArray');
        }

        if ($reject) {
            $this->expectException(ValidationException::class);
        }

        (new RefundPolicyAcknowledgementService($events, $orders))->accept($order, $accepted);
        $this->assertFalse($reject);
    }

    public static function policyCases(): array
    {
        return [
            'required missing' => ['Terms', true, false, true, false],
            'required accepted' => ['Terms', true, true, false, true],
            'optional missing' => ['Terms', false, false, false, false],
            'optional accepted' => ['Terms', false, true, false, true],
            'empty required' => ['', true, false, false, false],
            'whitespace required' => [" \n ", true, true, false, false],
            'no policy' => [null, true, true, false, false],
            'preserves timestamp' => ['Terms', true, true, false, false, '2025-01-01 00:00:00'],
        ];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}

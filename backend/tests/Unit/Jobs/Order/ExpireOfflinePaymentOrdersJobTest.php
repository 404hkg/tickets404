<?php

namespace Tests\Unit\Jobs\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Jobs\Order\ExpireOfflinePaymentOrdersJob;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderCancelService;
use HiEvents\Services\Infrastructure\Lock\TransactionLockService;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Mockery as m;
use Tests\TestCase;

class ExpireOfflinePaymentOrdersJobTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cancels_expired_unpaid_order_through_normal_cancellation_flow(): void
    {
        Carbon::setTestNow('2026-01-02 12:00:00 UTC');
        $order = (new OrderDomainObject)
            ->setId(2)
            ->setShortId('order-short')
            ->setStatus(OrderStatus::AWAITING_OFFLINE_PAYMENT->name)
            ->setPaymentDueAt('2026-01-02 11:59:00')
            ->setPaymentProofSubmittedAt(null);

        $orders = m::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('findWhere')->once()->andReturn(new Collection([$order]));
        $orders->shouldReceive('findById')->once()->with(2)->andReturn($order);
        $lock = m::mock(TransactionLockService::class);
        $lock->shouldReceive('lockOrder')->once()->with('order-short');
        $database = m::mock(DatabaseManager::class);
        $database->shouldReceive('transaction')->once()->andReturnUsing(fn (callable $callback) => $callback());
        $cancellation = m::mock(OrderCancelService::class);
        $cancellation->shouldReceive('cancelOrder')->once()->with($order, true, true);

        (new ExpireOfflinePaymentOrdersJob)->handle($orders, $lock, $database, $cancellation);
    }

    public function test_pending_proof_is_not_included_in_expiry_candidates(): void
    {
        $orders = m::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('findWhere')->once()->andReturn(new Collection);
        $cancellation = m::mock(OrderCancelService::class);
        $cancellation->shouldNotReceive('cancelOrder');

        (new ExpireOfflinePaymentOrdersJob)->handle(
            $orders,
            m::mock(TransactionLockService::class),
            m::mock(DatabaseManager::class),
            $cancellation,
        );
    }
}

<?php

namespace Tests\Unit\Services\Application\Handlers\Order;

use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Exceptions\RefundNotPossibleException;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\OrderRefundRequestRepository;
use HiEvents\Services\Application\Handlers\Order\CancelOrderHandler;
use HiEvents\Services\Application\Handlers\Order\DTO\CancelOrderDTO;
use HiEvents\Services\Application\Handlers\Order\GroupRefundOrderHandler;
use HiEvents\Services\Domain\Order\GroupRefundNotificationService;
use HiEvents\Services\Domain\Order\OrderCancelService;
use Illuminate\Database\DatabaseManager;
use Mockery;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class CancelOrderRefundFailureTest extends TestCase
{
    public function test_outer_commit_failure_after_stripe_acceptance_reports_retry_and_logs_refund_id(): void
    {
        $order = Mockery::mock(OrderDomainObject::class);
        $order->shouldReceive('getId')->andReturn(20);
        $order->shouldReceive('isOrderCancelled')->andReturn(false);
        $order->shouldReceive('isRefundable')->andReturn(true);
        $orders = Mockery::mock(OrderRepositoryInterface::class);
        $orders->shouldReceive('findFirstWhere')->twice()->andReturn($order);
        $requests = Mockery::mock(OrderRefundRequestRepository::class);
        $requests->shouldReceive('pending')->andReturnNull();
        $requests->shouldReceive('lockOrder')->andReturn((object) []);
        $requests->shouldReceive('find')->andReturn((object) ['status' => 'PENDING']);
        $group = Mockery::mock(GroupRefundOrderHandler::class);
        $group->shouldReceive('prepare')->once();
        $group->shouldReceive('execute')->once()->andReturnUsing(function ($eventId, $orderId, $input, $accepted) use ($order) {
            $accepted('re_succeeded');

            return $order;
        });
        $cancel = Mockery::mock(OrderCancelService::class);
        $cancel->shouldReceive('cancelOrder')->once()->with($order, false);
        $database = Mockery::mock(DatabaseManager::class);
        $database->shouldReceive('transaction')->once()->andReturnUsing(function ($callback) {
            $callback();
            throw new \RuntimeException('Commit failed');
        });
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('error')->once()->withArgs(
            fn ($message, $context) => $context['order_id'] === 20 && $context['stripe_refund_id'] === 're_succeeded'
                && isset($context['request_id']),
        );
        $handler = new CancelOrderHandler(
            $cancel, $orders, $database, $requests,
            Mockery::mock(AttendeeRepositoryInterface::class), Mockery::mock(GroupRefundNotificationService::class),
            $group, $logger,
        );

        $this->expectException(RefundNotPossibleException::class);
        $this->expectExceptionMessage('Retry with the same request ID');
        $handler->handle(new CancelOrderDTO(eventId: 10, orderId: 20, refund: true, notifyBuyer: true));
    }
}

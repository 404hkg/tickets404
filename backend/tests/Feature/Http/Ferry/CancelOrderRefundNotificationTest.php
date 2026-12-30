<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Services\Application\Handlers\Order\CancelOrderHandler;
use HiEvents\Services\Application\Handlers\Order\DTO\CancelOrderDTO;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsCancellationService;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsRefundService;
use HiEvents\Services\Domain\Order\GroupRefundNotificationService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Values\MoneyValue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class CancelOrderRefundNotificationTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    public function test_offline_cancellation_refund_notifies_after_refund_with_the_original_attendees(): void
    {
        Event::fake();
        $this->app->instance(EventStatisticsCancellationService::class, Mockery::mock(EventStatisticsCancellationService::class)->shouldIgnoreMissing());
        $this->app->instance(EventStatisticsRefundService::class, Mockery::mock(EventStatisticsRefundService::class)->shouldIgnoreMissing());
        $this->app->instance(DomainEventDispatcherService::class, Mockery::mock(DomainEventDispatcherService::class)->shouldIgnoreMissing());

        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $occurrenceId = $this->insertOccurrence();
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, 20, quantitySold: 2);
        $orderId = $this->insertOrder('COMPLETED');
        DB::table('orders')->where('id', $orderId)->update([
            'payment_provider' => 'OFFLINE', 'payment_status' => 'PAYMENT_RECEIVED',
            'total_gross' => '20.00', 'total_refunded' => '0.00',
        ]);
        $this->insertOrderItem($orderId, $productId, $priceId, $occurrenceId, 2);
        $this->insertAttendee($orderId, $productId, $priceId, $occurrenceId);
        $this->insertAttendee($orderId, $productId, $priceId, $occurrenceId);
        $ids = DB::table('attendees')->where('order_id', $orderId)->orderBy('id')->pluck('id')->all();
        $notifications = Mockery::mock(GroupRefundNotificationService::class);
        $notifications->shouldReceive('notify')->once()->withArgs(
            fn (OrderDomainObject $order, array $affected, MoneyValue $amount) => $order->getId() === $orderId
                && $order->getStatus() === 'CANCELLED' && $affected === $ids && $amount->toMinorUnit() === 2000
                && DB::table('order_refunds')->where('order_id', $orderId)->count() === 1,
        );
        $this->app->instance(GroupRefundNotificationService::class, $notifications);

        $order = $this->app->make(CancelOrderHandler::class)->handle(new CancelOrderDTO(
            eventId: $this->eventId, orderId: $orderId, refund: true, notifyBuyer: true,
        ));

        $this->assertSame('CANCELLED', $order->getStatus());
        $this->assertSame('REFUNDED', $order->getRefundStatus());
        $this->assertSame(2, DB::table('attendees')->where('order_id', $orderId)->where('status', 'CANCELLED')->count());
        $this->assertSame(1, DB::table('order_refunds')->where('order_id', $orderId)->count());
    }
}

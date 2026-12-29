<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\Repository\OrderRefundRequestRepository;
use HiEvents\Services\Application\Handlers\Order\GroupRefundOrderHandler;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsCancellationService;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsRefundService;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class GroupRefundTicketValidityTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    public function test_selected_ticket_refund_releases_only_selected_seat_and_ferry_and_replays_safely(): void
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
            'payment_provider' => 'OFFLINE',
            'payment_status' => 'PAYMENT_RECEIVED',
            'total_gross' => '20.00',
            'total_refunded' => '0.00',
        ]);
        $this->insertOrderItem($orderId, $productId, $priceId, $occurrenceId, 2);
        $this->insertAttendee($orderId, $productId, $priceId, $occurrenceId);
        $this->insertAttendee($orderId, $productId, $priceId, $occurrenceId);
        $ids = DB::table('attendees')->where('order_id', $orderId)->orderBy('id')->pluck('id')->all();
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId, 'name' => 'Pier', 'colour' => '#123456', 'symbol' => 'circle',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $sailingId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'direction' => 'OUTBOUND', 'departs_at' => now()->addDay(),
            'departure_pier_id' => $pierId, 'arrival_label' => 'Island', 'capacity' => 20,
            'staff_hold' => 0, 'price' => 0, 'is_hidden' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($ids as $index => $id) {
            DB::table('seat_claims')->insert([
                'event_id' => $this->eventId, 'event_occurrence_id' => $occurrenceId,
                'seat_uid' => 'seat'.$index, 'seat_label' => 'Seat '.$index, 'band_key' => 'main',
                'order_id' => $orderId, 'attendee_id' => $id, 'product_id' => $productId,
                'product_price_id' => $priceId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('attendee_ferry_bookings')->insert([
                'event_id' => $this->eventId, 'order_id' => $orderId, 'attendee_id' => $id,
                'ferry_sailing_id' => $sailingId, 'direction' => 'OUTBOUND', 'price' => 0,
                'status' => 'CONFIRMED', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $waitlist = Mockery::mock(FerryWaitlistService::class);
        $waitlist->shouldReceive('processAvailableSeats')->twice()->with($this->eventId, $sailingId);
        $this->app->instance(FerryWaitlistService::class, $waitlist);

        $input = [
            'request_id' => 'b64ee347-7d36-4cd7-9332-5cc1ae347c46',
            'refund_type' => 'PARTIAL', 'amount' => '10.00',
            'ticket_action' => 'VOID_SELECTED', 'attendee_ids' => [$ids[0]], 'notify_buyer' => false,
        ];
        $handler = $this->app->make(GroupRefundOrderHandler::class);
        $handler->handle($this->eventId, $orderId, $input);
        $handler->handle($this->eventId, $orderId, $input);

        $this->assertSame('CANCELLED', DB::table('attendees')->where('id', $ids[0])->value('status'));
        $this->assertSame('ACTIVE', DB::table('attendees')->where('id', $ids[1])->value('status'));
        $this->assertSame(0, DB::table('seat_claims')->where('attendee_id', $ids[0])->count());
        $this->assertSame(1, DB::table('seat_claims')->where('attendee_id', $ids[1])->count());
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('attendee_id', $ids[0])->value('status'));
        $this->assertSame('CONFIRMED', DB::table('attendee_ferry_bookings')->where('attendee_id', $ids[1])->value('status'));
        $this->assertSame(1, DB::table('order_refunds')->where('order_id', $orderId)->count());
        $this->assertEquals(10, DB::table('orders')->where('id', $orderId)->value('total_refunded'));

        $repository = $this->app->make(OrderRefundRequestRepository::class);
        $repository->releaseFerryBookings($orderId, []);
        DB::beginTransaction();
        $repository->releaseFerryBookings($orderId, [$ids[1]]);
        DB::rollBack();
        $this->assertSame('CONFIRMED', DB::table('attendee_ferry_bookings')->where('attendee_id', $ids[1])->value('status'));
        DB::transaction(fn () => $repository->releaseFerryBookings($orderId, $ids));
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('attendee_id', $ids[1])->value('status'));
    }
}

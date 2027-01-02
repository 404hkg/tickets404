<?php

namespace Tests\Feature\Http\Ferry;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Mail\Ferry\ProvisionalFerrySailingMail;
use HiEvents\Services\Domain\Ferry\FerryService;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryTimezoneTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private const SESSION = 'ferry-timezone-session';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_hong_kong_wall_clock_times_round_trip_to_admin_checkout_tickets_and_emails(): void
    {
        Carbon::setTestNow('2027-01-01 00:00:00');
        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        DB::table('events')->where('id', $this->eventId)->update(['timezone' => 'Asia/Hong_Kong']);
        $occurrenceId = $this->insertOccurrence();
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, null);
        $orderId = $this->insertOrder(OrderStatus::RESERVED->name, now()->addMinutes(15));
        DB::table('orders')->where('id', $orderId)->update(['session_id' => self::SESSION]);
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId, 'name' => 'Pier', 'colour' => '#123456', 'symbol' => 'circle',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $saved = app(FerryService::class)->saveSailing($this->eventId, [
            'direction' => 'OUTBOUND',
            'departs_at' => '2027-02-27T12:45:00+08:00',
            'arrives_at' => null,
            'confirmation_deadline_at' => '2027-02-15T15:59:00Z',
            'confirmation_status' => 'PROVISIONAL',
            'min_passengers' => 2,
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'boat_name' => null,
            'capacity' => 10,
            'staff_hold' => 0,
            'price' => 0,
            'is_hidden' => false,
        ]);

        $this->assertSame('2027-02-27T12:45:00+08:00', $saved['departs_at']);
        $this->assertSame('2027-02-15T23:59:00+08:00', $saved['confirmation_deadline_at']);

        $shortId = DB::table('orders')->where('id', $orderId)->value('short_id');
        $this->getJson("/public/events/{$this->eventId}/order/{$shortId}/checkout-requirements?session_identifier=".self::SESSION)
            ->assertOk()
            ->assertJsonPath('data.sailings.OUTBOUND.0.departs_at', '2027-02-27T12:45:00+08:00')
            ->assertJsonPath('data.sailings.OUTBOUND.0.confirmation_deadline_at', '2027-02-15T23:59:00+08:00');

        $this->insertOrderItem($orderId, $productId, $priceId, $occurrenceId, 1);
        $this->insertAttendee($orderId, $productId, $priceId, $occurrenceId);
        $attendeeId = DB::table('attendees')->where('order_id', $orderId)->value('id');
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId, 'order_id' => $orderId, 'attendee_id' => $attendeeId,
            'direction' => 'OUTBOUND', 'ferry_sailing_id' => $saved['id'], 'price' => 0, 'status' => 'CONFIRMED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ticket = app(FerryTicketDetailsService::class)->forAttendees($this->eventId, [$attendeeId]);
        $this->assertSame('2027-02-27T12:45:00+08:00', $ticket[$attendeeId][0]['departs_at']);

        $email = (new ProvisionalFerrySailingMail(
            event: (new EventDomainObject)->setId($this->eventId)->setTitle('Event')->setTimezone('Asia/Hong_Kong'),
            eventSettings: null,
            type: 'CONFIRMED',
            sailing: DB::table('event_ferry_sailings')->where('id', $saved['id'])->first(),
            updates: [],
            sailingDetails: [
                'direction' => 'OUTBOUND',
                'pier_name' => 'North Pier',
                'departs_at' => $saved['departs_at'],
            ],
        ))->render();
        $this->assertStringContainsString('Departing from North Pier', $email);
        $this->assertStringContainsString('February 27, 2027 at 12:45 PM', $email);
    }
}

<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\Models\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryGuestEditCutoffTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private int $attendeeId;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        DB::table('events')->where('id', $this->eventId)->update(['timezone' => 'Asia/Hong_Kong']);
        DB::table('event_settings')->insert([
            'event_id' => $this->eventId,
            'allow_attendee_self_edit' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $occurrenceId = $this->insertOccurrence(daysAhead: 30);
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, null);
        $orderId = $this->insertOrder('COMPLETED');
        DB::table('orders')->where('id', $orderId)->update(['payment_status' => 'PAYMENT_RECEIVED']);
        $this->insertAttendee($orderId, $productId, $priceId, $occurrenceId);
        $attendee = DB::table('attendees')->where('order_id', $orderId)->first(['id', 'short_id']);
        $this->attendeeId = $attendee->id;
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId, 'name' => 'Central', 'colour' => '#000000', 'symbol' => 'C',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $sailingId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'direction' => 'OUTBOUND', 'departs_at' => '2027-02-27 12:45:00',
            'departure_pier_id' => $pierId, 'capacity' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId, 'attendee_id' => $this->attendeeId, 'order_id' => $orderId,
            'ferry_sailing_id' => $sailingId, 'direction' => 'OUTBOUND', 'price' => 0, 'status' => 'CONFIRMED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderShortId = Order::query()->findOrFail($orderId)->short_id;
        $this->url = "/public/events/{$this->eventId}/order/$orderShortId/attendees/{$attendee->short_id}";
    }

    public function test_guest_details_can_be_edited_before_the_ferry_change_cutoff(): void
    {
        $this->travelTo('2027-02-27 02:44:00');

        $this->patchJson($this->url, ['first_name' => 'Alex', 'last_name' => 'Chan'])->assertOk();

        $this->assertDatabaseHas('attendees', ['id' => $this->attendeeId, 'first_name' => 'Alex', 'last_name' => 'Chan']);
    }

    public function test_guest_details_cannot_be_edited_after_the_ferry_change_cutoff(): void
    {
        $this->travelTo('2027-02-27 02:46:00');

        $this->patchJson($this->url, ['first_name' => 'Alex'])->assertConflict();

        $this->assertDatabaseMissing('attendees', ['id' => $this->attendeeId, 'first_name' => 'Alex']);
    }
}

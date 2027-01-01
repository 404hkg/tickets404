<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\Mail\Ferry\FerrySailingChangedMail;
use HiEvents\Models\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryAssignmentTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private int $eventId;

    private int $pierId;

    private int $orderId;

    private int $early;

    private int $late;

    private int $occurrenceId;

    private string $url;

    private array $attendees = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        DB::table('events')->where('id', $this->eventId)->update(['timezone' => 'UTC']);
        DB::table('event_settings')->updateOrInsert(
            ['event_id' => $this->eventId],
            ['allow_attendee_self_edit' => true, 'created_at' => now(), 'updated_at' => now()],
        );
        $this->occurrenceId = $this->insertOccurrence(daysAhead: 30);
        $this->orderId = $this->insertOrder('COMPLETED');
        DB::table('orders')->where('id', $this->orderId)->update([
            'email' => 'buyer@test.example', 'payment_status' => 'PAYMENT_RECEIVED',
        ]);
        $this->pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId, 'name' => 'Central', 'colour' => '#000000', 'symbol' => 'C',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->early = $this->sailing(48, 1);
        $this->late = $this->sailing(72, 1);
        $productId = $this->insertProduct();
        $this->attendee('first', $productId, $this->early);
        $this->attendee('second', $productId, $this->late);
        $shortId = Order::query()->findOrFail($this->orderId)->short_id;
        $this->url = "/public/events/{$this->eventId}/order/$shortId/ferry-assignments";
    }

    public function test_swaps_held_seats_on_full_sailings(): void
    {
        $this->getJson($this->url)->assertOk()
            ->assertJsonPath('directions.0.direction', 'OUTBOUND')
            ->assertJsonCount(2, 'directions.0.attendees')
            ->assertJsonPath('directions.0.sailings.0.held_seats', 1)
            ->assertJsonPath('directions.0.sailings.0.remaining_seats', 0);

        $this->assign(['first' => $this->late, 'second' => $this->early])->assertOk()
            ->assertJsonPath('directions.0.attendees.0.sailing_id', $this->late);

        $this->assertSailing('first', $this->late);
        $this->assertSailing('second', $this->early);
        Mail::assertQueued(FerrySailingChangedMail::class);
    }

    public function test_moves_outside_held_seats_only_with_vacant_capacity(): void
    {
        $full = $this->sailing(96, 0);
        $vacant = $this->sailing(120, 1);

        $this->assign(['first' => $full])->assertJsonValidationErrorFor('assignments');
        $this->assign(['first' => $this->late])->assertJsonValidationErrorFor('assignments');
        $this->assertSailing('first', $this->early);

        $this->assign(['first' => $vacant])->assertOk();

        $this->assertSailing('first', $vacant);
        $this->assertSailing('second', $this->late);
    }

    public function test_rejects_changes_after_an_affected_sailing_cutoff(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->late)->update(['departs_at' => now()->addHour()]);

        $this->assign(['first' => $this->late, 'second' => $this->early])->assertJsonValidationErrorFor('assignments');

        $this->assertSailing('first', $this->early);
        $this->assertSailing('second', $this->late);
    }

    public function test_excludes_add_ons_and_requires_two_guests(): void
    {
        $addOnId = $this->insertProduct();
        DB::table('products')->where('id', $addOnId)->update(['is_addon_only' => true]);
        $this->attendee('fuel', $addOnId, $this->late);

        $this->getJson($this->url)->assertJsonCount(2, 'directions.0.attendees');
        $this->assign(['fuel' => $this->early])->assertNotFound();

        DB::table('attendees')->where('id', $this->attendees['second']->id)->update(['status' => 'CANCELLED']);
        $this->getJson($this->url)->assertOk()->assertJsonPath('directions', []);
    }

    public function test_rejects_unpaid_orders_and_disabled_self_service(): void
    {
        DB::table('orders')->where('id', $this->orderId)->update(['payment_status' => 'AWAITING_OFFLINE_PAYMENT']);
        $this->assign(['first' => $this->late])->assertNotFound();

        DB::table('orders')->where('id', $this->orderId)->update(['payment_status' => 'PAYMENT_RECEIVED']);
        DB::table('event_settings')->where('event_id', $this->eventId)->update(['allow_attendee_self_edit' => false]);
        $this->assign(['first' => $this->late])->assertForbidden();
        $this->assertSailing('first', $this->early);
    }

    private function assign(array $sailingsByName): TestResponse
    {
        $assignments = [];
        foreach ($sailingsByName as $name => $sailingId) {
            $assignments[] = ['attendee_short_id' => $this->attendees[$name]->short_id, 'sailing_id' => $sailingId];
        }

        return $this->putJson($this->url, ['assignments' => $assignments]);
    }

    private function assertSailing(string $name, int $sailingId): void
    {
        $this->assertSame([$sailingId], DB::table('attendee_ferry_bookings')
            ->where('attendee_id', $this->attendees[$name]->id)
            ->where('status', 'RESERVED')
            ->pluck('ferry_sailing_id')->map(fn ($id) => (int) $id)->all());
    }

    private function attendee(string $name, int $productId, int $sailingId): void
    {
        $this->insertAttendee($this->orderId, $productId, $this->insertPrice($productId, null), $this->occurrenceId);
        $this->attendees[$name] = DB::table('attendees')->where('order_id', $this->orderId)
            ->orderByDesc('id')->first(['id', 'short_id']);
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId, 'attendee_id' => $this->attendees[$name]->id, 'order_id' => $this->orderId,
            'ferry_sailing_id' => $sailingId, 'direction' => 'OUTBOUND', 'price' => 0, 'status' => 'RESERVED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sailing(int $hoursAhead, int $capacity): int
    {
        return DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'departure_pier_id' => $this->pierId, 'direction' => 'OUTBOUND',
            'departs_at' => now()->addHours($hoursAhead), 'arrival_label' => 'Lamma', 'capacity' => $capacity,
            'confirmation_status' => 'CONFIRMED', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

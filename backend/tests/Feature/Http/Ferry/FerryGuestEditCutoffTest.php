<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\Mail\Ferry\FerryGuestDetailsReminderMail;
use HiEvents\Models\Order;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Ferry\FerryGuestReminderService;
use HiEvents\Services\Domain\Order\OrderOwnerAccessTokenService;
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

    private int $orderId;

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
        $this->orderId = $this->insertOrder('COMPLETED');
        DB::table('orders')->where('id', $this->orderId)->update([
            'payment_status' => 'PAYMENT_RECEIVED',
            'email' => 'buyer@example.test',
        ]);
        $this->insertAttendee($this->orderId, $productId, $priceId, $occurrenceId);
        $this->insertAttendee($this->orderId, $productId, $priceId, $occurrenceId);
        DB::table('attendees')->where('order_id', $this->orderId)->update(['email' => 'buyer@example.test']);
        $attendees = DB::table('attendees')->where('order_id', $this->orderId)->orderBy('id')->get(['id', 'short_id']);
        $attendee = $attendees->last();
        $this->attendeeId = $attendee->id;
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId, 'name' => 'Central', 'colour' => '#000000', 'symbol' => 'C',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $sailingId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'direction' => 'OUTBOUND', 'departs_at' => '2027-02-27 12:45:00',
            'departure_pier_id' => $pierId, 'capacity' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($attendees as $guest) {
            DB::table('attendee_ferry_bookings')->insert([
                'event_id' => $this->eventId, 'attendee_id' => $guest->id, 'order_id' => $this->orderId,
                'ferry_sailing_id' => $sailingId, 'direction' => 'OUTBOUND', 'price' => 0, 'status' => 'CONFIRMED',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $orderShortId = Order::query()->findOrFail($this->orderId)->short_id;
        $this->url = "/public/events/{$this->eventId}/order/$orderShortId/attendees/{$attendee->short_id}";
    }

    public function test_guest_details_can_be_edited_before_the_ferry_change_cutoff(): void
    {
        $this->travelTo('2027-02-27 02:44:00');

        $this->patchJson($this->ownerUrl(), ['first_name' => 'Alex', 'last_name' => 'Chan'])->assertOk();

        $this->assertDatabaseHas('attendees', ['id' => $this->attendeeId, 'first_name' => 'Alex', 'last_name' => 'Chan']);
    }

    public function test_guest_details_cannot_be_edited_after_the_ferry_change_cutoff(): void
    {
        $this->travelTo('2027-02-27 02:46:00');

        $this->patchJson($this->ownerUrl(), ['first_name' => 'Alex'])->assertConflict();

        $this->assertDatabaseMissing('attendees', ['id' => $this->attendeeId, 'first_name' => 'Alex']);
    }

    public function test_buyer_is_reminded_once_to_add_missing_guest_emails(): void
    {
        $this->travelTo('2027-02-26 00:00:00');

        app(FerryGuestReminderService::class)->sendDueReminders();
        app(FerryGuestReminderService::class)->sendDueReminders();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(FerryGuestDetailsReminderMail::class, fn ($mail) => $mail->hasTo('buyer@example.test'));
        $this->assertStringContainsString('/summary', (new FerryGuestDetailsReminderMail(
            app(EventRepositoryInterface::class)->findById($this->eventId),
            'https://example.test/summary',
        ))->render());
    }

    public function test_buyer_is_reminded_when_guests_still_have_placeholder_names(): void
    {
        DB::table('attendees')->where('id', $this->attendeeId)->update(['first_name' => 'Ferry', 'last_name' => 'Buyer – Guest 2']);
        $this->travelTo('2027-02-26 00:00:00');

        app(FerryGuestReminderService::class)->sendDueReminders();

        Mail::assertQueued(FerryGuestDetailsReminderMail::class, fn ($mail) => $mail->hasTo('buyer@example.test'));
    }

    public function test_buyer_is_reminded_before_a_long_change_cutoff_closes(): void
    {
        DB::table('event_ferry_sailings')->where('event_id', $this->eventId)->update(['change_cutoff_hours' => 72]);
        $this->travelTo('2027-02-23 12:00:00');

        app(FerryGuestReminderService::class)->sendDueReminders();

        Mail::assertQueuedCount(1);
    }

    public function test_buyer_is_not_reminded_too_early_or_when_guest_emails_are_complete(): void
    {
        $this->travelTo('2027-02-24 00:00:00');
        app(FerryGuestReminderService::class)->sendDueReminders();

        $this->travelTo('2027-02-26 00:00:00');
        DB::table('attendees')->where('id', $this->attendeeId)->update(['email' => 'guest@example.test']);
        app(FerryGuestReminderService::class)->sendDueReminders();

        Mail::assertNothingQueued();
        $this->assertNull(DB::table('orders')->where('id', $this->orderId)->value('ferry_guest_reminder_sent_at'));
    }

    private function ownerUrl(): string
    {
        return $this->url.'?owner_access_token='.app(OrderOwnerAccessTokenService::class)->tokenFor(
            app(OrderRepositoryInterface::class)->findById($this->orderId),
        );
    }
}

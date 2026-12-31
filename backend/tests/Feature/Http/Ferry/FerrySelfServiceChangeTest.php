<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\Mail\Ferry\FerrySailingChangedMail;
use HiEvents\Models\Order;
use HiEvents\Services\Domain\Ferry\FerrySailingChangeNotificationService;
use HiEvents\Services\Domain\Ferry\FerryWaitlistService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerrySelfServiceChangeTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private int $eventId;

    private int $pierId;

    private int $orderId;

    private int $source;

    private int $target;

    private string $url;

    private array $attendees = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        DB::table('events')->where('id', $this->eventId)->update(['timezone' => 'UTC']);
        $occurrenceId = $this->insertOccurrence(daysAhead: 30);
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, null);
        $this->orderId = $this->insertOrder('COMPLETED');
        DB::table('orders')->where('id', $this->orderId)->update([
            'email' => 'buyer@test.example',
            'payment_status' => 'PAYMENT_RECEIVED',
        ]);
        $this->pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId, 'name' => 'Central', 'colour' => '#000000', 'symbol' => 'C',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->source = $this->sailing(48);
        $this->target = $this->sailing(72);
        foreach (['first', 'second'] as $name) {
            $this->insertAttendee($this->orderId, $productId, $priceId, $occurrenceId);
            $this->attendees[$name] = DB::table('attendees')->where('order_id', $this->orderId)
                ->orderByDesc('id')->first(['id', 'short_id']);
            $id = $this->attendees[$name]->id;
            DB::table('attendee_ferry_bookings')->insert([
                'event_id' => $this->eventId, 'attendee_id' => $id, 'order_id' => $this->orderId, 'ferry_sailing_id' => $this->source,
                'direction' => 'OUTBOUND', 'backup_sailing_id' => $this->source, 'price_fixed' => true,
                'price' => 0, 'status' => 'RESERVED', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('ticket_lookup_tokens')->insert([
            'token' => 'ferry-self-token', 'email' => 'buyer@test.example',
            'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shortId = Order::query()->findOrFail($this->orderId)->short_id;
        $this->url = "/public/ticket-lookup/ferry-self-token/orders/$shortId/ferry-changes";
    }

    public function test_moves_selected_attendee_updates_backup_and_queues_email(): void
    {
        $notifications = Mockery::spy(FerrySailingChangeNotificationService::class);
        $this->app->instance(FerrySailingChangeNotificationService::class, $notifications);
        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('sailings.OUTBOUND.1.online_status', 'AVAILABLE')
            ->assertJsonPath('attendees.OUTBOUND.0.eligible_sailing_ids', [$this->target]);

        $this->move($this->target, ['first'])->assertOk();

        $this->assertBooking('first', $this->target);
        $this->assertBooking('second', $this->source);
        $notifications->shouldHaveReceived('queueMovedGuestAfterCommit')->once();
    }

    public function test_move_queues_sailing_change_email(): void
    {
        $this->move($this->target, ['first'])->assertOk();

        Mail::assertQueued(FerrySailingChangedMail::class);
    }

    public function test_rejects_foreign_tokens_orders_and_attendees(): void
    {
        $this->postJson($this->url, ['target_sailing_id' => $this->target, 'attendee_short_ids' => ['a_unknown']])
            ->assertNotFound();
        $this->getJson(str_replace('ferry-self-token', 'missing', $this->url))->assertBadRequest();
        DB::table('ticket_lookup_tokens')->where('token', 'ferry-self-token')->update(['email' => 'other@test.example']);
        $this->move($this->target, ['first'])->assertNotFound();
        $this->assertBooking('first', $this->source);
    }

    public function test_rejects_unpaid_order(): void
    {
        DB::table('orders')->where('id', $this->orderId)->update(['payment_status' => 'AWAITING_OFFLINE_PAYMENT']);

        $this->move($this->target, ['first'])->assertNotFound();
    }

    public function test_rejects_locked_cutoff_full_and_unconfirmed_targets_atomically(): void
    {
        foreach ([
            ['manifest_locked' => true],
            ['change_cutoff_hours' => 96],
            ['capacity' => 1],
            ['confirmation_status' => 'PROVISIONAL'],
        ] as $state) {
            $target = $this->sailing(72, $state);
            $this->move($target, ['first', 'second'])->assertJsonValidationErrorFor('target_sailing_id');
        }
        $this->assertBooking('first', $this->source);
    }

    public function test_locked_source_cannot_be_left(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->source)->update(['manifest_locked' => true]);

        $this->getJson($this->url)->assertJsonPath('attendees.OUTBOUND.0.unavailable_reason', 'MANIFEST_LOCKED');
        $this->move($this->target, ['first'])->assertJsonValidationErrorFor('target_sailing_id');
    }

    public function test_missed_sailing_only_moves_forward_and_offers_no_freed_seat(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->source)
            ->update(['departs_at' => now()->subHour(), 'manifest_locked' => true]);
        $earlier = $this->sailing(-2);
        $this->waitlistEntry($this->source, ['second'], 'ANY_SINGLE_SEAT');

        $this->move($earlier, ['first'])->assertJsonValidationErrorFor('target_sailing_id');
        $this->move($this->target, ['first'])->assertOk();

        $this->assertBooking('first', $this->target);
        $this->assertSame(0, DB::table('ferry_waitlist_offers')->count());
    }

    public function test_locked_source_inside_cutoff_only_allows_later_departure(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->source)
            ->update(['departs_at' => now()->addHour(), 'manifest_locked' => true]);
        $earlier = $this->sailing(0);
        $this->waitlistEntry($this->source, ['second'], 'ANY_SINGLE_SEAT');

        $this->move($earlier, ['first'])->assertJsonValidationErrorFor('target_sailing_id');
        $this->move($this->target, ['first'])->assertOk();

        $this->assertBooking('first', $this->target);
        $this->assertSame(0, DB::table('ferry_waitlist_offers')->count());
    }

    public function test_moving_provisional_backup_updates_the_backup_sailing(): void
    {
        $provisional = $this->sailing(96, ['confirmation_status' => 'PROVISIONAL']);
        DB::table('attendee_ferry_bookings')->whereIn('attendee_id', [$this->attendees['first']->id, $this->attendees['second']->id])
            ->update(['provisional_sailing_id' => $provisional]);

        $this->move($this->target, ['first'])->assertOk();

        $this->assertDatabaseHas('attendee_ferry_bookings', [
            'attendee_id' => $this->attendees['first']->id,
            'ferry_sailing_id' => $this->target,
            'backup_sailing_id' => $this->target,
            'provisional_sailing_id' => $provisional,
        ]);
        $this->assertDatabaseHas('attendee_ferry_bookings', [
            'attendee_id' => $this->attendees['second']->id,
            'ferry_sailing_id' => $this->source,
            'backup_sailing_id' => $this->source,
            'provisional_sailing_id' => $provisional,
        ]);
    }

    public function test_no_new_waitlist_offer_within_twelve_hours(): void
    {
        $soon = $this->sailing(11);
        $later = $this->sailing(13);
        $soonEntry = $this->waitlistEntry($soon, ['first'], 'ANY_SINGLE_SEAT');
        $laterEntry = $this->waitlistEntry($later, ['second'], 'ANY_SINGLE_SEAT');

        app(FerryWaitlistService::class)->processAvailableSeats($this->eventId, $soon);
        app(FerryWaitlistService::class)->processAvailableSeats($this->eventId, $later);

        $this->assertDatabaseMissing('ferry_waitlist_offers', ['ferry_waitlist_entry_id' => $soonEntry]);
        $this->assertDatabaseHas('ferry_waitlist_offers', ['ferry_waitlist_entry_id' => $laterEntry]);
    }

    public function test_swap_inside_twelve_hours_and_offers_the_freed_later_sailing(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->source)->update([
            'departs_at' => now()->addHours(13), 'capacity' => 1,
        ]);
        DB::table('event_ferry_sailings')->where('id', $this->target)->update(['departs_at' => now()->addHours(11)]);
        DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendees['second']->id)
            ->update(['ferry_sailing_id' => $this->target]);
        $entry = $this->waitlistEntry($this->source, ['second'], 'ANY_SINGLE_SEAT');

        $this->move($this->target, ['first'])->assertOk();

        $this->assertBooking('first', $this->target);
        $this->assertDatabaseHas('ferry_waitlist_offers', [
            'ferry_waitlist_entry_id' => $entry, 'status' => 'OFFERED',
        ]);
    }

    public function test_offer_claim_updates_backup_and_preserves_other_memberships(): void
    {
        $this->assertClaimUpdatesOtherMemberships(false);
    }

    public function test_late_offer_claim_updates_backup_and_preserves_other_memberships(): void
    {
        $this->assertClaimUpdatesOtherMemberships(true);
    }

    public function test_partial_offer_claim_keeps_other_attendees_on_that_waitlist(): void
    {
        $entry = $this->waitlistEntry($this->target, ['first', 'second'], 'ANY_SINGLE_SEAT', heldSeats: 1);
        DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entry)
            ->update(['token_hash' => hash('sha256', 'partial-claim-token')]);
        DB::table('ferry_waitlist_offers')->insert([
            'ferry_waitlist_entry_id' => $entry, 'token_hash' => hash('sha256', 'old-offer'),
            'token_encrypted' => 'unused', 'attendee_ids' => json_encode([$this->attendees['first']->id]),
            'held_seats' => 1, 'status' => 'EXPIRED', 'expires_at' => now()->subHour(),
            'created_at' => now()->subHours(13), 'updated_at' => now(),
        ]);

        $result = app(FerryWaitlistService::class)->processOfferAction(
            'partial-claim-token', $this->eventId, 'claim', [$this->attendees['first']->short_id]
        );

        $this->assertSame('CLAIMED', $result['status']);
        $this->assertSame([$this->attendees['second']->id], json_decode(
            DB::table('ferry_waitlist_entries')->where('id', $entry)->value('attendee_ids'), true
        ));
        $this->assertDatabaseHas('ferry_waitlist_offers', [
            'ferry_waitlist_entry_id' => $entry, 'held_seats' => 1, 'status' => 'OFFERED',
        ]);
        $this->assertSame(
            'UNAVAILABLE',
            app(FerryWaitlistService::class)->processOfferAction('old-offer', $this->eventId, 'claim')['status']
        );
    }

    private function assertClaimUpdatesOtherMemberships(bool $late): void
    {
        $provisional = $this->sailing(100, ['confirmation_status' => 'PROVISIONAL']);
        DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendees['first']->id)
            ->update(['provisional_sailing_id' => $provisional]);
        $entry = $this->waitlistEntry($this->target, ['first'], 'ANY_SINGLE_SEAT', heldSeats: 1);
        DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entry)
            ->update(['token_hash' => hash('sha256', 'claim-token'), 'expires_at' => $late ? now()->subMinute() : now()->addHour()]);
        $otherSailing = $this->sailing(96);
        $otherEntry = $this->waitlistEntry($otherSailing, ['first', 'second'], 'WHOLE_GROUP', heldSeats: 2);
        $oldOffer = DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $otherEntry)->value('id');

        $result = app(FerryWaitlistService::class)->processOfferAction('claim-token', $this->eventId, 'claim');

        $this->assertSame('CLAIMED', $result['status']);
        $this->assertDatabaseHas('attendee_ferry_bookings', [
            'attendee_id' => $this->attendees['first']->id,
            'ferry_sailing_id' => $this->target,
            'backup_sailing_id' => $this->target,
            'provisional_sailing_id' => $provisional,
        ]);
        $this->assertDatabaseHas('ferry_waitlist_offers', ['id' => $oldOffer, 'status' => 'RELEASED']);
        $this->assertDatabaseHas('ferry_waitlist_entries', ['id' => $otherEntry, 'status' => 'LEFT']);
        $this->assertDatabaseMissing('ferry_waitlist_offers', [
            'ferry_waitlist_entry_id' => $otherEntry, 'status' => 'OFFERED',
        ]);
    }

    public function test_moving_one_attendee_releases_shared_offer_and_reoffers_for_remaining_attendee(): void
    {
        $entry = $this->waitlistEntry($this->target, ['first', 'second'], 'ANY_SINGLE_SEAT', heldSeats: 2);
        $offer = DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entry)->value('id');

        $this->move($this->target, ['first'])->assertOk();

        $this->assertDatabaseHas('ferry_waitlist_entries', ['id' => $entry, 'status' => 'OFFERED']);
        $this->assertSame([$this->attendees['second']->id], json_decode(
            DB::table('ferry_waitlist_entries')->where('id', $entry)->value('attendee_ids'), true
        ));
        $this->assertDatabaseHas('ferry_waitlist_offers', ['id' => $offer, 'status' => 'RELEASED']);
        $this->assertDatabaseHas('ferry_waitlist_offers', [
            'ferry_waitlist_entry_id' => $entry, 'held_seats' => 1, 'status' => 'OFFERED',
        ]);
    }

    public function test_self_service_cannot_consume_held_seats(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->target)->update(['capacity' => 2]);
        $entry = $this->waitlistEntry($this->target, ['first', 'second'], 'WHOLE_GROUP', heldSeats: 2);

        $this->move($this->target, ['first'])->assertJsonValidationErrorFor('target_sailing_id');

        $this->assertBooking('first', $this->source);
        $this->assertDatabaseHas('ferry_waitlist_entries', ['id' => $entry, 'status' => 'OFFERED']);
        $this->assertDatabaseHas('ferry_waitlist_offers', [
            'ferry_waitlist_entry_id' => $entry, 'held_seats' => 2, 'status' => 'OFFERED',
        ]);
    }

    public function test_moving_part_of_a_whole_group_releases_its_offer(): void
    {
        $wanted = $this->sailing(96);
        $entry = $this->waitlistEntry($wanted, ['first', 'second'], 'WHOLE_GROUP', heldSeats: 2);
        $offer = DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $entry)->value('id');
        $this->getJson($this->url)->assertJsonCount(2, 'whole_group_waitlist_attendee_ids.OUTBOUND');

        $this->move($this->target, ['first'])->assertOk();

        $this->assertDatabaseHas('ferry_waitlist_entries', ['id' => $entry, 'status' => 'LEFT']);
        $this->assertDatabaseHas('ferry_waitlist_offers', ['id' => $offer, 'status' => 'RELEASED']);
        $this->assertDatabaseMissing('ferry_waitlist_offers', [
            'ferry_waitlist_entry_id' => $entry, 'status' => 'OFFERED',
        ]);
    }

    public function test_moving_part_of_a_waiting_whole_group_closes_the_entry(): void
    {
        $wanted = $this->sailing(96);
        $entry = $this->waitlistEntry($wanted, ['first', 'second'], 'WHOLE_GROUP');

        $this->move($this->target, ['first'])->assertOk();

        $this->assertDatabaseHas('ferry_waitlist_entries', ['id' => $entry, 'status' => 'LEFT']);
        $this->assertDatabaseMissing('ferry_waitlist_offers', ['ferry_waitlist_entry_id' => $entry, 'status' => 'OFFERED']);
    }

    public function test_moving_one_attendee_leaves_other_individual_waitlist_entries_untouched(): void
    {
        $wanted = $this->sailing(96);
        $movedEntry = $this->waitlistEntry($wanted, ['first'], 'ANY_SINGLE_SEAT', heldSeats: 1);
        $otherEntry = $this->waitlistEntry($wanted, ['second'], 'ANY_SINGLE_SEAT', heldSeats: 1);
        $otherOffer = DB::table('ferry_waitlist_offers')->where('ferry_waitlist_entry_id', $otherEntry)->value('id');

        $this->move($this->target, ['first'])->assertOk();

        $this->assertDatabaseHas('ferry_waitlist_entries', ['id' => $movedEntry, 'status' => 'LEFT']);
        $this->assertDatabaseHas('ferry_waitlist_offers', ['ferry_waitlist_entry_id' => $movedEntry, 'status' => 'RELEASED']);
        $this->assertDatabaseHas('ferry_waitlist_entries', ['id' => $otherEntry, 'status' => 'OFFERED']);
        $this->assertDatabaseHas('ferry_waitlist_offers', ['id' => $otherOffer, 'status' => 'OFFERED', 'held_seats' => 1]);
    }

    private function move(int $target, array $names): TestResponse
    {
        return $this->postJson($this->url, [
            'target_sailing_id' => $target,
            'attendee_short_ids' => array_map(fn (string $name) => $this->attendees[$name]->short_id, $names),
        ]);
    }

    private function assertBooking(string $name, int $sailingId): void
    {
        $this->assertDatabaseHas('attendee_ferry_bookings', [
            'attendee_id' => $this->attendees[$name]->id,
            'ferry_sailing_id' => $sailingId,
        ]);
        if ($sailingId === $this->target) {
            $this->assertDatabaseHas('attendee_ferry_bookings', [
                'attendee_id' => $this->attendees[$name]->id,
                'backup_sailing_id' => null,
            ]);
        }
    }

    private function sailing(int $hoursAhead, array $state = []): int
    {
        return DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'departure_pier_id' => $this->pierId, 'direction' => 'OUTBOUND',
            'departs_at' => now()->addHours($hoursAhead), 'arrival_label' => 'Lamma', 'capacity' => 10,
            'confirmation_status' => 'CONFIRMED', 'created_at' => now(), 'updated_at' => now(), ...$state,
        ]);
    }

    private function waitlistEntry(int $sailingId, array $names, string $preference, ?int $heldSeats = null): int
    {
        $ids = json_encode(array_map(fn (string $name) => $this->attendees[$name]->id, $names));
        $entry = DB::table('ferry_waitlist_entries')->insertGetId([
            'token_hash' => hash('sha256', uniqid('', true)), 'manage_token_encrypted' => 'unused',
            'position' => 1, 'event_id' => $this->eventId, 'ferry_sailing_id' => $sailingId,
            'order_id' => $this->orderId, 'attendee_ids' => $ids, 'preference' => $preference,
            'status' => $heldSeats === null ? 'WAITING' : 'OFFERED', 'email' => 'buyer@test.example',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($heldSeats !== null) {
            DB::table('ferry_waitlist_offers')->insert([
                'ferry_waitlist_entry_id' => $entry, 'token_hash' => hash('sha256', uniqid('', true)),
                'token_encrypted' => 'unused', 'attendee_ids' => $ids,
                'held_seats' => $heldSeats, 'status' => 'OFFERED', 'expires_at' => now()->addHour(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $entry;
    }
}

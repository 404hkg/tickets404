<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\DomainObjects\Enums\Role;
use HiEvents\Mail\Ferry\FerrySailingChangedMail;
use HiEvents\Models\User;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Services\Application\Handlers\Ferry\FerryHandler;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Concerns\ActsAsAccountUsers;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryBookingTest extends TestCase
{
    use ActsAsAccountUsers;
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private string $token;

    private int $pierId;

    private int $sailingId;

    private int $productId;

    private int $priceId;

    private int $occurrenceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $this->occurrenceId = $this->insertOccurrence();
        $this->productId = $this->insertProduct();
        $this->priceId = $this->insertPrice($this->productId, null);
        $this->pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId, 'name' => 'Pier', 'colour' => '#123456', 'symbol' => 'circle',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->sailingId = $this->sailing();
        $this->token = JWTAuth::claims(['account_id' => $this->accountId])->fromUser(User::find($this->userId));
    }

    public function test_counts_match_checkout_and_only_active_bookings_are_listed(): void
    {
        $this->booking('RESERVED', now()->addHour(), 'Alice');
        $cancelledAttendee = $this->booking('COMPLETED', null, 'Partial', 'PAYMENT_RECEIVED');
        DB::table('attendees')->where('order_id', $cancelledAttendee['order'])->update(['status' => 'CANCELLED']);
        $expired = $this->booking('RESERVED', now()->subMinute(), 'Expired');
        $this->booking('AWAITING_OFFLINE_PAYMENT', null, 'Offline');
        $this->booking('COMPLETED', null, 'Paid', 'PAYMENT_RECEIVED');
        $this->booking('COMPLETED', null, 'Unpaid', 'AWAITING_PAYMENT');
        $this->booking('CANCELLED', null, 'Cancelled');
        $refunded = $this->booking('COMPLETED', null, 'Refunded', 'PAYMENT_RECEIVED');
        DB::table('orders')->where('id', $refunded['order'])->update(['refund_status' => 'REFUNDED']);

        $this->getJson($this->base().'/sailings', $this->headers())->assertOk()
            ->assertJsonPath('data.0.booked_count', 3)
            ->assertJsonPath('data.0.bookable_capacity', 4)
            ->assertJsonPath('data.0.remaining_seats', 1);
        $this->getJson($this->base()."/sailings/{$this->sailingId}/bookings", $this->headers())
            ->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonMissing(['attendee_name' => 'Cancelled Example'])
            ->assertJsonMissing(['attendee_name' => 'Partial Example']);
        $this->getJson($this->base()."/sailings/{$this->sailingId}/bookings?search=alice", $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.attendee_name', 'Alice Example')
            ->assertJsonMissingPath('data.0.price');
        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);
        $this->assertSame(1, $requirements['sailings']['OUTBOUND'][0]['remaining_seats']);
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('id', $expired['booking'])->value('status'));
    }

    public function test_export_search_and_formula_escaping(): void
    {
        $this->booking('RESERVED', now()->addHour(), 'Alice');
        $this->booking('RESERVED', now()->addHour(), 'Bob');
        DB::table('products')->where('id', $this->productId)->update(['title' => " \t=HYPERLINK(1)"]);

        $response = $this->get($this->base()."/sailings/{$this->sailingId}/bookings/export?search=Alice", $this->headers());
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('"Attendee Name",Email,"Order Short ID","Order Status","Booking Status","Ticket Name",Direction,Pier,"Departure Time","Boat Name","Booked At"', $csv);
        $this->assertStringContainsString('ferry-outbound-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString("' \t=HYPERLINK(1)", $csv);
        $this->assertStringContainsString('Alice', $csv);
        $this->assertStringNotContainsString('Bob', $csv);
    }

    public function test_paid_provisional_opt_ins_are_listed_with_their_fallback(): void
    {
        $backupId = $this->sailing();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 6, 'confirmation_status' => 'PROVISIONAL', 'confirmation_deadline_at' => now()->addHours(2),
        ]);
        $paid = $this->booking('COMPLETED', null, 'Backup', 'PAYMENT_RECEIVED', $backupId);
        DB::table('attendee_ferry_bookings')->where('id', $paid['booking'])->update([
            'provisional_sailing_id' => $this->sailingId, 'backup_sailing_id' => $backupId, 'provisional_paid_at' => now(),
        ]);

        $this->getJson($this->base().'/sailings', $this->headers())->assertOk()
            ->assertJsonPath('data.0.paid_opt_in_count', 1)
            ->assertJsonPath('data.0.booked_count', 0);
        $this->getJson($this->base()."/sailings/{$this->sailingId}/bookings", $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attendee_name', 'Backup Example')
            ->assertJsonPath('data.0.provisional_status', 'OPTED_IN')
            ->assertJsonPath('data.0.backup_sailing_id', $backupId);
        $csv = $this->get($this->base()."/sailings/{$this->sailingId}/bookings/export", $this->headers())
            ->assertOk()->streamedContent();
        $rows = array_map(fn (string $row) => str_getcsv($row, ',', '"', '\\'), explode("\n", trim($csv)));
        $row = array_combine($rows[0], $rows[1]);
        $this->assertSame('Opted in (provisional)', $row['Provisional Status']);
        $this->assertStringStartsWith('Pending sailing: Pier · ', $row['Pending Sailing']);
        $this->assertStringStartsWith('Backup sailing: ', $row['Fallback']);
        $this->getJson($this->base()."/sailings/{$backupId}/bookings", $this->headers())
            ->assertOk()->assertJsonPath('data.0.provisional_status', 'OPTED_IN')
            ->assertJsonPath('data.0.pending_sailing.id', $this->sailingId);

        DB::table('attendee_ferry_bookings')->where('id', $paid['booking'])->update([
            'ferry_sailing_id' => $this->sailingId, 'backup_sailing_id' => null,
            'refund_if_not_running' => true, 'provisional_paid_at' => null,
        ]);
        $csv = $this->get($this->base()."/sailings/{$this->sailingId}/bookings/export", $this->headers())
            ->assertOk()->streamedContent();
        $rows = array_map(fn (string $row) => str_getcsv($row, ',', '"', '\\'), explode("\n", trim($csv)));
        $row = array_combine($rows[0], $rows[1]);
        $this->assertSame('Pending confirmation', $row['Provisional Status']);
        $this->assertStringStartsWith('Pending sailing: Pier · ', $row['Pending Sailing']);
        $this->assertSame('Refund if cancelled', $row['Fallback']);
    }

    public function test_sailing_edits_cannot_reduce_bookable_capacity_below_active_bookings(): void
    {
        $this->booking('RESERVED', now()->addHour(), 'Alice');
        $this->booking('AWAITING_OFFLINE_PAYMENT', null, 'Bob');
        $this->booking('RESERVED', now()->subMinute(), 'Expired');
        $url = $this->base()."/sailings/{$this->sailingId}";
        $data = [
            'direction' => 'OUTBOUND', 'departs_at' => '2030-06-01T10:00:00+00:00',
            'departure_pier_id' => $this->pierId, 'arrival_label' => 'Island',
            'capacity' => 5, 'staff_hold' => 1,
        ];

        foreach ([['capacity' => 2], ['staff_hold' => 4]] as $change) {
            $response = $this->putJson($url, array_replace($data, $change), $this->headers())
                ->assertUnprocessable()->assertJsonValidationErrors('capacity');
            $this->assertStringContainsString('2 booked seats', $response->json('errors.capacity.0'));
            $this->assertDatabaseHas('event_ferry_sailings', [
                'id' => $this->sailingId, 'capacity' => 5, 'staff_hold' => 1,
            ]);
        }

        $this->putJson($url, array_replace($data, ['capacity' => 3]), $this->headers())
            ->assertOk()->assertJsonPath('data.booked_count', 2)
            ->assertJsonPath('data.bookable_capacity', 2);
        $this->assertDatabaseHas('event_ferry_sailings', [
            'id' => $this->sailingId, 'capacity' => 3, 'staff_hold' => 1,
        ]);
    }

    public function test_zero_minimum_creates_a_confirmed_sailing_without_a_deadline(): void
    {
        $sailing = app(FerryHandler::class)->saveSailing($this->eventId, [
            'direction' => 'OUTBOUND',
            'departs_at' => now()->addDays(2)->toDateTimeString(),
            'departure_pier_id' => $this->pierId,
            'capacity' => 5,
            'staff_hold' => 1,
            'min_passengers' => 0,
        ]);

        $this->assertNull($sailing['min_passengers']);
        $this->assertNull($sailing['confirmation_deadline_at']);
        $this->assertSame('CONFIRMED', $sailing['confirmation_status']);
        $this->assertDatabaseHas('event_ferry_sailings', [
            'id' => $sailing['id'],
            'min_passengers' => null,
            'confirmation_status' => 'CONFIRMED',
        ]);
    }

    public function test_removing_provisional_minimum_confirms_sailing_and_preserves_paid_backup_choice(): void
    {
        $backupId = $this->sailing();
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'PROVISIONAL',
        ]);
        $order = $this->booking('COMPLETED', null, 'Paid', 'PAYMENT_RECEIVED', $backupId);
        $attendeeId = DB::table('attendees')->where('order_id', $order['order'])->value('id');
        DB::table('attendee_ferry_bookings')->where('id', $order['booking'])->update([
            'status' => 'CONFIRMED',
            'provisional_sailing_id' => $this->sailingId,
            'backup_sailing_id' => $backupId,
            'provisional_paid_at' => now(),
        ]);

        $sailing = DB::table('event_ferry_sailings')->where('id', $this->sailingId)->first();
        app(FerryHandler::class)->saveSailing($this->eventId, [
            'direction' => $sailing->direction,
            'departs_at' => $sailing->departs_at,
            'departure_pier_id' => $sailing->departure_pier_id,
            'capacity' => $sailing->capacity,
            'staff_hold' => $sailing->staff_hold,
            'min_passengers' => 0,
            'confirmation_deadline_at' => null,
        ], $this->sailingId);

        $booking = DB::table('attendee_ferry_bookings')->where('attendee_id', $attendeeId)->first();
        $this->assertSame('CONFIRMED', DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('confirmation_status'));
        $this->assertNull(DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('min_passengers'));
        $this->assertNull(DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('confirmation_deadline_at'));
        $this->assertSame($this->sailingId, (int) $booking->ferry_sailing_id);
        $this->assertNull($booking->provisional_sailing_id);
        $this->assertSame($backupId, (int) $booking->backup_sailing_id);
        $this->assertDatabaseHas('ferry_provisional_action_tokens', [
            'booking_id' => $booking->id,
            'action' => 'KEEP_BACKUP',
        ]);
        $this->assertDatabaseMissing('ferry_provisional_action_tokens', [
            'booking_id' => $booking->id,
            'action' => 'REQUEST_REFUND',
        ]);
        $this->assertSame('PAYMENT_RECEIVED', DB::table('orders')->where('id', $order['order'])->value('payment_status'));
        $this->assertNull(DB::table('orders')->where('id', $order['order'])->value('refund_status'));
    }

    public function test_removing_minimum_does_not_reopen_a_cancelled_sailing(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update([
            'min_passengers' => 2,
            'confirmation_deadline_at' => now()->addHours(2),
            'confirmation_status' => 'CANCELLED_NOT_MET',
        ]);
        $sailing = DB::table('event_ferry_sailings')->where('id', $this->sailingId)->first();

        app(FerryHandler::class)->saveSailing($this->eventId, [
            'direction' => $sailing->direction,
            'departs_at' => $sailing->departs_at,
            'departure_pier_id' => $sailing->departure_pier_id,
            'capacity' => $sailing->capacity,
            'staff_hold' => $sailing->staff_hold,
            'min_passengers' => '',
            'confirmation_deadline_at' => null,
        ], $this->sailingId);

        $this->assertSame('CANCELLED_NOT_MET', DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('confirmation_status'));
        $this->assertNull(DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('min_passengers'));
    }

    public function test_search_matches_full_and_partial_attendee_names(): void
    {
        $this->booking('RESERVED', now()->addHour(), 'Alice');
        $this->booking('RESERVED', now()->addHour(), 'Bob');
        $url = $this->base()."/sailings/{$this->sailingId}/bookings";

        foreach (['alice', 'ALIce ExAmple', 'lice exa'] as $search) {
            $this->getJson($url.'?search='.urlencode($search), $this->headers())
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.attendee_name', 'Alice Example');
        }
        $this->getJson($url.'?search='.urlencode('Alice_Example'), $this->headers())
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_move_enforces_capacity_direction_scope_and_override(): void
    {
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice')['booking'];
        $target = $this->sailing(capacity: 1);
        $this->booking('RESERVED', now()->addHour(), 'Bob', sailingId: $target);
        $url = $this->base()."/bookings/$booking/move";
        $this->putJson($url, ['target_sailing_id' => $target], $this->headers())->assertUnprocessable();
        $this->assertSame($this->sailingId, (int) DB::table('attendee_ferry_bookings')->where('id', $booking)->value('ferry_sailing_id'));
        $wrongDirection = $this->sailing(direction: 'RETURN');
        $this->putJson($url, ['target_sailing_id' => $wrongDirection, 'allow_overbook' => true], $this->headers())->assertUnprocessable();
        $this->putJson($url, ['target_sailing_id' => 99999999], $this->headers())->assertUnprocessable();
        $this->putJson($url, ['target_sailing_id' => $target, 'allow_overbook' => true], $this->headers())->assertOk()
            ->assertJsonPath('data.booking.id', $booking)
            ->assertJsonPath('data.source_sailing.booked_count', 0)
            ->assertJsonPath('data.target_sailing.booked_count', 2);
        $this->assertSame($target, (int) DB::table('attendee_ferry_bookings')->where('id', $booking)->value('ferry_sailing_id'));
        $this->getJson($this->base()."/sailings/$target", $this->headers())->assertJsonPath('data.booked_count', 2)->assertJsonPath('data.remaining_seats', 0);
    }

    public function test_move_to_available_sailing_does_not_change_booking_price(): void
    {
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice')['booking'];
        $target = $this->sailing();
        DB::table('event_ferry_sailings')->where('id', $target)->update(['price' => 12]);
        $this->putJson($this->base()."/bookings/$booking/move", ['target_sailing_id' => $target], $this->headers())
            ->assertOk()->assertJsonPath('data.booking.ferry_sailing_id', $target)
            ->assertJsonPath('data.target_sailing.booked_count', 1);
        $this->assertEquals(0, DB::table('attendee_ferry_bookings')->where('id', $booking)->value('price'));
    }

    public function test_move_notification_is_queued_after_commit_with_both_sailings_and_reminders(): void
    {
        Mail::fake();
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice');
        $attendeeId = DB::table('attendees')->where('order_id', $booking['order'])->value('id');
        DB::table('attendees')->where('id', $attendeeId)->update(['email' => 'guest@example.com']);
        $target = $this->sailing();
        DB::table('event_ferry_sailings')->where('id', $target)->update(['boat_name' => 'New boat', 'arrival_label' => 'New island']);
        $return = $this->sailing(direction: 'RETURN');
        DB::table('event_ferry_sailings')->where('id', $return)->update(['boat_name' => 'Return boat']);
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId, 'order_id' => $booking['order'], 'attendee_id' => $attendeeId,
            'direction' => 'RETURN', 'ferry_sailing_id' => $return, 'price' => 0, 'status' => 'RESERVED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('event_community_rules')->insert([
            'event_id' => $this->eventId, 'title' => 'Respect', 'body' => 'Body',
            'short_reminder' => 'Be kind', 'is_active' => true, 'sort_order' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->putJson($this->base()."/bookings/{$booking['booking']}/move", [
            'target_sailing_id' => $target, 'notify_guest' => true,
        ], $this->headers())->assertOk();

        Mail::assertQueued(FerrySailingChangedMail::class, 1);
        Mail::assertQueued(FerrySailingChangedMail::class, function ($mail) use ($target, $return) {
            $content = $mail->content()->with;
            $html = $mail->render();

            return $mail->hasTo('guest@example.com')
                && $content['oldSailing']['id'] === $this->sailingId
                && $content['newSailing']['id'] === $target
                && array_column($content['sailings'], 'sailing_id') === [$target, $return]
                && str_contains($html, 'New boat')
                && ! str_contains($html, 'New island')
                && str_contains($html, 'Return boat')
                && str_contains($html, 'Be kind');
        });
    }

    public function test_move_notification_falls_back_to_buyer_email(): void
    {
        Mail::fake();
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice');
        DB::table('attendees')->where('order_id', $booking['order'])->update(['email' => null]);
        DB::table('orders')->where('id', $booking['order'])->update(['email' => 'buyer@example.com']);
        $this->putJson($this->base()."/bookings/{$booking['booking']}/move", [
            'target_sailing_id' => $this->sailing(), 'notify_guest' => true,
        ], $this->headers())->assertOk();
        Mail::assertQueued(FerrySailingChangedMail::class, fn ($mail) => $mail->hasTo('buyer@example.com'));
    }

    public function test_notification_queries_exclude_cancelled_deleted_and_released_guests_and_bookings(): void
    {
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice');
        $order = $booking['order'];
        $alice = DB::table('attendees')->where('order_id', $order)->value('id');
        $this->insertAttendee($order, $this->productId, $this->priceId, $this->occurrenceId, 'CANCELLED');
        $this->insertAttendee($order, $this->productId, $this->priceId, $this->occurrenceId, 'ACTIVE', true);
        $this->insertAttendee($order, $this->productId, $this->priceId, $this->occurrenceId);
        $guests = DB::table('attendees')->where('order_id', $order)->orderBy('id')->get();
        foreach ($guests->skip(1) as $guest) {
            DB::table('attendee_ferry_bookings')->insert([
                'event_id' => $this->eventId, 'order_id' => $order, 'attendee_id' => $guest->id,
                'direction' => 'OUTBOUND', 'ferry_sailing_id' => $this->sailingId, 'price' => 0,
                'status' => $guest->id === $guests->last()->id ? 'RELEASED' : 'RESERVED',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $repository = app(FerryBookingRepository::class);
        $this->assertEquals([$alice], $repository->notificationRecipients($this->eventId, sailingId: $this->sailingId)->pluck('id')->all());
        $this->assertEquals([$alice, $guests->last()->id], $repository->notificationOrderAttendees($this->eventId, [$order])->pluck('id')->all());
        $details = app(FerryTicketDetailsService::class)->forAttendees($this->eventId, $guests->pluck('id')->all());
        $this->assertEquals([$alice], array_keys($details));
    }

    public function test_moving_a_guest_notifies_the_guest_and_buyer_with_the_correct_recap(): void
    {
        Mail::fake();
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice');
        $order = $booking['order'];
        $alice = DB::table('attendees')->where('order_id', $order)->value('id');
        DB::table('orders')->where('id', $order)->update(['email' => 'buyer@example.com']);
        DB::table('attendees')->where('id', $alice)->update(['email' => 'alice@example.com']);
        $this->insertAttendee($order, $this->productId, $this->priceId, $this->occurrenceId);
        $bob = DB::table('attendees')->where('order_id', $order)->where('id', '!=', $alice)->value('id');
        DB::table('attendees')->where('id', $bob)->update(['first_name' => 'Bob', 'last_name' => 'Example', 'email' => 'buyer@example.com']);
        $return = $this->sailing(direction: 'RETURN');
        foreach ([$alice, $bob] as $guest) {
            foreach (['OUTBOUND' => $this->sailingId, 'RETURN' => $return] as $direction => $sailingId) {
                if ($guest === $alice && $direction === 'OUTBOUND') {
                    continue;
                }
                DB::table('attendee_ferry_bookings')->insert([
                    'event_id' => $this->eventId, 'order_id' => $order, 'attendee_id' => $guest,
                    'direction' => $direction, 'ferry_sailing_id' => $sailingId, 'price' => 0,
                    'status' => 'RESERVED', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $target = $this->sailing();
        $this->putJson($this->base()."/bookings/{$booking['booking']}/move", [
            'target_sailing_id' => $target, 'notify_guest' => true,
        ], $this->headers())->assertOk();

        Mail::assertQueued(FerrySailingChangedMail::class, 2);
        Mail::assertQueued(FerrySailingChangedMail::class, fn ($mail) => $mail->hasTo('alice@example.com')
            && array_column($mail->content()->with['sailings'], 'sailing_id') === [$target, $return]
            && ! str_contains($mail->render(), 'Group ferry recap')
            && ! str_contains($mail->render(), 'Bob Example'));
        Mail::assertQueued(FerrySailingChangedMail::class, fn ($mail) => $mail->hasTo('buyer@example.com')
            && str_contains($mail->render(), 'Group ferry recap')
            && str_contains($mail->render(), 'Alice Example')
            && str_contains($mail->render(), 'Bob Example')
            && str_contains($mail->render(), '2 guests'));
    }

    public function test_sailing_edit_notifies_guest_using_buyer_email_fallback(): void
    {
        Mail::fake();
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice');
        DB::table('attendees')->where('order_id', $booking['order'])->update(['email' => null]);
        DB::table('orders')->where('id', $booking['order'])->update(['email' => 'buyer@example.com']);

        $this->putJson($this->base()."/sailings/{$this->sailingId}", [
            'direction' => 'OUTBOUND', 'departs_at' => '2030-06-01T10:00:00+00:00',
            'departure_pier_id' => $this->pierId, 'arrival_label' => 'Island',
            'capacity' => 5, 'staff_hold' => 1, 'notify_guests' => true,
        ], $this->headers())->assertOk();

        Mail::assertQueued(FerrySailingChangedMail::class, 1);
        Mail::assertQueued(FerrySailingChangedMail::class, fn ($mail) => $mail->hasTo('buyer@example.com')
            && array_column($mail->content()->with['sailings'], 'sailing_id') === [$this->sailingId]);
    }

    public function test_move_notification_is_not_queued_when_disabled_omitted_or_move_fails(): void
    {
        Mail::fake();
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice')['booking'];
        $target = $this->sailing();
        $url = $this->base()."/bookings/$booking/move";
        $this->putJson($url, ['target_sailing_id' => $target, 'notify_guest' => false], $this->headers())->assertOk();
        $this->putJson($url, ['target_sailing_id' => $this->sailingId], $this->headers())->assertOk();
        $full = $this->sailing(capacity: 1);
        $this->booking('RESERVED', now()->addHour(), 'Bob', sailingId: $full);
        $this->putJson($url, ['target_sailing_id' => $full, 'notify_guest' => true], $this->headers())->assertUnprocessable();
        Mail::assertNothingOutgoing();
    }

    public function test_other_event_booking_and_sailing_are_not_accessible(): void
    {
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice')['booking'];
        $otherEvent = $this->insertEvent();
        $otherSailing = $this->sailing();
        DB::table('event_ferry_sailings')->where('id', $otherSailing)->update(['event_id' => $otherEvent]);
        $this->getJson($this->base()."/sailings/$otherSailing/bookings", $this->headers())->assertNotFound();
        $this->putJson($this->base()."/bookings/$booking/move", ['target_sailing_id' => $otherSailing], $this->headers())->assertUnprocessable();
        $this->assertSame($this->sailingId, (int) DB::table('attendee_ferry_bookings')->where('id', $booking)->value('ferry_sailing_id'));
    }

    public function test_booking_from_another_event_cannot_be_moved(): void
    {
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice')['booking'];
        $otherEvent = $this->insertEvent();
        $otherPier = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $otherEvent, 'name' => 'Other pier', 'colour' => '#123456', 'symbol' => 'circle',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $target = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $otherEvent, 'direction' => 'OUTBOUND', 'departs_at' => now()->addDay(),
            'departure_pier_id' => $otherPier, 'arrival_label' => 'Island', 'capacity' => 5,
            'staff_hold' => 0, 'price' => 0, 'is_hidden' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->putJson("/events/$otherEvent/ferry/bookings/$booking/move", ['target_sailing_id' => $target], $this->headers())
            ->assertNotFound();
        $this->assertSame($this->sailingId, (int) DB::table('attendee_ferry_bookings')->where('id', $booking)->value('ferry_sailing_id'));
    }

    public function test_financially_restricted_organizer_cannot_see_prices_or_order_keys(): void
    {
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice');
        $reference = DB::table('orders')->where('id', $booking['order'])->value('short_id');
        $target = $this->sailing();
        $user = $this->addAccountUser($this->accountId, Role::ORGANIZER);
        $this->setPermissionOverrides($user, $this->accountId, ['VIEW_FINANCIALS' => false]);
        $headers = $this->headersFor($user, $this->accountId);

        $this->getJson($this->base()."/sailings/{$this->sailingId}/bookings", $headers)->assertOk()
            ->assertJsonPath('data.0.order_short_id', null)->assertJsonMissingPath('data.0.price');
        $this->getJson($this->base()."/sailings/{$this->sailingId}/bookings?search=$reference", $headers)
            ->assertOk()->assertJsonCount(0, 'data');
        $csv = $this->get($this->base()."/sailings/{$this->sailingId}/bookings/export", $headers)->assertOk()->streamedContent();
        $this->assertStringNotContainsString($reference, $csv);
        $this->putJson($this->base()."/bookings/{$booking['booking']}/move", ['target_sailing_id' => $target], $headers)
            ->assertOk()->assertJsonPath('data.booking.order_short_id', null)
            ->assertJsonMissingPath('data.booking.price')->assertJsonMissingPath('data.source_sailing.price')
            ->assertJsonMissingPath('data.target_sailing.price');
    }

    public function test_viewer_cannot_access_namelist_export_or_move(): void
    {
        $booking = $this->booking('RESERVED', now()->addHour(), 'Alice')['booking'];
        $viewer = $this->addAccountUser($this->accountId, Role::VIEWER);
        $headers = $this->headersFor($viewer, $this->accountId);
        $this->getJson($this->base()."/sailings/{$this->sailingId}/bookings", $headers)->assertForbidden();
        $this->getJson($this->base()."/sailings/{$this->sailingId}/bookings/export", $headers)->assertForbidden();
        $this->putJson($this->base()."/bookings/$booking/move", ['target_sailing_id' => $this->sailingId], $headers)->assertForbidden();
    }

    public function test_public_attendee_ticket_includes_active_ferry_bookings_and_enabled_reminders(): void
    {
        $booking = $this->booking('AWAITING_OFFLINE_PAYMENT', null, 'Alice');
        $attendee = DB::table('attendees')->where('order_id', $booking['order'])->first();
        $returnSailing = $this->sailing(direction: 'RETURN');
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId, 'order_id' => $booking['order'], 'attendee_id' => $attendee->id,
            'direction' => 'RETURN', 'ferry_sailing_id' => $returnSailing,
            'price' => 12, 'status' => 'CONFIRMED', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('event_community_rules')->insert([
            [
                'event_id' => $this->eventId, 'title' => 'Inactive', 'body' => 'Body',
                'short_reminder' => 'Not shown', 'is_active' => false, 'sort_order' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'event_id' => $this->eventId, 'title' => 'Respect', 'body' => 'Body',
                'short_reminder' => 'Be kind', 'is_active' => true, 'sort_order' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        $this->getJson("/public/events/{$this->eventId}/attendees/{$attendee->short_id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.ferry_bookings')
            ->assertJsonPath('data.ferry_bookings.0.direction', 'OUTBOUND')
            ->assertJsonPath('data.ferry_bookings.1.direction', 'RETURN')
            ->assertJsonPath('data.ferry_bookings.0.departure_pier.name', 'Pier')
            ->assertJsonPath('data.ferry_bookings.1.price', 12)
            ->assertJsonPath('data.community_rule_reminders.0.short_reminder', 'Be kind')
            ->assertJsonMissing(['short_reminder' => 'Not shown']);

        DB::table('event_community_rule_settings')->where('event_id', $this->eventId)->update(['is_enabled' => false]);
        $this->getJson("/public/events/{$this->eventId}/attendees/{$attendee->short_id}")
            ->assertOk()
            ->assertJsonCount(0, 'data.community_rule_reminders');
    }

    private function sailing(int $capacity = 5, string $direction = 'OUTBOUND'): int
    {
        return DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'direction' => $direction, 'departs_at' => now()->addDay(),
            'departure_pier_id' => $this->pierId, 'arrival_label' => 'Island', 'capacity' => $capacity,
            'staff_hold' => $capacity === 5 ? 1 : 0, 'price' => 0, 'is_hidden' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function booking(string $status, ?\DateTimeInterface $until, string $name, string $payment = 'AWAITING_PAYMENT', ?int $sailingId = null): array
    {
        $order = $this->insertOrder($status, $until);
        DB::table('orders')->where('id', $order)->update(['payment_status' => $payment]);
        $this->insertAttendee($order, $this->productId, $this->priceId, $this->occurrenceId);
        $attendee = DB::table('attendees')->where('order_id', $order)->first();
        DB::table('attendees')->where('id', $attendee->id)->update(['first_name' => $name, 'last_name' => 'Example']);
        $booking = DB::table('attendee_ferry_bookings')->insertGetId([
            'event_id' => $this->eventId, 'order_id' => $order, 'attendee_id' => $attendee->id,
            'direction' => 'OUTBOUND', 'ferry_sailing_id' => $sailingId ?? $this->sailingId,
            'price' => 0, 'status' => 'RESERVED', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return compact('order', 'booking');
    }

    private function base(): string
    {
        return "/events/{$this->eventId}/ferry";
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }
}

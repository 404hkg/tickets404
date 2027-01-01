<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\Mail\Ferry\FerrySailingChangedMail;
use HiEvents\Mail\Order\OrderSummary;
use HiEvents\Models\Order;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Ferry\ProvisionalFerrySailingService;
use HiEvents\Services\Domain\Order\OrderOwnerAccessTokenService;
use HiEvents\Services\Domain\Order\PaymentLink\OrderPaymentLinkTokenService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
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

    private string $orderUrl;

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
        $this->orderUrl = "/public/events/{$this->eventId}/order/$shortId";
        $this->url = $this->orderUrl.'/ferry-assignments';
    }

    public function test_swaps_held_seats_on_full_sailings(): void
    {
        $this->getJson($this->ownerUrl())->assertOk()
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

        $this->getJson($this->ownerUrl())->assertJsonCount(2, 'directions.0.attendees');
        $this->assign(['fuel' => $this->early])->assertNotFound();

        DB::table('attendees')->where('id', $this->attendees['second']->id)->update(['status' => 'CANCELLED']);
        $this->getJson($this->ownerUrl())->assertOk()->assertJsonPath('directions', []);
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

    public function test_rejects_ferry_assignment_access_without_owner_credentials(): void
    {
        $this->getJson($this->url)->assertForbidden();
        $this->putJson($this->url, [
            'assignments' => [[
                'attendee_short_id' => $this->attendees['first']->short_id,
                'sailing_id' => $this->late,
            ]],
        ])->assertForbidden();
        $this->patchJson($this->orderUrl, ['first_name' => 'Changed'])->assertForbidden();
        $this->patchJson($this->orderUrl.'/attendees/'.$this->attendees['first']->short_id, [
            'first_name' => 'Changed',
        ])->assertForbidden();
        $this->postJson($this->orderUrl.'/resend-confirmation')->assertForbidden();
        $this->postJson($this->orderUrl.'/attendees/'.$this->attendees['first']->short_id.'/resend-ticket')
            ->assertForbidden();

        $this->assertSailing('first', $this->early);
    }

    public function test_checkout_session_owner_can_manage_guests_but_payment_link_payer_cannot(): void
    {
        DB::table('orders')->where('id', $this->orderId)->update(['session_id' => 'checkout-owner-session']);

        $this->getJson($this->url.'?session_identifier=checkout-owner-session')->assertOk();

        DB::table('orders')->where('id', $this->orderId)->update([
            'session_id' => null,
            'payment_link_created_at' => now(),
        ]);
        $order = app(OrderRepositoryInterface::class)->findById($this->orderId);
        parse_str((string) parse_url(app(OrderPaymentLinkTokenService::class)->urlFor($order), PHP_URL_QUERY), $query);
        $paymentLinkQuery = '?session_identifier='.$query['session_identifier'];

        $this->getJson($this->orderUrl.$paymentLinkQuery)->assertOk()
            ->assertJsonPath('data.owner_access', false)
            ->assertJsonMissingPath('data.attendees');
        $this->getJson($this->url.$paymentLinkQuery)->assertForbidden();
        $this->patchJson($this->orderUrl.'/attendees/'.$this->attendees['first']->short_id.$paymentLinkQuery, [
            'first_name' => 'Changed',
        ])->assertForbidden();
    }

    public function test_order_summary_hides_guest_details_without_owner_access(): void
    {
        $shortId = Order::query()->findOrFail($this->orderId)->short_id;
        $url = $this->orderUrl;

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.owner_access', false)
            ->assertJsonMissingPath('data.email')
            ->assertJsonMissingPath('data.attendees');

        parse_str((string) parse_url($this->ownerUrl(), PHP_URL_QUERY), $query);

        $this->getJson($url.'?owner_access_token='.$query['owner_access_token'])
            ->assertOk()
            ->assertJsonPath('data.owner_access', true)
            ->assertJsonCount(2, 'data.attendees');
    }

    public function test_legacy_order_link_can_request_a_signed_owner_link_by_email(): void
    {
        $this->postJson($this->orderUrl.'/request-access-link')->assertOk();

        Mail::assertQueued(OrderSummary::class, function (OrderSummary $mail): bool {
            $orderUrl = $mail->content()->with['orderUrl'];
            parse_str((string) parse_url($orderUrl, PHP_URL_QUERY), $query);

            return isset($query['owner_access_token'])
                && $this->getJson($this->orderUrl.'?owner_access_token='.$query['owner_access_token'])
                    ->assertOk()
                    ->assertJsonPath('data.owner_access', true)
                    ->assertJsonCount(2, 'data.attendees');
        });
    }

    public function test_provisional_action_and_automatic_refund_are_invalidated_on_seat_swap(): void
    {
        foreach (array_values($this->attendees) as $attendee) {
            DB::table('attendees')->where('id', $attendee->id)->update(['status' => 'ACTIVE']);
        }
        DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendees['first']->id)
            ->update(['provisional_sailing_id' => $this->early, 'refund_if_not_running' => true]);
        $booking = DB::table('attendee_ferry_bookings')->where('attendee_id', $this->attendees['first']->id)->first();
        $token = 'previous-guest-refund-token';
        $tokenId = DB::table('ferry_provisional_action_tokens')->insertGetId([
            'event_id' => $this->eventId,
            'booking_id' => $booking->id,
            'attendee_id' => $this->attendees['first']->id,
            'provisional_sailing_id' => $this->early,
            'action' => 'REQUEST_REFUND',
            'token_hash' => hash('sha256', $token),
            'request_id' => (string) Str::uuid(),
            'include_processing_fee' => true,
            'expires_at' => now()->addDay(),
            'refund_deadline_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assign(['first' => $this->late, 'second' => $this->early])->assertOk();

        $this->assertNotNull(DB::table('ferry_provisional_action_tokens')->where('id', $tokenId)->value('used_at'));
        $this->get('/public/ferry/provisional/'.$token)->assertNotFound();
        app(ProvisionalFerrySailingService::class)->processAutomaticRefund($tokenId);
        $this->assertSame('ACTIVE', DB::table('attendees')->where('id', $this->attendees['second']->id)->value('status'));
    }

    private function assign(array $sailingsByName): TestResponse
    {
        $assignments = [];
        foreach ($sailingsByName as $name => $sailingId) {
            $assignments[] = ['attendee_short_id' => $this->attendees[$name]->short_id, 'sailing_id' => $sailingId];
        }

        return $this->putJson($this->ownerUrl(), ['assignments' => $assignments]);
    }

    private function ownerUrl(): string
    {
        $order = app(OrderRepositoryInterface::class)->findById($this->orderId);

        return $this->url.'?owner_access_token='.app(OrderOwnerAccessTokenService::class)->tokenFor($order);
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

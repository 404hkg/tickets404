<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Services\Domain\Ferry\FerryPaymentIntentCancellationService;
use HiEvents\Services\Domain\Payment\Stripe\DTOs\CreatePaymentIntentResponseDTO;
use HiEvents\Services\Domain\Payment\Stripe\StripePaymentIntentCreationService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\Stripe\StripeClientFactory;
use HiEvents\Services\Infrastructure\Stripe\StripeConfigurationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\StripeClient;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryCheckoutPaymentGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private const SESSION = 'ferry-checkout-session';

    private string $orderShortId;

    private int $sailingId;

    private int $orderId;

    private int $productId;

    private int $priceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $occurrenceId = $this->insertOccurrence();
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, null);
        $orderId = $this->insertOrder(OrderStatus::RESERVED->name, now()->addMinutes(15));
        $this->productId = $productId;
        $this->priceId = $priceId;
        $this->orderId = $orderId;
        DB::table('orders')->where('id', $orderId)->update([
            'session_id' => self::SESSION,
            'first_name' => 'Buyer',
            'last_name' => 'Example',
            'email' => 'buyer@example.test',
            'total_gross' => 10,
            'payment_status' => 'AWAITING_PAYMENT',
        ]);
        $this->orderShortId = DB::table('orders')->where('id', $orderId)->value('short_id');
        $this->insertOrderItem($orderId, $productId, $priceId, $occurrenceId, 1);
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId,
            'name' => 'Pier',
            'colour' => '#123456',
            'symbol' => 'circle',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->sailingId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId,
            'direction' => 'OUTBOUND',
            'departs_at' => now()->addDays(1),
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'capacity' => 10,
            'staff_hold' => 0,
            'price' => 0,
            'is_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_settings')->insert([
            'event_id' => $this->eventId,
            'payment_providers' => json_encode(['STRIPE', 'OFFLINE']),
            'payment_links_enabled' => true,
            'require_billing_address' => false,
            'offline_payment_instructions' => '<p>Pay by bank transfer</p>',
            'offline_payment_reporting_enabled' => true,
            'payment_link_expiry_hours' => 72,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function ticketTotals(): array
    {
        return ['free tickets' => [0.0, 9.5], 'discounted tickets' => [7.0, 16.5]];
    }

    public function test_paying_reuses_the_open_payment_intent_when_pricing_is_unchanged(): void
    {
        Event::fake();
        $this->app->instance(DomainEventDispatcherService::class, Mockery::mock(DomainEventDispatcherService::class)->shouldIgnoreMissing());
        Mail::fake();
        Queue::fake();
        DB::table('orders')->where('id', $this->orderId)->update(['total_before_additions' => 10]);
        DB::table('order_items')->where('order_id', $this->orderId)->update([
            'price' => 10, 'total_before_additions' => 10, 'total_gross' => 10,
            'fee_pricing_snapshot' => json_encode([
                'fees' => [['name' => 'Fee', 'rate' => 3.5, 'type' => 'PERCENTAGE', 'payment_method_scope' => 'STRIPE']],
                'taxes' => [['name' => 'Tax', 'rate' => 7, 'type' => 'PERCENTAGE']],
            ]),
        ]);
        $item = DB::table('order_items')->where('order_id', $this->orderId)->first();
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $item->event_occurrence_id);
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId, 'order_id' => $this->orderId,
            'attendee_id' => DB::table('attendees')->where('order_id', $this->orderId)->value('id'),
            'direction' => 'OUTBOUND', 'ferry_sailing_id' => $this->sailingId,
            'price' => 0, 'status' => 'RESERVED', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->app->instance(StripeClientFactory::class, Mockery::mock(StripeClientFactory::class, [
            'createForPlatform' => Mockery::mock(StripeClient::class),
        ]));
        $this->app->instance(StripeConfigurationService::class, Mockery::mock(StripeConfigurationService::class, [
            'getPrimaryPlatform' => null,
            'getPublicKey' => 'pk_test',
        ]));
        $intents = Mockery::mock(StripePaymentIntentCreationService::class);
        $intents->shouldReceive('createPaymentIntentWithClient')->once()
            ->andReturn(new CreatePaymentIntentResponseDTO(paymentIntentId: 'pi_first', clientSecret: 'pi_first_secret'));
        $intents->shouldReceive('retrievePaymentIntentClientSecretWithClient')->twice()->andReturn('pi_first_secret');
        $this->app->instance(StripePaymentIntentCreationService::class, $intents);
        $url = "/public/events/{$this->eventId}/order/{$this->orderShortId}/stripe/payment_intent?session_identifier=".self::SESSION;

        foreach (range(1, 3) as $ignored) {
            $this->postJson($url)->assertOk()->assertJsonPath('client_secret', 'pi_first_secret');
        }

        $this->assertSame(['pi_first'], DB::table('stripe_payments')->where('order_id', $this->orderId)->pluck('payment_intent_id')->all());
    }

    public function test_free_order_requires_refund_policy_acknowledgement_before_completion(): void
    {
        Event::fake();
        Mail::fake();
        Queue::fake();
        $this->app->instance(DomainEventDispatcherService::class, Mockery::mock(DomainEventDispatcherService::class)->shouldIgnoreMissing());
        DB::table('events')->where('id', $this->eventId)->update([
            'refund_policy' => 'No refunds',
            'require_refund_policy_acknowledgement' => true,
        ]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'first_name' => null, 'last_name' => null, 'email' => null,
            'total_before_additions' => 0, 'total_gross' => 0,
        ]);
        DB::table('order_items')->where('order_id', $this->orderId)->update([
            'price' => 0, 'total_before_additions' => 0, 'total_gross' => 0,
        ]);
        $attendee = [
            'product_id' => $this->productId, 'product_price_id' => $this->priceId,
            'first_name' => 'Buyer', 'last_name' => 'Example', 'email' => 'buyer@example.test',
            'email_confirmation' => 'buyer@example.test',
            'ferry_sailings' => ['OUTBOUND' => $this->sailingId],
        ];
        $payload = ['order' => $attendee, 'products' => [$attendee]];
        $url = "/public/events/{$this->eventId}/order/{$this->orderShortId}?session_identifier=".self::SESSION;

        $this->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('refund_policy_acknowledged');
        $this->assertNull(DB::table('orders')->where('id', $this->orderId)->value('refund_policy_acknowledged_at'));
        $payload['refund_policy_acknowledged'] = true;
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('data.status', 'COMPLETED');
        $this->assertNotNull(DB::table('orders')->where('id', $this->orderId)->value('refund_policy_acknowledged_at'));
    }

    #[DataProvider('ticketTotals')]
    public function test_paid_ferries_are_charged_once_across_resubmission_and_offline_checkout(float $ticketTotal, float $expectedTotal): void
    {
        Event::fake();
        $this->app->instance(DomainEventDispatcherService::class, Mockery::mock(DomainEventDispatcherService::class)->shouldIgnoreMissing());
        Mail::fake();
        Queue::fake();
        DB::table('orders')->where('id', $this->orderId)->update([
            'first_name' => null, 'last_name' => null, 'email' => null,
            'total_before_additions' => $ticketTotal, 'total_gross' => $ticketTotal,
        ]);
        DB::table('order_items')->where('order_id', $this->orderId)->update([
            'quantity' => 2, 'price' => 10, 'total_before_additions' => $ticketTotal, 'total_gross' => $ticketTotal,
        ]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 3.25]);
        $source = DB::table('event_ferry_sailings')->where('id', $this->sailingId)->first();
        $returnId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'direction' => 'RETURN', 'departs_at' => now()->addDays(2),
            'departure_pier_id' => $source->departure_pier_id, 'arrival_label' => 'Mainland',
            'capacity' => 10, 'staff_hold' => 0, 'price' => 1.50, 'is_hidden' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $questionId = DB::table('questions')->insertGetId([
            'event_id' => $this->eventId, 'title' => 'Accessibility notes', 'type' => 'SINGLE_LINE_TEXT',
            'belongs_to' => 'ORDER', 'required' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $attendee = [
            'product_id' => $this->productId, 'product_price_id' => $this->priceId,
            'first_name' => 'Buyer', 'last_name' => 'Example', 'email' => 'buyer@example.test',
            'email_confirmation' => 'buyer@example.test',
            'ferry_sailings' => ['OUTBOUND' => $this->sailingId, 'RETURN' => $returnId],
        ];
        $payload = [
            'order' => [
                'first_name' => 'Buyer', 'last_name' => 'Example', 'email' => 'buyer@example.test',
                'email_confirmation' => 'buyer@example.test',
                'questions' => [['question_id' => $questionId, 'response' => ['answer' => 'Original']]],
            ],
            'products' => [$attendee, $attendee],
        ];
        $base = "/public/events/{$this->eventId}/order/{$this->orderShortId}";
        $query = '?session_identifier='.self::SESSION;

        $this->putJson($base.$query, $payload)->assertOk()
            ->assertJsonPath('data.total_gross', $expectedTotal)
            ->assertJsonPath('data.ferry_total', 9.5)
            ->assertJsonPath('data.is_payment_required', true)
            ->assertJsonPath('data.status', 'RESERVED');
        $ids = DB::table('attendees')->where('order_id', $this->orderId)->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $ids);
        unset($payload['order']['questions']);
        $this->putJson($base.$query, $payload)->assertOk()->assertJsonPath('data.total_gross', $expectedTotal);
        $this->assertSame($ids, DB::table('attendees')->where('order_id', $this->orderId)->orderBy('id')->pluck('id')->all());
        $this->assertSame(4, DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->count());
        $this->assertSame(1, DB::table('question_answers')->where('order_id', $this->orderId)->where('question_id', $questionId)->whereNull('deleted_at')->count());
        $payload['order']['questions'] = [['question_id' => $questionId, 'response' => (object) []]];
        $this->putJson($base.$query, $payload)->assertOk();
        $this->assertSame(0, DB::table('question_answers')->where('order_id', $this->orderId)->where('question_id', $questionId)->whereNull('deleted_at')->count());

        $this->postJson($base.'/await-offline-payment'.$query)->assertOk()
            ->assertJsonPath('data.total_gross', $expectedTotal)
            ->assertJsonPath('data.ferry_total', 9.5)
            ->assertJsonPath('data.status', 'AWAITING_OFFLINE_PAYMENT');
    }

    public function test_all_public_payment_entry_points_reject_orders_without_required_ferry_bookings(): void
    {
        $base = "/public/events/{$this->eventId}/order/{$this->orderShortId}";
        $query = '?session_identifier='.self::SESSION;

        $this->postJson($base.'/stripe/payment_intent'.$query)->assertUnprocessable();
        $this->postJson($base.'/payment-link'.$query)->assertUnprocessable();
        $this->postJson($base.'/await-offline-payment'.$query)->assertUnprocessable();

        DB::table('orders')->where('short_id', $this->orderShortId)->update([
            'status' => OrderStatus::AWAITING_OFFLINE_PAYMENT->name,
            'payment_status' => 'AWAITING_OFFLINE_PAYMENT',
            'payment_provider' => 'OFFLINE',
        ]);
        $this->postJson($base.'/report-offline-payment'.$query)->assertUnprocessable();
    }

    public function test_per_rule_phrases_are_validated_at_checkout_and_all_payment_entry_points(): void
    {
        Event::fake();
        $this->app->instance(DomainEventDispatcherService::class, Mockery::mock(DomainEventDispatcherService::class)->shouldIgnoreMissing());
        Mail::fake();
        Queue::fake();
        DB::table('orders')->where('id', $this->orderId)->update([
            'first_name' => null, 'last_name' => null, 'email' => null, 'total_before_additions' => 10,
        ]);
        DB::table('order_items')->where('order_id', $this->orderId)->update(['total_gross' => 10]);
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId, 'is_enabled' => true, 'confirmation_phrase' => 'Global',
            'phrase_mode' => 'PER_RULE', 'rules_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ruleId = DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId, 'title' => 'Rule', 'body' => 'Be kind', 'short_reminder' => 'Be kind',
            'confirmation_phrase' => 'Respect everyone', 'is_group_only' => false, 'is_active' => true,
            'sort_order' => 0, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = [
            'order' => [
                'first_name' => 'Buyer', 'last_name' => 'Example', 'email' => 'buyer@example.test',
                'email_confirmation' => 'buyer@example.test',
            ],
            'products' => [[
                'product_id' => $this->productId, 'product_price_id' => $this->priceId,
                'first_name' => 'Buyer', 'last_name' => 'Example', 'email' => 'buyer@example.test',
                'email_confirmation' => 'buyer@example.test', 'ferry_sailings' => ['OUTBOUND' => $this->sailingId],
            ]],
            'community_rules' => ['agreed_rule_ids' => [], 'rule_confirmation_phrases' => [$ruleId => ['invalid']]],
        ];
        $base = "/public/events/{$this->eventId}/order/{$this->orderShortId}";
        $query = '?session_identifier='.self::SESSION;
        $this->putJson($base.$query, $payload)->assertUnprocessable()
            ->assertJsonValidationErrors("community_rules.rule_confirmation_phrases.$ruleId");
        $payload['community_rules']['rule_confirmation_phrases'] = null;
        $this->putJson($base.$query, $payload)->assertUnprocessable()->assertJsonValidationErrors('community_rules');
        $payload['community_rules']['rule_confirmation_phrases'] = [$ruleId => '  RESPECT EVERYONE  '];
        $this->putJson($base.$query, $payload)->assertOk();
        $this->assertSame('', DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->value('confirmation_phrase'));
        $this->assertSame([$ruleId], json_decode(DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->value('agreed_rule_ids'), true));

        foreach (['{}', json_encode((object) [$ruleId => 'Wrong'])] as $phrases) {
            DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->update([
                'rule_confirmation_phrases' => $phrases,
            ]);
            foreach (['/stripe/payment_intent', '/payment-link', '/await-offline-payment'] as $path) {
                $this->postJson($base.$path.$query)->assertUnprocessable()->assertJsonValidationErrors('community_rules');
            }
        }

        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::AWAITING_OFFLINE_PAYMENT->name,
            'payment_status' => 'AWAITING_OFFLINE_PAYMENT', 'payment_provider' => 'OFFLINE',
        ]);
        foreach (['{}', json_encode((object) [$ruleId => 'Wrong'])] as $phrases) {
            DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->update([
                'rule_confirmation_phrases' => $phrases,
            ]);
            $this->postJson($base.'/report-offline-payment'.$query)->assertUnprocessable()->assertJsonValidationErrors('community_rules');
        }
    }

    public function test_offline_payment_reporting_rejects_stale_sailing_price(): void
    {
        $item = DB::table('order_items')->where('order_id', $this->orderId)->first();
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $item->event_occurrence_id);
        $attendeeId = DB::table('attendees')->where('order_id', $this->orderId)->value('id');
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId, 'order_id' => $this->orderId,
            'attendee_id' => $attendeeId, 'direction' => 'OUTBOUND', 'ferry_sailing_id' => $this->sailingId,
            'price' => 0, 'status' => 'RESERVED', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->where('id', $this->orderId)->update([
            'status' => OrderStatus::AWAITING_OFFLINE_PAYMENT->name,
            'payment_status' => 'AWAITING_OFFLINE_PAYMENT', 'payment_provider' => 'OFFLINE',
        ]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);

        $this->postJson("/public/events/{$this->eventId}/order/{$this->orderShortId}/report-offline-payment?session_identifier=".self::SESSION)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ferry_sailings')
            ->assertJsonPath('errors.ferry_sailings.0', 'Ferry prices have changed. Please contact the event organizer to resolve this.');
        $this->assertNull(DB::table('orders')->where('id', $this->orderId)->value('offline_payment_reported_at'));
    }

    public function test_stripe_preflight_rejects_stale_sailing_price(): void
    {
        $item = DB::table('order_items')->where('order_id', $this->orderId)->first();
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $item->event_occurrence_id);
        $attendeeId = DB::table('attendees')->where('order_id', $this->orderId)->value('id');
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId, 'order_id' => $this->orderId,
            'attendee_id' => $attendeeId, 'direction' => 'OUTBOUND', 'ferry_sailing_id' => $this->sailingId,
            'price' => 0, 'status' => 'RESERVED', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);

        $this->postJson("/public/events/{$this->eventId}/order/{$this->orderShortId}/stripe/payment_intent?session_identifier=".self::SESSION)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ferry_sailings');
    }

    public function test_invalid_ferry_reselection_does_not_cancel_existing_payment_intent(): void
    {
        Event::fake();
        $this->app->instance(DomainEventDispatcherService::class, Mockery::mock(DomainEventDispatcherService::class)->shouldIgnoreMissing());
        Mail::fake();
        Queue::fake();
        DB::table('orders')->where('id', $this->orderId)->update([
            'first_name' => null, 'last_name' => null, 'email' => null, 'total_before_additions' => 10,
        ]);
        DB::table('order_items')->where('order_id', $this->orderId)->update(['total_gross' => 10]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 3]);
        $source = DB::table('event_ferry_sailings')->where('id', $this->sailingId)->first();
        $hiddenId = DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId, 'direction' => 'OUTBOUND', 'departs_at' => now()->addDays(1),
            'departure_pier_id' => $source->departure_pier_id, 'arrival_label' => 'Island',
            'capacity' => 10, 'staff_hold' => 0, 'price' => 10, 'is_hidden' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = [
            'order' => [
                'first_name' => 'Buyer', 'last_name' => 'Example', 'email' => 'buyer@example.test',
                'email_confirmation' => 'buyer@example.test',
            ],
            'products' => [[
                'product_id' => $this->productId, 'product_price_id' => $this->priceId,
                'first_name' => 'Buyer', 'last_name' => 'Example', 'email' => 'buyer@example.test',
                'email_confirmation' => 'buyer@example.test',
                'ferry_sailings' => ['OUTBOUND' => $this->sailingId],
            ]],
        ];
        $url = "/public/events/{$this->eventId}/order/{$this->orderShortId}?session_identifier=".self::SESSION;
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('data.total_gross', 13);

        $cancellation = Mockery::mock(FerryPaymentIntentCancellationService::class);
        $cancellation->shouldNotReceive('cancelForOrder');
        $this->app->instance(FerryPaymentIntentCancellationService::class, $cancellation);
        $payload['products'][0]['ferry_sailings']['OUTBOUND'] = $hiddenId;
        $this->putJson($url, $payload)->assertUnprocessable();
        $this->assertEquals(13, DB::table('orders')->where('id', $this->orderId)->value('total_gross'));
        $this->assertSame($this->sailingId, DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('ferry_sailing_id'));
    }

    public function test_checkout_requirements_are_scoped_and_include_pier_metadata_and_remaining_seats(): void
    {
        $response = $this->getJson(
            "/public/events/{$this->eventId}/order/{$this->orderShortId}/checkout-requirements?session_identifier=".self::SESSION,
        )->assertOk();

        $response->assertJsonPath('data.sailings.OUTBOUND.0.id', $this->sailingId)
            ->assertJsonPath('data.sailings.OUTBOUND.0.remaining_seats', 10)
            ->assertJsonPath('data.sailings.OUTBOUND.0.departure_pier.name', 'Pier')
            ->assertJsonPath('data.community_rules.settings.is_enabled', false);
    }
}

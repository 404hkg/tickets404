<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\DTO\CompleteOrderProductDataDTO;
use HiEvents\Services\Application\Handlers\Order\DTO\CreatedProductDataDTO;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryService;
use HiEvents\Services\Domain\Ferry\FerryTicketDetailsService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryCheckoutTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private int $occurrenceId;

    private int $productId;

    private int $priceId;

    private int $orderId;

    private int $attendeeId;

    private int $sailingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $this->occurrenceId = $this->insertOccurrence();
        $this->productId = $this->insertProduct(ProductType::TICKET->name);
        $this->priceId = $this->insertPrice($this->productId, null);
        $this->orderId = $this->insertOrder(OrderStatus::RESERVED->name, now()->addMinutes(15));
        $this->insertOrderItem($this->orderId, $this->productId, $this->priceId, $this->occurrenceId, 1);
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $this->attendeeId = (int) DB::table('attendees')->where('order_id', $this->orderId)->value('id');
        $this->sailingId = $this->createSailing(capacity: 3);
    }

    public function test_missing_ferry_sailings_are_rejected(): void
    {
        try {
            $this->saveRequirements([]);
            $this->fail('Expected missing sailing validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('products', $exception->errors());
        }

    }

    public function test_paid_bookings_are_snapshotted_and_resubmission_replaces_the_reservation(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5.25, 'capacity' => 1]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5.25]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);

        $bookings = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->get();
        $this->assertCount(1, $bookings);
        $this->assertEquals(5.25, $bookings->first()->price);
        $this->assertSame(5.25, app(FerryCheckoutService::class)->totalForOrder($this->orderId));
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 12]);
        $details = app(FerryTicketDetailsService::class)->forAttendee($this->eventId, $this->attendeeId);
        $this->assertSame($this->sailingId, $details[0]['sailing_id']);
        $this->assertSame(5.25, $details[0]['price']);
    }

    public function test_requirements_include_the_current_orders_seats_when_reviewing(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);

        $service = app(FerryCheckoutService::class);
        $this->assertSame(0, $service->requirements($this->eventId)['sailings']['OUTBOUND'][0]['remaining_seats']);
        $this->assertSame(1, $service->requirements($this->eventId, $this->orderId)['sailings']['OUTBOUND'][0]['remaining_seats']);
    }

    public function test_resubmission_preserves_released_bookings_when_changing_and_rebooking_a_sailing(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $otherSailing = $this->createSailing(capacity: 1);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $original = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->first();
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $this->assertSame($original->id, DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('id'));

        $this->saveRequirements(['OUTBOUND' => $otherSailing]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);

        $bookings = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->orderBy('id')->get();
        $this->assertCount(3, $bookings);
        $this->assertSame(['RELEASED', 'RELEASED', 'RESERVED'], $bookings->pluck('status')->all());
        $this->assertEquals([$this->sailingId, $otherSailing, $this->sailingId], $bookings->pluck('ferry_sailing_id')->all());
        $this->assertSame($original->id, $bookings[0]->id);
        $this->assertSame(0, app(FerryCheckoutService::class)->requirements($this->eventId)['sailings']['OUTBOUND'][0]['remaining_seats']);
    }

    public function test_resubmission_refreshes_an_unfixed_price_without_replacing_the_booking(): void
    {
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $bookingId = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('id');
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5]);

        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);

        $booking = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->sole();
        $this->assertSame($bookingId, $booking->id);
        $this->assertEquals(5, $booking->price);
    }

    public function test_only_one_active_booking_per_attendee_and_direction_is_allowed(): void
    {
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $booking = (array) DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->first();
        unset($booking['id']);
        $booking['status'] = 'CONFIRMED';

        try {
            DB::transaction(fn () => DB::table('attendee_ferry_bookings')->insert($booking));
            $this->fail('Expected the active booking uniqueness constraint');
        } catch (QueryException $exception) {
            $this->assertSame('23505', $exception->errorInfo[0]);
        }
    }

    public function test_full_sailing_is_rejected_and_offline_orders_hold_seats(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 1]);
        $this->createActiveBooking(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);

        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);
        $this->assertSame(0, $requirements['sailings']['OUTBOUND'][0]['remaining_seats']);

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
            $this->fail('Expected full sailing validation');
        } catch (ValidationException $exception) {
            $this->assertSame('The selected ferry sailing is full.', $exception->errors()['products'][0]);
        }
    }

    public function test_expired_cancelled_and_refunded_orders_release_bookings(): void
    {
        $expired = $this->createActiveBooking(OrderStatus::RESERVED->name, now()->subMinute());
        $cancelled = $this->createActiveBooking(OrderStatus::CANCELLED->name);
        $refunded = $this->createActiveBooking(OrderStatus::COMPLETED->name);
        DB::table('orders')->where('id', $refunded)->update(['refund_status' => 'REFUNDED']);

        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['capacity' => 6]);
        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);

        $this->assertSame(6, $requirements['sailings']['OUTBOUND'][0]['remaining_seats']);
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('order_id', $expired)->value('status'));
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('order_id', $cancelled)->value('status'));
        $this->assertSame('RELEASED', DB::table('attendee_ferry_bookings')->where('order_id', $refunded)->value('status'));
    }

    public function test_payment_guard_rejects_a_sailing_that_becomes_paid_after_booking(): void
    {
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId,
            'order_id' => $this->orderId,
            'attendee_id' => $this->attendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $this->sailingId,
            'price' => 0,
            'status' => 'RESERVED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5]);

        try {
            app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
            $this->fail('Expected paid sailing validation');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Ferry prices have changed. Please review your ferry selections.',
                $exception->errors()['ferry_sailings'][0],
            );
        }
    }

    public function test_offline_order_requires_review_when_sailing_price_changes(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        DB::table('orders')->where('id', $this->orderId)->update(['status' => OrderStatus::AWAITING_OFFLINE_PAYMENT->name]);
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 10]);

        $this->assertSame(5.0, app(FerryCheckoutService::class)->totalForOrder($this->orderId));
        $this->expectException(ValidationException::class);
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_manually_moved_booking_keeps_its_snapshot_without_stale_price_failure(): void
    {
        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        DB::table('orders')->where('id', $this->orderId)->update(['total_gross' => 5]);
        $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
        $targetId = $this->createSailing(capacity: 3);
        DB::table('event_ferry_sailings')->where('id', $targetId)->update(['price' => 12]);
        $bookingId = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->value('id');

        app(FerryBookingRepository::class)->move($this->eventId, $bookingId, $targetId, false);

        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
        $this->assertSame(5.0, app(FerryCheckoutService::class)->totalForOrder($this->orderId));
        DB::table('orders')->where('id', $this->orderId)->update(['email' => 'buyer@example.test']);
        $order = app(OrderRepositoryInterface::class)->loadRelation(OrderItemDomainObject::class)->findById($this->orderId);
        $this->assertSame(5.0, app(FerryCheckoutService::class)->quote($order, collect([
            new CompleteOrderProductDataDTO(product_price_id: $this->priceId, ferry_sailings: ['OUTBOUND' => $targetId]),
        ])));
        $this->saveRequirements(['OUTBOUND' => $targetId]);
        $booking = DB::table('attendee_ferry_bookings')->where('order_id', $this->orderId)->first();
        $this->assertEquals(5, $booking->price);
        $this->assertTrue(filter_var($booking->price_fixed, FILTER_VALIDATE_BOOLEAN));
    }

    public function test_group_only_rules_and_confirmation_phrase_are_required_for_group_orders(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'rules_version' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $groupRuleId = DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId,
            'title' => 'Group rule',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'is_group_only' => true,
            'is_active' => true,
            'sort_order' => 1,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $attendees = DB::table('attendees')->where('order_id', $this->orderId)->get(['short_id']);
        $created = $attendees->map(fn ($attendee) => new CreatedProductDataDTO(
            productRequestData: new CompleteOrderProductDataDTO(
                product_price_id: $this->priceId,
                ferry_sailings: ['OUTBOUND' => $this->sailingId],
            ),
            shortId: $attendee->short_id,
        ));

        try {
            DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees(
                $this->order(),
                $created,
                ['agreed_rule_ids' => [], 'confirmation_phrase' => 'I agree'],
            ));
            $this->fail('Expected missing group-only rule validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }

        $this->assertSame($groupRuleId, DB::table('event_community_rules')->where('id', $groupRuleId)->value('id'));
    }

    public function test_wrong_community_rule_confirmation_phrase_is_rejected(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'rules_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleId = DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId,
            'title' => 'Rule',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'is_group_only' => false,
            'is_active' => true,
            'sort_order' => 0,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::transaction(fn () => $this->saveRequirements(
                ['OUTBOUND' => $this->sailingId],
                ['agreed_rule_ids' => [$ruleId], 'confirmation_phrase' => 'wrong'],
            ));
            $this->fail('Expected confirmation phrase validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }
    }

    public function test_duplicate_agreed_rule_ids_are_normalized_when_saving_and_enforcing(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'I agree',
            'rules_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleId = DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId,
            'title' => 'Rule',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'is_group_only' => false,
            'is_active' => true,
            'sort_order' => 0,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->saveRequirements(
            ['OUTBOUND' => $this->sailingId],
            ['agreed_rule_ids' => [$ruleId, $ruleId], 'confirmation_phrase' => 'I agree'],
        );

        $agreement = DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->first();
        $this->assertSame([$ruleId], json_decode($agreement->agreed_rule_ids, true));
        $this->assertNull($agreement->rule_confirmation_phrases);

        DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->update([
            'agreed_rule_ids' => json_encode([$ruleId, $ruleId]),
        ]);
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_per_rule_phrases_are_saved_and_rechecked_before_payment(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId,
            'is_enabled' => true,
            'confirmation_phrase' => 'Global',
            'phrase_mode' => 'PER_RULE',
            'rules_version' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ruleId = $this->insertCommunityRule('Respect everyone');
        $checkboxId = $this->insertCommunityRule(null);
        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);
        $this->assertSame('PER_RULE', $requirements['community_rules']['settings']['phrase_mode']);
        $this->assertSame('Respect everyone', $requirements['community_rules']['rules'][0]['confirmation_phrase']);

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
                'agreed_rule_ids' => [$checkboxId],
                'rule_confirmation_phrases' => [$ruleId => 'wrong'],
            ]);
            $this->fail('Expected confirmation phrase validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }

        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
                'agreed_rule_ids' => [],
                'rule_confirmation_phrases' => [$ruleId => 'Respect everyone'],
            ]);
            $this->fail('Expected checkbox agreement validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }

        $this->saveRequirements(['OUTBOUND' => $this->sailingId], [
            'agreed_rule_ids' => [$checkboxId],
            'confirmation_phrase' => 'Ignored global phrase',
            'rule_confirmation_phrases' => [$ruleId => '  RESPECT everyone  '],
        ]);
        $agreement = DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->first();
        $this->assertSame('', $agreement->confirmation_phrase);
        $this->assertEqualsCanonicalizing([$ruleId, $checkboxId], json_decode($agreement->agreed_rule_ids, true));
        $this->assertSame(3, (int) $agreement->rules_version);
        $this->assertNotNull($agreement->accepted_at);
        $this->assertSame([$ruleId => 'RESPECT everyone'], json_decode($agreement->rule_confirmation_phrases, true));
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());

        DB::table('event_community_rules')->where('id', $ruleId)->update(['confirmation_phrase' => 'Changed']);
        try {
            app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
            $this->fail('Expected stale confirmation phrase validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('community_rules', $exception->errors());
        }
    }

    public function test_group_only_rule_is_checkbox_only_in_per_rule_mode(): void
    {
        DB::table('event_community_rule_settings')->insert([
            'event_id' => $this->eventId, 'is_enabled' => true, 'confirmation_phrase' => 'Global',
            'phrase_mode' => 'PER_RULE', 'rules_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ruleId = $this->insertCommunityRule('Ignored', true);
        $requirements = app(FerryCheckoutService::class)->requirements($this->eventId);
        $this->assertNull($requirements['community_rules']['rules'][0]['confirmation_phrase']);
        $this->insertAttendee($this->orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $created = DB::table('attendees')->where('order_id', $this->orderId)->get(['short_id'])
            ->map(fn ($attendee) => new CreatedProductDataDTO(
                productRequestData: new CompleteOrderProductDataDTO(
                    product_price_id: $this->priceId,
                    ferry_sailings: ['OUTBOUND' => $this->sailingId],
                ),
                shortId: $attendee->short_id,
            ));

        DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees(
            $this->order(), $created, ['agreed_rule_ids' => [$ruleId]],
        ));
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());

        DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->update(['agreed_rule_ids' => '[]']);
        $this->expectException(ValidationException::class);
        app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
    }

    public function test_sailing_with_an_active_booking_cannot_be_deleted(): void
    {
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId,
            'order_id' => $this->orderId,
            'attendee_id' => $this->attendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $this->sailingId,
            'price' => 0,
            'status' => 'RESERVED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            app(FerryService::class)->deleteSailing($this->eventId, $this->sailingId);
            $this->fail('Expected active booking deletion guard');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sailing_id', $exception->errors());
        }

        $this->assertNull(DB::table('event_ferry_sailings')->where('id', $this->sailingId)->value('deleted_at'));
    }

    private function saveRequirements(array $ferrySailings, ?array $communityRules = null): void
    {
        DB::transaction(fn () => app(FerryCheckoutService::class)->saveForAttendees(
            $this->order(),
            collect([new CreatedProductDataDTO(
                productRequestData: new CompleteOrderProductDataDTO(
                    product_price_id: $this->priceId,
                    ferry_sailings: $ferrySailings,
                ),
                shortId: DB::table('attendees')->where('id', $this->attendeeId)->value('short_id'),
            )]),
            $communityRules,
        ));
    }

    private function order(): OrderDomainObject
    {
        return app(OrderRepositoryInterface::class)->findById($this->orderId);
    }

    private function insertCommunityRule(?string $phrase, bool $groupOnly = false): int
    {
        return DB::table('event_community_rules')->insertGetId([
            'event_id' => $this->eventId,
            'title' => 'Rule',
            'body' => 'Be kind',
            'short_reminder' => 'Be kind',
            'confirmation_phrase' => $phrase,
            'is_group_only' => $groupOnly,
            'is_active' => true,
            'sort_order' => 0,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createSailing(int $capacity): int
    {
        $pierId = DB::table('event_ferry_piers')->insertGetId([
            'event_id' => $this->eventId,
            'name' => 'Pier',
            'colour' => '#123456',
            'symbol' => 'circle',
            'sort_order' => 0,
            'is_tbc' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('event_ferry_sailings')->insertGetId([
            'event_id' => $this->eventId,
            'direction' => 'OUTBOUND',
            'departs_at' => now()->addDays(1),
            'departure_pier_id' => $pierId,
            'arrival_label' => 'Island',
            'capacity' => $capacity,
            'staff_hold' => 0,
            'price' => 0,
            'is_hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createActiveBooking(string $status, ?\DateTimeInterface $reservedUntil = null): int
    {
        $orderId = $this->insertOrder($status, $reservedUntil ?? now()->addMinutes(15));
        DB::table('orders')->where('id', $orderId)->update([
            'payment_status' => $status === OrderStatus::COMPLETED->name ? 'PAYMENT_RECEIVED' : 'AWAITING_PAYMENT',
        ]);
        $this->insertOrderItem($orderId, $this->productId, $this->priceId, $this->occurrenceId, 1);
        $this->insertAttendee($orderId, $this->productId, $this->priceId, $this->occurrenceId);
        $attendeeId = DB::table('attendees')->where('order_id', $orderId)->value('id');
        DB::table('attendee_ferry_bookings')->insert([
            'event_id' => $this->eventId,
            'order_id' => $orderId,
            'attendee_id' => $attendeeId,
            'direction' => 'OUTBOUND',
            'ferry_sailing_id' => $this->sailingId,
            'price' => 0,
            'status' => 'RESERVED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $orderId;
    }
}

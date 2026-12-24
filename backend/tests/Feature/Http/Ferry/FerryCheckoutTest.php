<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\DTO\CompleteOrderProductDataDTO;
use HiEvents\Services\Application\Handlers\Order\DTO\CreatedProductDataDTO;
use HiEvents\Services\Domain\Ferry\FerryCheckoutService;
use HiEvents\Services\Domain\Ferry\FerryService;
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

    public function test_missing_and_paid_ferry_sailings_are_rejected(): void
    {
        try {
            $this->saveRequirements([]);
            $this->fail('Expected missing sailing validation');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('products', $exception->errors());
        }

        DB::table('event_ferry_sailings')->where('id', $this->sailingId)->update(['price' => 5]);
        try {
            $this->saveRequirements(['OUTBOUND' => $this->sailingId]);
            $this->fail('Expected paid sailing validation');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Paid ferry sailings are not supported in checkout yet',
                $exception->errors()['products'][0],
            );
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

        try {
            app(FerryCheckoutService::class)->assertCheckoutRequirementsMet($this->order());
            $this->fail('Expected paid sailing validation');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Paid ferry sailings are not supported in checkout yet',
                $exception->errors()['ferry_sailings'][0],
            );
        }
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

        DB::table('order_community_rule_agreements')->where('order_id', $this->orderId)->update([
            'agreed_rule_ids' => json_encode([$ruleId, $ruleId]),
        ]);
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

<?php

namespace Tests\Feature\Http\Ferry;

use HiEvents\DomainObjects\Status\OrderStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Support\InsertsRecurringEventRows;
use Tests\TestCase;

class FerryCheckoutPaymentGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InsertsRecurringEventRows;

    private const SESSION = 'ferry-checkout-session';

    private string $orderShortId;

    private int $sailingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->insertAccountAndOrganizer();
        $this->eventId = $this->insertEvent();
        $occurrenceId = $this->insertOccurrence();
        $productId = $this->insertProduct();
        $priceId = $this->insertPrice($productId, null);
        $orderId = $this->insertOrder(OrderStatus::RESERVED->name, now()->addMinutes(15));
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
            'offline_payment_instructions' => '<p>Pay by bank transfer</p>',
            'offline_payment_reporting_enabled' => true,
            'payment_link_expiry_hours' => 72,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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

<?php

namespace Tests\Unit\Mail\Order;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventOccurrenceDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Mail\Order\OrderSummary;
use Tests\TestCase;

class OrderSummaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.is_hi_events' => false]);
    }

    public function test_shows_the_orders_date_rather_than_the_events_first_date(): void
    {
        $html = $this->mailFor([
            $this->occurrence(2, '2026-11-12 18:00:00', 'Late show'),
        ])->render();

        $this->assertStringContainsString('Your order for Jazz Nights on November 12, 2026 at 6:00 PM was successful', $html);
        $this->assertStringContainsString('Late show', $html);
        $this->assertStringNotContainsString('October 1, 2026', $html);
    }

    public function test_an_unpaid_offline_order_links_to_payment_instructions_without_inline_details(): void
    {
        $html = $this->mailFor([], OrderStatus::AWAITING_OFFLINE_PAYMENT, orderReferenceEnabled: true)->render();

        $this->assertStringNotContainsString('Payment reference', $html);
        $this->assertStringNotContainsString('How to pay', $html);
        $this->assertStringContainsString('Your order is pending payment.', $html);
        $this->assertStringNotContainsString('Please complete payment by', $html);
        $this->assertStringContainsString('View Payment Instructions &amp; Upload Proof', $html);
    }

    public function test_an_unpaid_offline_order_is_not_called_confirmed_and_shows_the_deadline(): void
    {
        $mail = $this->mailFor([], OrderStatus::AWAITING_OFFLINE_PAYMENT, paymentDueAt: '2026-11-01 12:00:00');
        $html = $mail->render();

        $this->assertSame('Order placed: payment needed', $mail->envelope()->subject);
        $this->assertStringContainsString('Order placed: payment needed', $html);
        $this->assertStringNotContainsString('Your Order is Confirmed', $html);
        $this->assertStringContainsString('Your order is pending payment. Please complete payment by', $html);
        $this->assertStringContainsString('November 1, 2026 12:00 UTC', $html);
        $this->assertStringContainsString('Your tickets will not be valid until payment is confirmed.', $html);
        $this->assertStringContainsString('$42.50', $html);
    }

    public function test_a_paid_order_is_still_called_confirmed(): void
    {
        $mail = $this->mailFor([]);

        $this->assertStringContainsString('Your Order is Confirmed!', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringNotContainsString('Amount due', $html);
        $this->assertStringNotContainsString('Outbound ferry', $html);
        $this->assertStringNotContainsString('Community reminders', $html);
    }

    public function test_the_payment_reference_is_left_out_when_the_organizer_uses_their_own(): void
    {
        $html = $this->mailFor([], OrderStatus::AWAITING_OFFLINE_PAYMENT, orderReferenceEnabled: false)->render();

        $this->assertStringNotContainsString('How to pay', $html);
        $this->assertStringNotContainsString('Payment reference', $html);
    }

    public function test_order_summary_renders_ferry_bookings_and_community_reminders_for_attendees(): void
    {
        $attendee = (new AttendeeDomainObject)->setId(90)->setFirstName('Alice')->setLastName('Guest');
        $html = $this->mailFor(
            [],
            attendees: [$attendee],
            attendeeFerryBookings: [90 => [[
                'direction' => 'OUTBOUND',
                'departure_pier' => ['name' => 'Central Pier', 'is_tbc' => false],
                'departs_at' => '2026-11-05T10:00:00+00:00',
                'arrives_at' => null,
                'arrival_label' => 'Island',
                'boat_name' => 'Sea Star',
            ]]],
            communityRuleReminders: [['id' => 1, 'title' => 'Respect', 'short_reminder' => 'Be kind']],
        )->render();

        $this->assertStringContainsString('Alice Guest', $html);
        $this->assertStringContainsString('Central Pier', $html);
        $this->assertStringContainsString('Island', $html);
        $this->assertStringContainsString('Sea Star', $html);
        $this->assertStringContainsString('Be kind', $html);
        $this->assertStringNotContainsString('Arrival times are estimates only', $html);
    }

    public function test_order_summary_formats_free_ferry_sailings_without_showing_prices(): void
    {
        $attendee = (new AttendeeDomainObject)->setId(90)->setFirstName('Alice')->setLastName('Guest');
        $html = $this->mailFor([], attendees: [$attendee], attendeeFerryBookings: [90 => [
            [
                'direction' => 'OUTBOUND',
                'departure_pier' => ['name' => 'Central Pier', 'is_tbc' => false],
                'departs_at' => '2026-11-05T10:00:00+00:00',
                'arrives_at' => '2026-11-05T11:00:00+00:00',
                'arrival_label' => 'Island',
                'boat_name' => 'Sea Star',
                'price' => 0,
            ],
            [
                'direction' => 'RETURN',
                'departure_pier' => ['name' => 'Island Pier', 'is_tbc' => false],
                'departs_at' => '2026-11-05T16:00:00+00:00',
                'arrives_at' => '2026-11-05T17:00:00+00:00',
                'arrival_label' => 'Island',
                'boat_name' => null,
                'price' => 0,
            ],
        ]])->render();

        $this->assertStringContainsString('Outbound ferry', $html);
        $this->assertStringContainsString('Return ferry', $html);
        $this->assertStringContainsString('Departure time: Nov 5, 10:00 AM', $html);
        $this->assertStringNotContainsString('Arrival time:', $html);
        $this->assertStringNotContainsString('Arrival times are estimates only', $html);
        $this->assertStringContainsString('To: Island Pier', $html);
        $this->assertStringContainsString('Departs island: Nov 5, 4:00 PM', $html);
        $this->assertStringNotContainsString('Departing from: Island', $html);
        $this->assertStringNotContainsString('Arriving at: Island Pier', $html);
        $this->assertStringContainsString('Sea Star', $html);
        $this->assertStringNotContainsString('$0.00', $html);
        $this->assertStringNotContainsString('· ·', $html);
    }

    public function test_order_summary_shows_a_ferry_price_when_the_sailing_is_paid(): void
    {
        $attendee = (new AttendeeDomainObject)->setId(90)->setFirstName('Alice')->setLastName('Guest');
        $html = $this->mailFor([], attendees: [$attendee], attendeeFerryBookings: [90 => [[
            'direction' => 'OUTBOUND',
            'departure_pier' => ['name' => 'Central Pier', 'is_tbc' => false],
            'departs_at' => '2026-11-05T10:00:00+00:00',
            'arrives_at' => null,
            'arrival_label' => 'Island',
            'boat_name' => null,
            'price' => 8,
        ]]])->render();

        $this->assertStringContainsString('$8.00', $html);
    }

    public function test_order_summary_omits_arrival_estimates_for_multiple_attendees(): void
    {
        $attendees = [
            (new AttendeeDomainObject)->setId(90)->setFirstName('Alice')->setLastName('Guest'),
            (new AttendeeDomainObject)->setId(91)->setFirstName('Bob')->setLastName('Guest'),
        ];
        $booking = [
            'direction' => 'OUTBOUND',
            'departure_pier' => ['name' => 'Central Pier', 'is_tbc' => false],
            'departs_at' => '2026-11-05T10:00:00+00:00',
            'arrives_at' => '2026-11-05T11:00:00+00:00',
            'arrival_label' => 'Island',
            'boat_name' => null,
        ];
        $html = $this->mailFor([], attendees: $attendees, attendeeFerryBookings: [90 => [$booking], 91 => [$booking]])->render();

        $this->assertStringContainsString('Bob Guest', $html);
        $this->assertStringNotContainsString('Arrival time:', $html);
        $this->assertStringNotContainsString('Arrival times are estimates only', $html);
    }

    public function test_order_summary_renders_return_pier_without_a_blank_departure(): void
    {
        $attendee = (new AttendeeDomainObject)->setId(90)->setFirstName('Alice')->setLastName('Guest');
        $html = $this->mailFor([], attendees: [$attendee], attendeeFerryBookings: [90 => [[
            'direction' => 'RETURN',
            'departure_pier' => ['name' => 'Central Pier', 'is_tbc' => false],
            'departs_at' => '2026-11-05T10:00:00+00:00',
            'arrives_at' => null,
            'arrival_label' => null,
            'boat_name' => null,
        ]]])->render();

        $this->assertStringContainsString('To: Central Pier', $html);
        $this->assertStringContainsString('Departs island: Nov 5, 10:00 AM', $html);
        $this->assertStringNotContainsString('Departing from', $html);
        $this->assertStringNotContainsString('· ·', $html);
    }

    public function test_confirmed_order_summary_lists_add_ons_as_support_without_ticket_links(): void
    {
        $addonProduct = (new ProductDomainObject)
            ->setProductType(ProductType::TICKET->name)
            ->setType('PAID')
            ->setTitle('Fuel for the soundsystem')
            ->setIsAddonOnly(true);
        $attendees = [
            (new AttendeeDomainObject)->setId(90)->setFirstName('Alice')->setLastName('Guest'),
            (new AttendeeDomainObject)->setId(91)->setFirstName('Bob')->setLastName('Guest'),
        ];
        $html = $this->mailFor(
            [],
            attendees: $attendees,
            orderItems: [
                (new OrderItemDomainObject)
                    ->setProductType(ProductType::TICKET->name)
                    ->setProduct($addonProduct)
                    ->setQuantity(1),
            ],
        )->render();

        $this->assertStringContainsString('Thank you for your support!', $html);
        $this->assertSame(1, substr_count($html, 'Fuel for the soundsystem'));
        $this->assertStringNotContainsString('View Ticket', $html);
    }

    private function mailFor(
        array $orderOccurrences,
        OrderStatus $status = OrderStatus::COMPLETED,
        bool $orderReferenceEnabled = true,
        array $attendees = [],
        array $attendeeFerryBookings = [],
        array $communityRuleReminders = [],
        array $orderItems = [],
        ?string $paymentDueAt = null,
    ): OrderSummary {
        $attendees = collect($attendees)->each(
            fn (AttendeeDomainObject $attendee) => $attendee->setProduct(
                (new ProductDomainObject)
                    ->setProductType(ProductType::TICKET->name)
                    ->setTitle('General Admission')
            )
        );

        $event = (new EventDomainObject)
            ->setId(10)
            ->setTitle('Jazz Nights')
            ->setTimezone('UTC')
            ->setCurrency('USD')
            ->setEventOccurrences(collect([
                $this->occurrence(9, '2026-10-01 18:00:00'),
                ...$orderOccurrences,
            ]));

        $order = (new OrderDomainObject)
            ->setId(30)
            ->setEventId(10)
            ->setShortId('o_short')
            ->setPublicId('ORD-1')
            ->setTotalGross(42.50)
            ->setStatus($status->name)
            ->setPaymentDueAt($paymentDueAt)
            ->setAttendees($attendees)
            ->setOrderItems(collect([
                ...array_map(
                    fn (EventOccurrenceDomainObject $occurrence) => (new OrderItemDomainObject)->setEventOccurrence($occurrence),
                    $orderOccurrences,
                ),
                ...$orderItems,
            ]));

        return new OrderSummary(
            order: $order,
            event: $event,
            organizer: (new OrganizerDomainObject)->setName('Organizer')->setEmail('organizer@example.com'),
            eventSettings: (new EventSettingDomainObject)
                ->setSupportEmail('support@example.com')
                ->setOfflinePaymentOrderReferenceEnabled($orderReferenceEnabled),
            invoice: null,
            attendeeFerryBookings: $attendeeFerryBookings,
            communityRuleReminders: $communityRuleReminders,
        );
    }

    private function occurrence(int $id, string $start, ?string $label = null): EventOccurrenceDomainObject
    {
        return (new EventOccurrenceDomainObject)
            ->setId($id)
            ->setStartDate($start)
            ->setLabel($label);
    }
}

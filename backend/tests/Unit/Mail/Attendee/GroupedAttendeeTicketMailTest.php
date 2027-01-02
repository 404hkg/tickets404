<?php

namespace Tests\Unit\Mail\Attendee;

use DOMDocument;
use DOMXPath;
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
use HiEvents\Helper\Currency;
use HiEvents\Helper\Url;
use HiEvents\Mail\Attendee\AttendeeTicketMail;
use Illuminate\Support\Collection;
use Tests\TestCase;

class GroupedAttendeeTicketMailTest extends TestCase
{
    private EventDomainObject $event;

    private OrganizerDomainObject $organizer;

    private EventSettingDomainObject $settings;

    private OrderDomainObject $order;

    private EventOccurrenceDomainObject $firstDate;

    private EventOccurrenceDomainObject $secondDate;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.is_hi_events' => false]);

        $this->firstDate = (new EventOccurrenceDomainObject)
            ->setId(1)
            ->setStartDate('2026-11-05 18:00:00')
            ->setEndDate('2026-11-05 20:00:00');
        $this->secondDate = (new EventOccurrenceDomainObject)
            ->setId(2)
            ->setStartDate('2026-11-12 18:00:00')
            ->setEndDate('2026-11-12 20:00:00')
            ->setLabel('Late show');

        $this->organizer = (new OrganizerDomainObject)
            ->setId(1)
            ->setName('Organizer')
            ->setEmail('organizer@example.com');

        $this->settings = (new EventSettingDomainObject)
            ->setSupportEmail('support@example.com');

        $this->event = (new EventDomainObject)
            ->setId(10)
            ->setAccountId(1)
            ->setTitle('Jazz Nights')
            ->setCurrency('HKD')
            ->setTimezone('UTC')
            ->setEventOccurrences(collect([$this->firstDate, $this->secondDate]));

        $this->order = (new OrderDomainObject)
            ->setId(30)
            ->setShortId('o_short')
            ->setStatus(OrderStatus::COMPLETED->name);
    }

    public function test_complete_grouped_mail_keeps_ticket_links_without_linking_to_the_whole_order(): void
    {
        $attendees = collect([
            $this->attendee(101, 'a_first', $this->firstDate),
            $this->attendee(102, 'a_second', $this->secondDate),
        ]);

        $this->order->setAttendees($attendees);
        $html = $this->mail($attendees)->render();

        $this->assertStringContainsString('Thu, Nov 5, 2026', $html);
        $this->assertStringContainsString('Thu, Nov 12, 2026', $html);
        $this->assertStringContainsString('Late show', $html);
        $this->assertStringNotContainsString($this->orderUrl(), $html);
        $this->assertSame(2, substr_count($html, 'View Ticket'));
        $this->assertStringNotContainsString('class="button button-primary"', $html);
        $this->assertStringContainsString('/product/10/a_first', $html);
        $this->assertStringContainsString('/product/10/a_second', $html);
        $this->assertSame(2, substr_count($html, 'border: 1px solid #e5e7eb'));
        $this->assertGreaterThan(strpos($html, 'Date &amp; Time:'), strpos($html, 'View Ticket'));
        $this->assertSame(2, substr_count($html, 'General Admission'));
        $this->assertSame(2, substr_count($html, 'Sam Buyer'));
        $this->assertStringNotContainsString('Attendee:', $html);
    }

    public function test_partial_grouped_mail_never_links_to_order_and_retains_each_ticket_link(): void
    {
        $first = $this->attendee(101, 'a_first', $this->firstDate);
        $second = $this->attendee(102, 'a_second', $this->secondDate);
        $other = $this->attendee(103, 'a_other', $this->secondDate);
        $this->order->setAttendees(collect([$first, $second, $other]));

        $html = $this->mail(collect([$first, $second]))->render();

        $this->assertStringNotContainsString($this->orderUrl(), $html);
        $this->assertStringContainsString('/product/10/a_first', $html);
        $this->assertStringContainsString('/product/10/a_second', $html);
        $this->assertStringNotContainsString('/product/10/a_other', $html);
        $this->assertSame(2, substr_count($html, 'border: 1px solid #e5e7eb'));
        $this->assertStringNotContainsString('class="button button-primary"', $html);
        $this->assertStringNotContainsString('Attendee:', $html);
        $this->assertSame(2, substr_count($html, 'Sam Buyer'));
    }

    public function test_grouped_mail_does_not_expose_an_order_url(): void
    {
        $first = $this->attendee(101, 'a_first', $this->firstDate);
        $second = $this->attendee(102, 'a_second', $this->secondDate);
        $mail = $this->mail(collect([$first, $second]));

        $this->order->setAttendees(collect([$second, $first]));
        $this->assertNull($mail->content()->with['orderUrl']);
    }

    public function test_buyer_group_mail_shows_view_all_tickets_before_ticket_cards(): void
    {
        $attendees = collect([
            $this->attendee(101, 'a_first', $this->firstDate),
            $this->attendee(102, 'a_second', $this->secondDate),
        ]);
        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $attendees->first(),
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            attendees: $attendees,
            orderUrl: 'https://example.com/order',
        );
        $html = $mail->render();

        $this->assertSame(1, substr_count($html, 'View All Tickets'));
        $this->assertStringContainsString('https://example.com/order', $html);
        $this->assertStringNotContainsString('View Ticket', $html);
        $this->assertLessThan(strpos($html, 'General Admission'), strpos($html, 'View All Tickets'));
    }

    public function test_buyer_group_mail_keeps_add_ons_out_of_ticket_cards_and_lists_them_once(): void
    {
        $tickets = collect([
            $this->attendee(101, 'a_first', $this->firstDate),
            $this->attendee(102, 'a_second', $this->secondDate),
        ]);
        $addonProduct = (new ProductDomainObject)
            ->setProductType(ProductType::TICKET->name)
            ->setType('PAID')
            ->setTitle('Fuel for the soundsystem')
            ->setIsAddonOnly(true);
        $addon = $this->attendee(103, 'a_addon', $this->firstDate)->setProduct($addonProduct);
        $allAttendees = $tickets->push($addon);
        $this->order
            ->setEmail('buyer@example.com')
            ->setAttendees($allAttendees)
            ->setOrderItems(collect([
                (new OrderItemDomainObject)
                    ->setProductType(ProductType::TICKET->name)
                    ->setProduct($addonProduct)
                    ->setQuantity(1),
            ]));

        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $tickets->first(),
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            attendees: $allAttendees,
            orderUrl: 'https://example.com/order',
        );
        $html = $mail->render();
        $ics = $this->icsFor($mail);

        $this->assertSame(2, substr_count($html, 'General Admission'));
        $this->assertSame(2, substr_count($html, 'border: 1px solid #e5e7eb'));
        $this->assertSame(1, substr_count($html, 'Fuel for the soundsystem'));
        $this->assertStringContainsString('Thank you for your support!', $html);
        $this->assertStringContainsString('View All Tickets', $html);
        $this->assertStringNotContainsString('View Ticket', $html);
        $this->assertStringNotContainsString('UID:event-103', $ics);
    }

    public function test_grouped_mail_uses_plural_subject(): void
    {
        $mail = $this->mail(collect([
            $this->attendee(101, 'a_first', $this->firstDate),
            $this->attendee(102, 'a_second', $this->firstDate),
        ]));

        $this->assertSame('🎟️ Your Tickets for Jazz Nights', $mail->envelope()->subject);
    }

    public function test_single_ticket_mail_keeps_singular_subject_and_one_link(): void
    {
        $attendee = $this->attendee(101, 'a_first', $this->firstDate);
        $this->order->setAttendees(collect([
            $attendee,
            $this->attendee(102, 'a_other', $this->secondDate),
        ]));
        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $attendee,
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            occurrence: $this->firstDate,
        );

        $this->assertSame('🎟️ Your Ticket for Jazz Nights', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertSame(1, substr_count($html, '/product/10/a_first'));
        $this->assertSame(1, substr_count($html, 'View Ticket'));
        $this->assertSame(1, substr_count($html, 'class="button button-primary"'));
        $this->assertSame(1, substr_count($html, 'border: 1px solid #e5e7eb'));
        $this->assertStringNotContainsString($this->orderUrl(), $html);
        $this->assertStringNotContainsString('/product/10/a_other', $html);
        $this->assertLessThan(strpos($html, 'Date &amp; Time:'), strpos($html, 'View Ticket'));
    }

    public function test_pending_offline_payment_mail_uses_pending_confirmation_subject_and_heading(): void
    {
        $this->order->setStatus(OrderStatus::AWAITING_OFFLINE_PAYMENT->name);
        $attendees = collect([
            $this->attendee(101, 'a_first', $this->firstDate),
            $this->attendee(102, 'a_second', $this->secondDate),
        ]);
        $this->order->setAttendees($attendees);

        $mail = $this->mail($attendees);
        $html = $mail->render();

        $this->assertSame('Your order for Jazz Nights is pending confirmation', $mail->envelope()->subject);
        $this->assertStringContainsString('Your order for Jazz Nights is pending confirmation', $html);
        $this->assertStringNotContainsString('🎉', $html);
        $this->assertStringNotContainsString('You\'re going to', html_entity_decode($html, ENT_QUOTES));
    }

    public function test_confirmed_mail_keeps_celebratory_heading(): void
    {
        $attendees = collect([$this->attendee(101, 'a_first', $this->firstDate)]);
        $this->order->setAttendees($attendees);

        $html = html_entity_decode($this->mail($attendees)->render(), ENT_QUOTES);

        $this->assertStringContainsString('You\'re going to Jazz Nights! 🎉', $html);
    }

    public function test_ticket_mail_renders_ferry_booking_and_community_reminders(): void
    {
        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $this->attendee(101, 'a_first', $this->firstDate),
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            ferryBookings: [[
                'direction' => 'OUTBOUND',
                'departure_pier' => ['name' => 'Central Pier', 'symbol' => 'circle', 'colour' => '#123456', 'is_tbc' => true],
                'departs_at' => '2026-11-05T10:00:00+00:00',
                'arrives_at' => '2026-11-05T11:00:00+00:00',
                'arrival_label' => 'Island',
                'boat_name' => 'Sea Star',
                'price' => 0,
            ], [
                'direction' => 'RETURN',
                'departure_pier' => ['name' => 'Central Pier', 'symbol' => 'circle', 'colour' => '#123456', 'is_tbc' => false],
                'departs_at' => '2026-11-05T12:00:00+00:00',
                'arrives_at' => null,
                'arrival_label' => 'Island',
                'boat_name' => null,
                'price' => 12,
            ]],
            communityRuleReminders: [['id' => 1, 'title' => 'Respect', 'short_reminder' => 'Be kind']],
        );

        $html = $mail->render();

        $this->assertStringContainsString('Central Pier', $html);
        $this->assertStringContainsString('TBC', $html);
        $this->assertStringNotContainsString('Island', $html);
        $this->assertStringContainsString('Departs island', $html);
        $this->assertStringContainsString('Sea Star', $html);
        $this->assertStringNotContainsString('Arrival times are estimates only', $html);
        $this->assertStringContainsString('Be kind', $html);
        $this->assertSame(1, substr_count($html, 'border: 1px solid #e5e7eb'));
        $this->assertSame(1, substr_count($html, 'border-top: 1px solid #e5e7eb'));
        $this->assertStringNotContainsString(Currency::format(0, 'HKD'), $html);
        $this->assertStringContainsString(Currency::format(12, 'HKD'), $html);
        $this->assertLessThan(strpos($html, 'Community reminders'), strpos($html, 'Ferry sailings'));

        $document = new DOMDocument;
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $this->assertSame(1, $xpath->query('//div[contains(@style, "border: 1px solid #e5e7eb")]/div[contains(@style, "border-top: 1px solid #e5e7eb") and contains(., "Ferry sailings")]')->length);
    }

    public function test_ticket_mail_omits_empty_ferry_and_community_sections(): void
    {
        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $this->attendee(101, 'a_first', $this->firstDate),
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
        );

        $html = $mail->render();

        $this->assertStringNotContainsString('Ferry sailings', $html);
        $this->assertStringNotContainsString('Community reminders', $html);
    }

    public function test_ticket_mail_prioritizes_outbound_even_if_bookings_are_reversed(): void
    {
        $pier = ['name' => 'Central Pier', 'symbol' => 'circle', 'colour' => '#123456', 'is_tbc' => true];
        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $this->attendee(101, 'a_first', $this->firstDate),
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            ferryBookings: [
                ['direction' => 'RETURN', 'departure_pier' => $pier, 'departs_at' => '2026-11-06T12:00:00+00:00', 'arrives_at' => null, 'arrival_label' => 'Island', 'boat_name' => null],
                ['direction' => 'OUTBOUND', 'departure_pier' => $pier, 'departs_at' => '2026-11-05T10:00:00+00:00', 'arrives_at' => '2026-11-05T11:00:00+00:00', 'arrival_label' => 'Island', 'boat_name' => 'Sea Star'],
            ],
        );

        $html = $mail->render();
        $this->assertLessThan(strpos($html, 'Return ferry'), strpos($html, 'Outbound ferry'));
        $this->assertStringContainsString('Nov 5, 10:00 AM', $html);
        $this->assertStringContainsString('Nov 6, 12:00 PM', $html);
        $this->assertStringNotContainsString('Arrival time:', $html);
        $this->assertStringContainsString('Departing from: Central Pier', $html);
        $this->assertStringContainsString('To: Central Pier', $html);
        $this->assertStringContainsString('font-size: 18px;', $html);
        $this->assertStringContainsString('font-size: 13px;', $html);
        $this->assertStringNotContainsString('Arrival times are estimates only', $html);
    }

    public function test_date_only_mail_uses_event_timezone_without_time(): void
    {
        $this->event->setTimezone('America/Los_Angeles');
        $this->settings->setTicketDesignSettings(['date_display_mode' => 'DATE_ONLY']);
        $date = (new EventOccurrenceDomainObject)
            ->setId(3)
            ->setStartDate('2026-11-05 02:00:00')
            ->setEndDate('2026-11-05 04:00:00');
        $html = $this->mail(collect([$this->attendee(101, 'a_first', $date)]))->render();

        $this->assertStringContainsString('Date:</strong> Wed, Nov 4, 2026', $html);
        $this->assertStringNotContainsString('Date &amp; Time:', $html);
        $this->assertStringNotContainsString('6:00 PM', $html);
        $this->assertStringNotContainsString('8:00 PM', $html);
    }

    public function test_grouped_mail_assigns_ferry_bookings_to_each_ticket(): void
    {
        $first = $this->attendee(101, 'a_first', $this->firstDate);
        $second = $this->attendee(102, 'a_second', $this->secondDate);
        $bookings = [['direction' => 'OUTBOUND']];
        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $first,
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            attendees: collect([$first, $second]),
            ferryBookings: [101 => $bookings],
        );

        $tickets = $mail->content()->with['tickets'];

        $this->assertSame($bookings, $tickets[0]['ferryBookings']);
        $this->assertSame([], $tickets[1]['ferryBookings']);
    }

    public function test_ticket_mail_renders_return_pier_without_a_blank_departure(): void
    {
        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $this->attendee(101, 'a_first', $this->firstDate),
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            ferryBookings: [[
                'direction' => 'RETURN',
                'departure_pier' => ['name' => 'Central Pier', 'symbol' => 'circle', 'colour' => '#123456', 'is_tbc' => false],
                'departs_at' => '2026-11-05T10:00:00+00:00',
                'arrives_at' => null,
                'arrival_label' => null,
                'boat_name' => null,
            ]],
        );
        $html = $mail->render();

        $this->assertStringContainsString('To: Central Pier', $html);
        $this->assertStringNotContainsString('Departing from', $html);
        $this->assertStringNotContainsString('· ·', $html);
        $this->assertStringNotContainsString('Arrival times are estimates only', $html);
    }

    public function test_calendar_has_one_entry_per_distinct_date(): void
    {
        $mail = $this->mail(collect([
            $this->attendee(101, 'a_first', $this->firstDate),
            $this->attendee(102, 'a_second', $this->firstDate),
            $this->attendee(103, 'a_third', $this->secondDate),
        ]));

        $ics = $this->icsFor($mail);

        $this->assertSame(2, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('UID:event-101', $ics);
        $this->assertStringContainsString('UID:event-103', $ics);
        $this->assertStringNotContainsString('UID:event-102', $ics);
        $this->assertStringContainsString('20261112T180000', $ics);
    }

    private function mail(Collection $attendees): AttendeeTicketMail
    {
        return new AttendeeTicketMail(
            order: $this->order,
            attendee: $attendees->first(),
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            occurrence: $attendees->first()->getEventOccurrence(),
            attendees: $attendees,
        );
    }

    private function orderUrl(): string
    {
        return sprintf(Url::getFrontEndUrlFromConfig(Url::ORDER_SUMMARY), 10, 'o_short');
    }

    private function attendee(int $id, string $shortId, EventOccurrenceDomainObject $occurrence): AttendeeDomainObject
    {
        return (new AttendeeDomainObject)
            ->setId($id)
            ->setShortId($shortId)
            ->setFirstName('Sam')
            ->setLastName('Buyer')
            ->setEmail('buyer@example.com')
            ->setEventOccurrenceId($occurrence->getId())
            ->setEventOccurrence($occurrence)
            ->setProduct((new ProductDomainObject)
                ->setProductType(ProductType::TICKET->name)
                ->setTitle('General Admission'));
    }

    private function icsFor(AttendeeTicketMail $mail): string
    {
        $attachment = $mail->attachments()[0];

        $data = null;
        $attachment->attachWith(
            fn () => null,
            function ($resolver) use (&$data) {
                $data = $resolver();
            },
        );

        return $data;
    }
}

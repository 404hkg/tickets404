<?php

namespace Tests\Unit\Mail\Attendee;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventOccurrenceDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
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
            ->setTimezone('UTC')
            ->setEventOccurrences(collect([$this->firstDate, $this->secondDate]));

        $this->order = (new OrderDomainObject)
            ->setId(30)
            ->setShortId('o_short')
            ->setStatus(OrderStatus::COMPLETED->name);
    }

    public function test_grouped_mail_lists_every_ticket_with_its_own_date_and_link(): void
    {
        $attendees = collect([
            $this->attendee(101, 'a_first', $this->firstDate),
            $this->attendee(102, 'a_second', $this->secondDate),
        ]);

        $html = $this->mail($attendees)->render();

        $this->assertStringContainsString('Thu, Nov 5, 2026', $html);
        $this->assertStringContainsString('Thu, Nov 12, 2026', $html);
        $this->assertStringContainsString('Late show', $html);
        $this->assertStringContainsString('/product/10/a_first', $html);
        $this->assertStringContainsString('/product/10/a_second', $html);
        $this->assertSame(2, substr_count($html, 'General Admission'));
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
        $mail = new AttendeeTicketMail(
            order: $this->order,
            attendee: $attendee,
            event: $this->event,
            eventSettings: $this->settings,
            organizer: $this->organizer,
            occurrence: $this->firstDate,
        );

        $this->assertSame('🎟️ Your Ticket for Jazz Nights', $mail->envelope()->subject);
        $this->assertSame(1, substr_count($mail->render(), '/product/10/a_first'));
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
            ]],
            communityRuleReminders: [['id' => 1, 'title' => 'Respect', 'short_reminder' => 'Be kind']],
        );

        $html = $mail->render();

        $this->assertStringContainsString('Central Pier', $html);
        $this->assertStringContainsString('TBC', $html);
        $this->assertStringContainsString('Island', $html);
        $this->assertStringContainsString('Sea Star', $html);
        $this->assertStringContainsString('Be kind', $html);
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

        $this->assertStringContainsString('Arriving at: Central Pier', $html);
        $this->assertStringNotContainsString('Departing from', $html);
        $this->assertStringNotContainsString('· ·', $html);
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
            ->setProduct((new ProductDomainObject)->setTitle('General Admission'));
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

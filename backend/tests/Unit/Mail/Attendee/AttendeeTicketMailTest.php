<?php

namespace Tests\Unit\Mail\Attendee;

use Closure;
use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\Enums\ProductType;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventOccurrenceDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Mail\Attendee\AttendeeTicketMail;
use ReflectionClass;
use Tests\TestCase;

class AttendeeTicketMailTest extends TestCase
{
    public function test_attachments_render_for_a_mail_queued_by_a_previous_release(): void
    {
        $event = (new EventDomainObject)
            ->setId(1)
            ->setTitle('Test Event')
            ->setTimezone('UTC')
            ->setEventOccurrences(collect([
                (new EventOccurrenceDomainObject)
                    ->setStartDate('2026-09-01 18:00:00')
                    ->setEndDate('2026-09-01 20:00:00'),
            ]));

        $attendee = (new AttendeeDomainObject)->setId(5)->setProduct((new ProductDomainObject)->setProductType(ProductType::TICKET->name));

        $organizer = (new OrganizerDomainObject)
            ->setEmail('organizer@example.com')
            ->setName('Organizer');

        $mail = (new ReflectionClass(AttendeeTicketMail::class))->newInstanceWithoutConstructor();
        Closure::bind(function () use ($event, $attendee, $organizer): void {
            $this->event = $event;
            $this->attendee = $attendee;
            $this->organizer = $organizer;
        }, $mail, AttendeeTicketMail::class)();

        $attachments = $mail->attachments();

        $this->assertCount(1, $attachments);
    }

    public function test_content_renders_one_ticket_for_a_mail_queued_before_grouping(): void
    {
        $event = (new EventDomainObject)
            ->setId(1)
            ->setTitle('Test Event')
            ->setTimezone('UTC')
            ->setEventOccurrences(collect());

        $attendee = (new AttendeeDomainObject)->setId(5)->setShortId('a_old')->setProduct((new ProductDomainObject)->setProductType(ProductType::TICKET->name));
        $occurrence = (new EventOccurrenceDomainObject)
            ->setId(3)
            ->setStartDate('2026-09-01 18:00:00');

        $mail = (new ReflectionClass(AttendeeTicketMail::class))->newInstanceWithoutConstructor();
        Closure::bind(function () use ($event, $attendee, $occurrence): void {
            $this->event = $event;
            $this->attendee = $attendee;
            $this->occurrence = $occurrence;
            $this->order = (new OrderDomainObject)->setStatus(OrderStatus::COMPLETED->name);
            $this->organizer = new OrganizerDomainObject;
            $this->eventSettings = new EventSettingDomainObject;
            $this->renderedTemplate = null;
            $this->ferryBookings = [['direction' => 'OUTBOUND']];
        }, $mail, AttendeeTicketMail::class)();

        $tickets = $mail->content()->with['tickets'];

        $this->assertSame('🎟️ Your Ticket for Test Event', $mail->envelope()->subject);
        $this->assertCount(1, $tickets);
        $this->assertSame($attendee, $tickets[0]['attendee']);
        $this->assertSame($occurrence, $tickets[0]['occurrence']);
        $this->assertNull($mail->content()->with['orderUrl']);
        $this->assertSame([['direction' => 'OUTBOUND']], $tickets[0]['ferryBookings']);

        Closure::bind(function (): void {
            $this->ferryBookings = null;
        }, $mail, AttendeeTicketMail::class)();
        $this->assertSame([], $mail->content()->with['tickets'][0]['ferryBookings']);
    }

    public function test_content_assigns_ferry_bookings_to_grouped_tickets(): void
    {
        $event = (new EventDomainObject)
            ->setId(1)
            ->setEventOccurrences(collect());
        $product = (new ProductDomainObject)->setProductType(ProductType::TICKET->name);
        $first = (new AttendeeDomainObject)->setId(5)->setShortId('a_first')->setProduct($product);
        $second = (new AttendeeDomainObject)->setId(6)->setShortId('a_second')->setProduct($product);
        $mail = new AttendeeTicketMail(
            order: new OrderDomainObject,
            attendee: $first,
            event: $event,
            eventSettings: new EventSettingDomainObject,
            organizer: new OrganizerDomainObject,
            attendees: collect([$first, $second]),
            ferryBookings: [5 => [['direction' => 'OUTBOUND']]],
        );

        $tickets = $mail->content()->with['tickets'];

        $this->assertCount(2, $tickets);
        $this->assertSame([['direction' => 'OUTBOUND']], $tickets[0]['ferryBookings']);
        $this->assertSame([], $tickets[1]['ferryBookings']);
    }
}

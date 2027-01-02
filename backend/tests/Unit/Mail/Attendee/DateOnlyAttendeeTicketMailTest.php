<?php

namespace Tests\Unit\Mail\Attendee;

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
use Tests\TestCase;

class DateOnlyAttendeeTicketMailTest extends TestCase
{
    public function test_date_only_uses_the_event_timezone_without_time(): void
    {
        $html = $this->renderTicket('DATE_ONLY');

        $this->assertStringContainsString('Date:</strong> Fri, Nov 6, 2026', $html);
        $this->assertStringNotContainsString('Date &amp; Time:', $html);
        $this->assertStringNotContainsString('2:00 AM', $html);
        $this->assertStringNotContainsString('4:00 AM', $html);
    }

    public function test_existing_modes_keep_their_email_date_format(): void
    {
        foreach (['START_DATE_TIME', 'DATE_RANGE', 'HIDDEN'] as $mode) {
            $html = $this->renderTicket($mode);

            $this->assertStringContainsString('Date &amp; Time:', $html);
            $this->assertStringContainsString('2:00 AM', $html);
            $this->assertStringContainsString('4:00 AM', $html);
        }
    }

    private function renderTicket(string $mode): string
    {
        $occurrence = (new EventOccurrenceDomainObject)
            ->setId(1)
            ->setStartDate('2026-11-05 18:00:00')
            ->setEndDate('2026-11-05 20:00:00');
        $attendee = (new AttendeeDomainObject)
            ->setId(101)
            ->setShortId('a_first')
            ->setFirstName('Sam')
            ->setLastName('Buyer')
            ->setProduct((new ProductDomainObject)->setProductType(ProductType::TICKET->name)->setTitle('General Admission'))
            ->setEventOccurrence($occurrence);
        $event = (new EventDomainObject)
            ->setId(10)
            ->setAccountId(1)
            ->setTitle('Jazz Nights')
            ->setCurrency('HKD')
            ->setTimezone('Asia/Hong_Kong')
            ->setEventOccurrences(collect([$occurrence]));
        $settings = (new EventSettingDomainObject)
            ->setSupportEmail('support@example.com')
            ->setTicketDesignSettings(['date_display_mode' => $mode]);
        $order = (new OrderDomainObject)
            ->setId(30)
            ->setShortId('o_short')
            ->setStatus(OrderStatus::COMPLETED->name);
        $organizer = (new OrganizerDomainObject)->setId(1)->setName('Organizer')->setEmail('organizer@example.com');

        return (new AttendeeTicketMail(
            order: $order,
            attendee: $attendee,
            event: $event,
            eventSettings: $settings,
            organizer: $organizer,
            occurrence: $occurrence,
        ))->render();
    }
}

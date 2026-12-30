<?php

namespace Tests\Unit\Mail\Order;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\Mail\Order\GroupAttendeeCancelledMail;
use HiEvents\Mail\Order\GroupOrderRefundSummaryMail;
use HiEvents\Mail\Order\OrderRefunded;
use HiEvents\Values\MoneyValue;
use Tests\TestCase;

class GroupOrderRefundMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        view()->addNamespace('mail', resource_path('views/vendor/mail/html'));
    }

    public function test_attendee_cancellation_mail_only_receives_affected_attendees_for_a_mailbox(): void
    {
        $affected = $this->attendee(1, 'affected@example.com');
        $sameMailboxAffected = $this->attendee(3, ' AFFECTED@example.com ');
        $other = $this->attendee(2, 'other@example.com')->setFirstName('Private');
        $order = (new OrderDomainObject)
            ->setId(20)
            ->setPublicId('ORD-20')
            ->setAttendees(collect([$affected, $other]));

        $mail = new GroupAttendeeCancelledMail(
            order: $order,
            attendees: collect([$affected, $sameMailboxAffected]),
            event: $this->event(),
            organizer: $this->organizer(),
            eventSettings: $this->eventSettings(),
        );

        $with = $mail->content()->with;

        $this->assertSame(['attendees', 'event', 'eventSettings', 'organizer', 'orderPublicId', 'countsOnly'], array_keys($with));
        $this->assertSame([$affected, $sameMailboxAffected], $with['attendees']->all());
        $this->assertSame('ORD-20', $with['orderPublicId']);
        $this->assertSame('Cancelled: Event', $mail->envelope()->subject);

        $html = app('view')->make($mail->content()->markdown, $with)->render();
        $this->assertStringContainsString('TICKET-1', $html);
        $this->assertStringContainsString('TICKET-3', $html);
        $this->assertStringNotContainsString('Private', $html);
    }

    public function test_buyer_refund_summary_contains_affected_and_remaining_attendees(): void
    {
        $affected = $this->attendee(1, 'affected@example.com');
        $remaining = $this->attendee(2, 'remaining@example.com');
        $mail = new GroupOrderRefundSummaryMail(
            order: (new OrderDomainObject)->setId(20)->setPublicId('ORD-20'),
            event: $this->event(),
            organizer: $this->organizer(),
            eventSettings: $this->eventSettings(),
            refundAmount: MoneyValue::fromFloat(25, 'GBP'),
            affectedAttendees: collect([$affected]),
            remainingAttendees: collect([$remaining]),
        );

        $with = $mail->content()->with;

        $this->assertSame([$affected], $with['affectedAttendees']->all());
        $this->assertSame([$remaining], $with['remainingAttendees']->all());
        $this->assertSame('Refunded: Event', $mail->envelope()->subject);

        $queuedMail = unserialize(serialize($mail));
        $this->assertSame(
            [$affected->getId()],
            $queuedMail->content()->with['affectedAttendees']->map(fn (AttendeeDomainObject $attendee) => $attendee->getId())->all(),
        );
        $this->assertSame(
            [$remaining->getId()],
            $queuedMail->content()->with['remainingAttendees']->map(fn (AttendeeDomainObject $attendee) => $attendee->getId())->all(),
        );

        $html = app('view')->make($mail->content()->markdown, $with)->render();
        $this->assertStringContainsString('Attendee 1', $html);
        $this->assertStringContainsString('Attendee 2', $html);
    }

    public function test_group_with_one_identity_shows_counts_instead_of_names(): void
    {
        $mail = new GroupOrderRefundSummaryMail(
            order: (new OrderDomainObject)->setId(20)->setPublicId('ORD-20'),
            event: $this->event(),
            organizer: $this->organizer(),
            eventSettings: $this->eventSettings(),
            refundAmount: MoneyValue::fromFloat(25, 'GBP'),
            affectedAttendees: collect([$this->attendee(1, 'buyer@example.com')]),
            remainingAttendees: collect([$this->attendee(2, 'buyer@example.com')]),
            countsOnly: true,
        );

        $html = app('view')->make($mail->content()->markdown, $mail->content()->with)->render();
        $this->assertStringContainsString('Cancelled', $html);
        $this->assertStringContainsString('Active', $html);
        $this->assertStringNotContainsString('Attendee 1', $html);
        $this->assertStringNotContainsString('Attendee 2', $html);
    }

    public function test_unnamed_attendees_use_ticket_reference_in_buyer_recap(): void
    {
        $unnamed = $this->attendee(1, 'person@example.com')->setFirstName('')->setLastName('');
        $mail = new GroupOrderRefundSummaryMail(
            order: (new OrderDomainObject)->setId(20)->setPublicId('ORD-20'),
            event: $this->event(),
            organizer: $this->organizer(),
            eventSettings: $this->eventSettings(),
            refundAmount: MoneyValue::fromFloat(25, 'GBP'),
            affectedAttendees: collect([$unnamed]),
            remainingAttendees: collect(),
        );

        $html = app('view')->make($mail->content()->markdown, $mail->content()->with)->render();
        $this->assertStringContainsString('TICKET-1', $html);
    }

    public function test_single_ticket_refund_mail_renders_ticket_validity_and_survives_queue_serialization(): void
    {
        foreach ([true => 'Cancelled', false => 'Active'] as $cancelled => $status) {
            $mail = new OrderRefunded(
                order: (new OrderDomainObject)->setId(20)->setPublicId('ORD-20'),
                event: $this->event(),
                organizer: $this->organizer(),
                eventSettings: $this->eventSettings(),
                refundAmount: MoneyValue::fromFloat(25, 'GBP'),
                ticketCancelled: (bool) $cancelled,
            );
            $queuedMail = unserialize(serialize($mail));
            $html = app('view')->make($queuedMail->content()->markdown, $queuedMail->content()->with)->render();

            $this->assertStringContainsString($status, $html);
            $this->assertSame((bool) $cancelled, $queuedMail->content()->with['ticketCancelled']);
        }
    }

    public function test_legacy_refund_mail_does_not_add_ticket_validity(): void
    {
        $mail = new OrderRefunded(
            order: (new OrderDomainObject)->setId(20)->setPublicId('ORD-20'),
            event: $this->event(),
            organizer: $this->organizer(),
            eventSettings: $this->eventSettings(),
            refundAmount: MoneyValue::fromFloat(25, 'GBP'),
        );

        $this->assertNull($mail->content()->with['ticketCancelled']);
        $html = app('view')->make($mail->content()->markdown, $mail->content()->with)->render();
        $this->assertStringNotContainsString('Active', $html);
        $this->assertStringNotContainsString('Cancelled', $html);
    }

    private function attendee(int $id, string $email): AttendeeDomainObject
    {
        return (new AttendeeDomainObject)
            ->setId($id)
            ->setPublicId('TICKET-'.$id)
            ->setShortId('ticket-'.$id)
            ->setEmail($email)
            ->setFirstName('Attendee')
            ->setLastName((string) $id);
    }

    private function event(): EventDomainObject
    {
        return (new EventDomainObject)
            ->setId(10)
            ->setAccountId(1)
            ->setTitle('Event')
            ->setCurrency('GBP')
            ->setTimezone('UTC');
    }

    private function organizer(): OrganizerDomainObject
    {
        return (new OrganizerDomainObject)
            ->setId(1)
            ->setName('Organizer')
            ->setEmail('organizer@example.com');
    }

    private function eventSettings(): EventSettingDomainObject
    {
        return (new EventSettingDomainObject)
            ->setId(30)
            ->setEventId(10)
            ->setSupportEmail('support@example.com');
    }
}

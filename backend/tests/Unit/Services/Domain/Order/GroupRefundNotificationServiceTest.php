<?php

namespace Tests\Unit\Services\Domain\Order;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\Mail\Order\GroupAttendeeCancelledMail;
use HiEvents\Mail\Order\GroupOrderRefundSummaryMail;
use HiEvents\Mail\Order\OrderRefunded;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Services\Domain\Order\GroupRefundNotificationService;
use HiEvents\Values\MoneyValue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

class GroupRefundNotificationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_duplicate_email_addresses_receive_one_message_with_their_own_tickets(): void
    {
        $this->notify(collect([
            $this->attendee(1, ' Alice@example.com ', AttendeeStatus::CANCELLED),
            $this->attendee(2, 'alice@EXAMPLE.com', AttendeeStatus::CANCELLED),
            $this->attendee(3, 'bob@example.com', AttendeeStatus::CANCELLED),
        ]), [1, 2, 3]);

        Mail::assertQueued(GroupAttendeeCancelledMail::class, 2);
        Mail::assertQueued(GroupAttendeeCancelledMail::class, function (GroupAttendeeCancelledMail $mail) {
            return $mail->hasTo('Alice@example.com')
                && $mail->content()->with['attendees']->map->getId()->all() === [1, 2];
        });
        Mail::assertQueued(GroupAttendeeCancelledMail::class, function (GroupAttendeeCancelledMail $mail) {
            return $mail->hasTo('bob@example.com')
                && $mail->content()->with['attendees']->map->getId()->all() === [3];
        });
    }

    public function test_blank_attendee_email_falls_back_to_buyer_without_duplicate_notice(): void
    {
        $this->notify(collect([
            $this->attendee(1, '  ', AttendeeStatus::CANCELLED),
            $this->attendee(2, ' BUYER@example.com ', AttendeeStatus::CANCELLED),
        ]), [1, 2], ' buyer@example.com ');

        Mail::assertQueued(GroupOrderRefundSummaryMail::class, function (GroupOrderRefundSummaryMail $mail) {
            return $mail->hasTo('buyer@example.com')
                && $mail->content()->with['affectedAttendees']->map->getId()->all() === [1, 2];
        });
        Mail::assertNotQueued(GroupAttendeeCancelledMail::class);
    }

    public function test_buyer_recap_includes_affected_and_remaining_active_tickets(): void
    {
        $this->notify(collect([
            $this->attendee(1, 'alice@example.com', AttendeeStatus::CANCELLED),
            $this->attendee(2, 'bob@example.com', AttendeeStatus::ACTIVE),
            $this->attendee(3, 'old@example.com', AttendeeStatus::CANCELLED),
            $this->attendee(4, 'deleted@example.com', AttendeeStatus::ACTIVE)->setDeletedAt('2026-01-01 00:00:00'),
        ]), [1]);

        Mail::assertQueued(GroupOrderRefundSummaryMail::class, function (GroupOrderRefundSummaryMail $mail) {
            $data = $mail->content()->with;

            return $data['affectedAttendees']->map->getId()->all() === [1]
                && $data['remainingAttendees']->map->getId()->all() === [2];
        });
    }

    public function test_refund_without_ticket_cancellation_sends_only_buyer_recap(): void
    {
        $this->notify(collect([
            $this->attendee(1, 'alice@example.com', AttendeeStatus::ACTIVE),
        ]), []);

        Mail::assertNotQueued(GroupAttendeeCancelledMail::class);
        Mail::assertNotQueued(GroupOrderRefundSummaryMail::class);
        Mail::assertQueued(OrderRefunded::class, fn (OrderRefunded $mail) => $mail->content()->with['ticketCancelled'] === false);
    }

    public function test_single_cancelled_ticket_refund_indicates_ticket_is_cancelled(): void
    {
        $this->notify(collect([
            $this->attendee(1, 'buyer@example.com', AttendeeStatus::CANCELLED),
        ]), [1]);

        Mail::assertQueued(OrderRefunded::class, fn (OrderRefunded $mail) => $mail->content()->with['ticketCancelled'] === true);
        Mail::assertNotQueued(GroupAttendeeCancelledMail::class);
    }

    public function test_group_with_same_name_and_email_receives_count_only_recap(): void
    {
        $first = $this->attendee(1, ' buyer@example.com ', AttendeeStatus::CANCELLED)->setLastName('Guest');
        $second = $this->attendee(2, 'BUYER@example.com', AttendeeStatus::ACTIVE)->setLastName('Guest');
        $this->notify(collect([$first, $second]), [1]);

        Mail::assertQueued(GroupOrderRefundSummaryMail::class, function (GroupOrderRefundSummaryMail $mail) {
            $data = $mail->content()->with;

            return $data['countsOnly']
                && $data['affectedAttendees']->count() === 1
                && $data['remainingAttendees']->count() === 1;
        });
    }

    public function test_no_message_is_sent_when_both_attendee_and_buyer_addresses_are_blank(): void
    {
        $attendeeRepository = Mockery::mock(AttendeeRepositoryInterface::class);
        $attendeeRepository->shouldReceive('loadRelation')->once()->withArgs(
            fn ($relation) => $relation instanceof Relationship
                && $relation->getDomainObject() === ProductDomainObject::class
                && $relation->getName() === 'product',
        )->andReturnSelf();
        $attendeeRepository->shouldReceive('findWhere')->once()->andReturn(collect([
            $this->attendee(1, ' ', AttendeeStatus::CANCELLED),
        ]));
        $eventRepository = Mockery::mock(EventRepositoryInterface::class);
        $eventRepository->shouldNotReceive('findById');
        $order = (new OrderDomainObject)->setId(20)->setEventId(10)->setEmail('  ');

        (new GroupRefundNotificationService($attendeeRepository, $eventRepository))
            ->notify($order, [1], MoneyValue::fromFloat(10, 'GBP'));

        Mail::assertNothingOutgoing();
    }

    private function notify(Collection $attendees, array $affectedIds, ?string $buyerEmail = 'buyer@example.com'): void
    {
        $attendeeRepository = Mockery::mock(AttendeeRepositoryInterface::class);
        $attendeeRepository->shouldReceive('loadRelation')->once()->withArgs(
            fn ($relation) => $relation instanceof Relationship
                && $relation->getDomainObject() === ProductDomainObject::class
                && $relation->getName() === 'product',
        )->andReturnSelf();
        $attendeeRepository->shouldReceive('findWhere')->once()
            ->with(['order_id' => 20, 'event_id' => 10])->andReturn($attendees);

        $eventRepository = Mockery::mock(EventRepositoryInterface::class);
        $eventRepository->shouldReceive('loadRelation')->twice()->andReturnSelf();
        $eventRepository->shouldReceive('findById')->once()->with(10)->andReturn(
            (new EventDomainObject)
                ->setId(10)
                ->setTitle('Event')
                ->setOrganizer((new OrganizerDomainObject)->setId(1)->setName('Organizer'))
                ->setEventSettings((new EventSettingDomainObject)->setSupportEmail('support@example.com')),
        );

        $order = (new OrderDomainObject)
            ->setId(20)
            ->setEventId(10)
            ->setPublicId('ORD-20')
            ->setEmail($buyerEmail)
            ->setLocale('en');

        (new GroupRefundNotificationService($attendeeRepository, $eventRepository))
            ->notify($order, $affectedIds, MoneyValue::fromFloat(10, 'GBP'));
    }

    private function attendee(int $id, ?string $email, AttendeeStatus $status): AttendeeDomainObject
    {
        return (new AttendeeDomainObject)
            ->setId($id)
            ->setPublicId('TICKET-'.$id)
            ->setEmail($email)
            ->setFirstName('Attendee')
            ->setLastName((string) $id)
            ->setStatus($status->name);
    }
}

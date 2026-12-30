<?php

namespace HiEvents\Services\Domain\Order;

use HiEvents\DomainObjects\AttendeeDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\DomainObjects\ProductDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\Mail\Order\GroupAttendeeCancelledMail;
use HiEvents\Mail\Order\GroupOrderRefundSummaryMail;
use HiEvents\Mail\Order\OrderCancelled;
use HiEvents\Mail\Order\OrderRefunded;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use HiEvents\Values\MoneyValue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

class GroupRefundNotificationService
{
    public function __construct(
        private readonly AttendeeRepositoryInterface $attendees,
        private readonly EventRepositoryInterface $events,
    ) {}

    /**
     * @param  array<int, int>  $affectedAttendeeIds
     */
    public function notify(OrderDomainObject $order, array $affectedAttendeeIds, MoneyValue $amount): void
    {
        $buyerEmail = trim($order->getEmail() ?? '');
        $buyerKey = mb_strtolower($buyerEmail);
        $attendees = $this->attendees
            ->loadRelation(new Relationship(ProductDomainObject::class, name: 'product'))
            ->findWhere(['order_id' => $order->getId(), 'event_id' => $order->getEventId()])
            ->filter(fn (AttendeeDomainObject $attendee) => $attendee->getDeletedAt() === null)
            ->values();

        $affectedIds = array_fill_keys($affectedAttendeeIds, true);
        $affected = $attendees->filter(
            fn (AttendeeDomainObject $attendee) => isset($affectedIds[$attendee->getId()]),
        )->values();
        $remaining = $attendees->filter(
            fn (AttendeeDomainObject $attendee) => $attendee->getStatus() === AttendeeStatus::ACTIVE->name
                && ! isset($affectedIds[$attendee->getId()]),
        )->values();

        $recipients = [];
        foreach ($affected as $attendee) {
            $email = trim($attendee->getEmail() ?? '');
            if ($email === '') {
                $email = $buyerEmail;
            }
            $key = mb_strtolower($email);
            if ($key === '' || $key === $buyerKey) {
                continue;
            }
            if (! isset($recipients[$key])) {
                $recipients[$key] = ['email' => $email, 'locale' => $attendee->getLocale(), 'attendees' => collect()];
            }
            $recipients[$key]['attendees']->push($attendee);
        }

        if ($buyerEmail === '' && $recipients === []) {
            return;
        }

        $event = $this->events
            ->loadRelation(new Relationship(OrganizerDomainObject::class, name: 'organizer'))
            ->loadRelation(EventSettingDomainObject::class)
            ->findById($order->getEventId());

        foreach ($recipients as $recipient) {
            Mail::to($recipient['email'])->locale($recipient['locale'])->queue(new GroupAttendeeCancelledMail(
                order: $order,
                attendees: $recipient['attendees'],
                event: $event,
                organizer: $event->getOrganizer(),
                eventSettings: $event->getEventSettings(),
                countsOnly: $this->hasOneGroupIdentity($recipient['attendees'], $buyerEmail),
            ));
        }

        if ($buyerEmail !== '') {
            if ($attendees->count() === 1) {
                $mail = $amount->toFloat() > 0
                    ? new OrderRefunded($order, $event, $event->getOrganizer(), $event->getEventSettings(), $amount, $affected->isNotEmpty())
                    : new OrderCancelled($order, $event, $event->getOrganizer(), $event->getEventSettings());
                Mail::to($buyerEmail)->locale($order->getLocale())->queue($mail);

                return;
            }

            Mail::to($buyerEmail)->locale($order->getLocale())->queue(new GroupOrderRefundSummaryMail(
                order: $order,
                event: $event,
                organizer: $event->getOrganizer(),
                eventSettings: $event->getEventSettings(),
                refundAmount: $amount,
                affectedAttendees: $affected,
                remainingAttendees: $remaining,
                countsOnly: $this->hasOneGroupIdentity($affected->concat($remaining), $buyerEmail),
            ));
        }
    }

    private function hasOneGroupIdentity(Collection $attendees, string $buyerEmail): bool
    {
        if ($attendees->count() < 2) {
            return false;
        }

        $identities = $attendees->map(function (AttendeeDomainObject $attendee) use ($buyerEmail) {
            $name = mb_strtolower(trim($attendee->getFirstName().' '.$attendee->getLastName()));
            $email = trim($attendee->getEmail() ?? '');
            $email = mb_strtolower($email === '' ? $buyerEmail : $email);

            return $name === '' || $email === '' ? null : [$name, $email];
        });

        return ! $identities->contains(null) && $identities->unique()->count() === 1;
    }
}

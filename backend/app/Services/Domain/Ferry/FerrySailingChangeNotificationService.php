<?php

namespace HiEvents\Services\Domain\Ferry;

use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\Mail\Ferry\FerrySailingChangedMail;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class FerrySailingChangeNotificationService
{
    public function __construct(
        private readonly FerryBookingRepository $bookingRepository,
        private readonly EventRepositoryInterface $eventRepository,
        private readonly FerryTicketDetailsService $ticketDetails,
    ) {}

    public function queueMovedGuestAfterCommit(int $eventId, int|array $bookingIds, array $oldSailing, array $newSailing): void
    {
        DB::afterCommit(function () use ($eventId, $bookingIds, $oldSailing, $newSailing) {
            $recipients = $this->bookingRepository->notificationRecipients($eventId, bookingId: $bookingIds);
            $this->queueNotifications($eventId, $recipients, $oldSailing, $newSailing, null);
        });
    }

    public function queueAfterCommit(
        int $eventId,
        int $sailingId,
        array $oldSailing,
        array $newSailing,
        ?string $changeNote,
    ): void {
        DB::afterCommit(function () use ($eventId, $sailingId, $oldSailing, $newSailing, $changeNote) {
            $recipients = $this->bookingRepository->notificationRecipients($eventId, sailingId: $sailingId);
            $this->queueNotifications($eventId, $recipients, $oldSailing, $newSailing, $changeNote);
        });
    }

    private function queueNotifications(int $eventId, Collection $affected, array $oldSailing, array $newSailing, ?string $changeNote): void
    {
        if ($affected->isEmpty()) {
            return;
        }

        $orders = $this->bookingRepository->notificationOrderAttendees($eventId, $affected->pluck('order_id')->unique()->all())->groupBy('order_id');
        $sailings = $this->ticketDetails->forAttendees($eventId, $orders->flatten(1)->pluck('id')->all());
        $recipients = [];
        foreach ($affected as $attendee) {
            $group = $orders->get($attendee->order_id, collect());
            $buyerEmail = trim($attendee->order_email ?? '');
            $email = trim($attendee->email ?? '') ?: $buyerEmail;
            $sameEmail = $group->map(fn ($guest) => mb_strtolower(trim($guest->email ?? '') ?: $buyerEmail))->unique()->count() === 1;
            $isGroup = $group->count() > 1;

            if ($email !== '') {
                $key = mb_strtolower($email);
                $recipients[$key] ??= ['email' => $email, 'locale' => $attendee->locale ?? 'en', 'attendees' => [], 'groups' => []];
                $recipients[$key]['attendees'][$attendee->id] = $attendee->order_id;
                if ($isGroup && ($sameEmail || ($buyerEmail !== '' && $key === mb_strtolower($buyerEmail)))) {
                    $recipients[$key]['groups'][$attendee->order_id] = $buyerEmail;
                }
            }

            if ($isGroup && $buyerEmail !== '' && mb_strtolower($email) !== mb_strtolower($buyerEmail)) {
                $key = mb_strtolower($buyerEmail);
                $recipients[$key] ??= ['email' => $buyerEmail, 'locale' => $attendee->locale ?? 'en', 'attendees' => [], 'groups' => []];
                $recipients[$key]['groups'][$attendee->order_id] = $buyerEmail;
            }
        }

        if ($recipients === []) {
            return;
        }

        $event = $this->eventRepository
            ->loadRelation(new Relationship(EventSettingDomainObject::class))
            ->findById($eventId);
        $reminders = $this->ticketDetails->communityRuleReminders($eventId);
        foreach ($recipients as $recipient) {
            $personalSailings = [];
            foreach ($recipient['attendees'] as $attendeeId => $orderId) {
                if (! array_key_exists($orderId, $recipient['groups'])) {
                    array_push($personalSailings, ...($sailings[$attendeeId] ?? []));
                }
            }
            $recaps = [];
            foreach ($recipient['groups'] as $orderId => $buyerEmail) {
                $group = $orders->get($orderId);
                $sameName = $group->map(fn ($guest) => mb_strtolower(trim(trim($guest->first_name ?? '').' '.trim($guest->last_name ?? ''))))->unique()->count() === 1
                    && $group->map(fn ($guest) => mb_strtolower(trim($guest->email ?? '') ?: $buyerEmail))->unique()->count() === 1;
                $recap = [];
                foreach ($group as $guest) {
                    foreach ($sailings[$guest->id] ?? [] as $sailing) {
                        $key = $sailing['direction'].':'.$sailing['sailing_id'];
                        $recap[$key] ??= ['sailing' => $sailing, 'names' => [], 'countOnly' => $sameName];
                        $recap[$key]['names'][] = trim(trim($guest->first_name ?? '').' '.trim($guest->last_name ?? ''));
                    }
                }
                $recaps[] = array_values($recap);
            }
            Mail::to($recipient['email'])->locale($recipient['locale'])->queue(new FerrySailingChangedMail(
                event: $event,
                eventSettings: $event->getEventSettings(),
                oldSailing: $oldSailing,
                newSailing: $newSailing,
                changeNote: $changeNote,
                sailings: $personalSailings,
                reminders: $reminders,
                groupRecaps: $recaps,
            ));
        }
    }
}

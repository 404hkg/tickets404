<?php

namespace HiEvents\Services\Domain\Ferry;

use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\Mail\Ferry\FerrySailingChangedMail;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\FerryBookingRepository;
use HiEvents\Repository\Interfaces\EventRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class FerrySailingChangeNotificationService
{
    public function __construct(
        private readonly FerryBookingRepository $bookingRepository,
        private readonly EventRepositoryInterface $eventRepository,
    ) {}

    public function queueAfterCommit(
        int $eventId,
        int $sailingId,
        array $oldSailing,
        array $newSailing,
        ?string $changeNote,
    ): void {
        DB::afterCommit(function () use ($eventId, $sailingId, $oldSailing, $newSailing, $changeNote) {
            $event = $this->eventRepository
                ->loadRelation(new Relationship(EventSettingDomainObject::class))
                ->findById($eventId);

            $recipients = $this->bookingRepository->activeBookings($eventId)
                ->join('attendees', 'attendees.id', '=', 'attendee_ferry_bookings.attendee_id')
                ->where('attendee_ferry_bookings.ferry_sailing_id', $sailingId)
                ->whereNotNull('attendees.email')
                ->orderBy('attendees.id')
                ->get(['attendees.email', 'attendees.locale'])
                ->unique(fn ($recipient) => strtolower(trim($recipient->email)));

            foreach ($recipients as $recipient) {
                Mail::to($recipient->email)
                    ->locale($recipient->locale ?? 'en')
                    ->queue(new FerrySailingChangedMail(
                        event: $event,
                        eventSettings: $event->getEventSettings(),
                        oldSailing: $oldSailing,
                        newSailing: $newSailing,
                        changeNote: $changeNote,
                    ));
            }
        });
    }
}

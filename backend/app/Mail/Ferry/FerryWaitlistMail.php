<?php

namespace HiEvents\Mail\Ferry;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use HiEvents\Services\Domain\Ferry\FerryDeparture;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\DB;

class FerryWaitlistMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    public function __construct(
        private readonly string $type,
        private readonly EventDomainObject $event,
        private readonly ?EventSettingDomainObject $eventSettings,
        private readonly object $sailing,
        private readonly ?string $deadline,
        private readonly string $timezone,
        private readonly ?string $actionUrl,
        private readonly ?string $releaseUrl,
        private readonly ?string $manageUrl,
        private readonly ?string $rejoinUrl,
        private readonly ?int $position,
        private readonly ?int $heldSeats,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        $subject = match ($this->type) {
            'OFFER' => __('A ferry seat is available for :event', ['event' => $this->event->getTitle()]),
            'REMINDER' => __('Two hours left to claim your ferry seat for :event', ['event' => $this->event->getTitle()]),
            'JOINED' => __('You joined the ferry waitlist for :event', ['event' => $this->event->getTitle()]),
            'PAUSED' => __('Your ferry waitlist spot for :event has been paused', ['event' => $this->event->getTitle()]),
            'CLAIMED' => __('Your ferry sailing has been updated for :event', ['event' => $this->event->getTitle()]),
            default => __('Your ferry waitlist update for :event', ['event' => $this->event->getTitle()]),
        };

        return new Envelope(replyTo: $this->eventSettings?->getSupportEmail(), subject: $subject);
    }

    public function send($mailer): ?SentMessage
    {
        if (in_array($this->type, ['OFFER', 'REMINDER'], true)) {
            $sailing = DB::table('event_ferry_sailings')
                ->join('events', 'events.id', '=', 'event_ferry_sailings.event_id')
                ->where('event_ferry_sailings.id', $this->sailing->id)
                ->whereNull('event_ferry_sailings.deleted_at')
                ->first(['event_ferry_sailings.departs_at', 'events.timezone']);
            if ($sailing === null || FerryDeparture::hasDeparted($sailing, $sailing->timezone ?: 'UTC')) {
                return null;
            }
        }

        return parent::send($mailer);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.ferry.waitlist',
            with: [
                'type' => $this->type,
                'event' => $this->event,
                'sailing' => $this->sailing,
                'deadline' => $this->deadline,
                'timezone' => $this->timezone,
                'actionUrl' => $this->actionUrl,
                'releaseUrl' => $this->releaseUrl,
                'manageUrl' => $this->manageUrl,
                'rejoinUrl' => $this->rejoinUrl,
                'position' => $this->position,
                'heldSeats' => $this->heldSeats,
            ],
        );
    }
}

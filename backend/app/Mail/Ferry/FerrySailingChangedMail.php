<?php

namespace HiEvents\Mail\Ferry;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class FerrySailingChangedMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    private ?EventDomainObject $event = null;

    private ?EventSettingDomainObject $eventSettings = null;

    private ?array $oldSailing = null;

    private ?array $newSailing = null;

    private ?string $changeNote = null;

    private ?array $sailings = null;

    private ?array $reminders = null;

    private ?array $groupRecaps = null;

    public function __construct(
        EventDomainObject $event,
        ?EventSettingDomainObject $eventSettings,
        array $oldSailing,
        array $newSailing,
        ?string $changeNote = null,
        ?array $sailings = null,
        ?array $reminders = null,
        ?array $groupRecaps = null,
    ) {
        parent::__construct();
        $this->event = $event;
        $this->eventSettings = $eventSettings;
        $this->oldSailing = $oldSailing;
        $this->newSailing = $newSailing;
        $this->changeNote = $changeNote;
        $this->sailings = $sailings;
        $this->reminders = $reminders;
        $this->groupRecaps = $groupRecaps;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: $this->eventSettings?->getSupportEmail(),
            subject: __('Ferry sailing updated for :event', ['event' => $this->event->getTitle()]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.ferry.sailing-changed',
            with: [
                'event' => $this->event,
                'oldSailing' => $this->oldSailing,
                'newSailing' => $this->newSailing,
                'changeNote' => $this->changeNote,
                'sailings' => $this->sailings,
                'reminders' => $this->reminders,
                'groupRecaps' => $this->groupRecaps,
            ],
        );
    }
}

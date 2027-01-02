<?php

namespace HiEvents\Mail\Ferry;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ProvisionalFerrySailingMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    public function __construct(
        private readonly EventDomainObject $event,
        private readonly ?EventSettingDomainObject $eventSettings,
        private readonly string $type,
        private readonly object $sailing,
        private readonly array $updates,
        private readonly array $sailingDetails,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: $this->eventSettings?->getSupportEmail(),
            subject: match ($this->type) {
                'CONFIRMED' => __('Your provisional ferry sailing is confirmed for :event', ['event' => $this->event->getTitle()]),
                'REFUND_SUBMITTED' => __(':event - Ticket cancellation and refund due to ferry cancellation', ['event' => $this->event->getTitle()]),
                default => __('A provisional ferry sailing will not run for :event', ['event' => $this->event->getTitle()]),
            },
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.ferry.provisional-sailing', with: [
            'event' => $this->event,
            'type' => $this->type,
            'sailing' => $this->sailing,
            'updates' => $this->updates,
            'sailingDetails' => $this->sailingDetails,
        ]);
    }
}

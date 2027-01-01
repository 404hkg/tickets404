<?php

namespace HiEvents\Mail\Ferry;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class FerryGuestDetailsReminderMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    public function __construct(
        private readonly EventDomainObject $event,
        private readonly string $orderUrl,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: $this->event->getEventSettings()?->getSupportEmail(),
            subject: __('Add your guests’ email addresses for :event', ['event' => $this->event->getTitle()]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.ferry.guest-details-reminder', with: [
            'event' => $this->event,
            'orderUrl' => $this->orderUrl,
        ]);
    }
}

<?php

namespace HiEvents\Mail\Order;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

class GroupAttendeeCancelledMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    private readonly string $orderPublicId;

    private ?bool $countsOnly = null;

    public function __construct(
        OrderDomainObject $order,
        private readonly Collection $attendees,
        private readonly EventDomainObject $event,
        private readonly OrganizerDomainObject $organizer,
        private readonly EventSettingDomainObject $eventSettings,
        ?bool $countsOnly = null,
    ) {
        parent::__construct();
        $this->orderPublicId = $order->getPublicId();
        $this->countsOnly = $countsOnly;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: $this->eventSettings->getSupportEmail(),
            subject: __('Cancelled').': '.$this->event->getTitle(),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.orders.group-attendee-cancelled',
            with: [
                'attendees' => $this->attendees,
                'event' => $this->event,
                'eventSettings' => $this->eventSettings,
                'organizer' => $this->organizer,
                'orderPublicId' => $this->orderPublicId,
                'countsOnly' => $this->countsOnly ?? false,
            ]
        );
    }
}

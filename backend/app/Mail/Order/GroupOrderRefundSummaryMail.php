<?php

namespace HiEvents\Mail\Order;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrganizerDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use HiEvents\Values\MoneyValue;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

class GroupOrderRefundSummaryMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    private ?bool $countsOnly = null;

    public function __construct(
        private readonly OrderDomainObject $order,
        private readonly EventDomainObject $event,
        private readonly OrganizerDomainObject $organizer,
        private readonly EventSettingDomainObject $eventSettings,
        private readonly MoneyValue $refundAmount,
        private readonly Collection $affectedAttendees,
        private readonly Collection $remainingAttendees,
        ?bool $countsOnly = null,
    ) {
        parent::__construct();
        $this->countsOnly = $countsOnly;
    }

    public function envelope(): Envelope
    {
        $status = $this->refundAmount->toFloat() > 0 ? __('Refunded') : __('Cancelled');

        return new Envelope(
            replyTo: $this->eventSettings->getSupportEmail(),
            subject: $status.': '.$this->event->getTitle(),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.orders.group-refund-summary',
            with: [
                'order' => $this->order,
                'event' => $this->event,
                'organizer' => $this->organizer,
                'eventSettings' => $this->eventSettings,
                'refundAmount' => $this->refundAmount,
                'affectedAttendees' => $this->affectedAttendees,
                'remainingAttendees' => $this->remainingAttendees,
                'countsOnly' => $this->countsOnly ?? false,
            ]
        );
    }
}

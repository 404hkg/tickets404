<?php

namespace HiEvents\Mail\Order;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PaymentProofReceivedMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    public function __construct(
        private readonly OrderDomainObject $order,
        private readonly EventDomainObject $event,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Payment proof received for :event', ['event' => $this->event->getTitle()]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.orders.payment-proof-received', with: [
            'event' => $this->event,
            'order' => $this->order,
        ]);
    }
}

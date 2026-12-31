<?php

namespace HiEvents\Mail\Order;

use Carbon\Carbon;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PaymentProofReminderMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    public function __construct(
        private readonly OrderDomainObject $order,
        private readonly EventDomainObject $event,
        private readonly string $uploadUrl,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Two hours left to submit payment proof'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.orders.payment-proof-reminder', with: [
            'order' => $this->order,
            'event' => $this->event,
            'uploadUrl' => $this->uploadUrl,
            'dueAt' => Carbon::parse($this->order->getPaymentDueAt())
                ->setTimezone($this->event->getTimezone())
                ->format('F j, Y H:i T'),
        ]);
    }
}

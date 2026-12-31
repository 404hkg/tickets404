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

class PaymentProofRejectedMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    public function __construct(
        private readonly OrderDomainObject $order,
        private readonly EventDomainObject $event,
        private readonly ?string $reason,
        private readonly string $uploadUrl,
    ) {
        parent::__construct();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Your payment proof did not go through'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.orders.payment-proof-rejected', with: [
            'order' => $this->order,
            'event' => $this->event,
            'reason' => $this->reason,
            'uploadUrl' => $this->uploadUrl,
            'dueAt' => Carbon::parse($this->order->getPaymentDueAt())
                ->setTimezone($this->event->getTimezone())
                ->format('F j, Y H:i T'),
        ]);
    }

    public function withheldEventContentReplacement(): BaseMail
    {
        return new static($this->order, $this->event, null, $this->uploadUrl);
    }
}

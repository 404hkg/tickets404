<?php

namespace HiEvents\Mail\Ferry;

use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\Mail\BaseMail;
use HiEvents\Mail\Concerns\ContainsEventContent;
use HiEvents\Mail\Concerns\ProvidesEventContent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ProvisionalManualRefundAlertMail extends BaseMail implements ContainsEventContent
{
    use ProvidesEventContent;

    public ?string $buyerName = null;

    public ?string $buyerEmail = null;

    public ?string $orderNumber = null;

    public ?string $orderUrl = null;

    public function __construct(
        private readonly EventDomainObject $event,
        private readonly ?EventSettingDomainObject $eventSettings,
        private readonly string $amount,
        private readonly string $currency,
        ?string $buyerName = null,
        ?string $buyerEmail = null,
        ?string $orderNumber = null,
        ?string $orderUrl = null,
    ) {
        parent::__construct();
        $this->buyerName = $buyerName;
        $this->buyerEmail = $buyerEmail;
        $this->orderNumber = $orderNumber;
        $this->orderUrl = $orderUrl;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: $this->eventSettings?->getSupportEmail(),
            subject: __('Manual ferry refund payout required for :event', ['event' => $this->event->getTitle()]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.ferry.provisional-manual-refund', with: [
            'event' => $this->event,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'buyerName' => $this->buyerName,
            'buyerEmail' => $this->buyerEmail,
            'orderNumber' => $this->orderNumber,
            'orderUrl' => $this->orderUrl,
        ]);
    }
}

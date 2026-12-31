{{ __('A ticket holder requested a refund for a cancelled provisional ferry sailing at :event.', ['event' => $event->getTitle()]) }}

{{ __('Please arrange the manual payout of :currency :amount.', ['currency' => $currency, 'amount' => $amount]) }}

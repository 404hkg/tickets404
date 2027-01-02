{{ __('A ticket holder requested a refund for a cancelled provisional ferry sailing at :event.', ['event' => $event->getTitle()]) }}

{{ __('Buyer: :name', ['name' => $buyerName]) }}
{{ __('Email: :email', ['email' => $buyerEmail]) }}
{{ __('Order: :order', ['order' => $orderNumber]) }} — [{{ __('View order') }}]({{ $orderUrl }})

{{ __('Please arrange the manual payout of :currency :amount.', ['currency' => $currency, 'amount' => $amount]) }}

@component('mail::message')
# {{ __('Payment proof received') }}

{{ __('We received your payment proof for order :order at :event. The organizer will review it; your order is not yet confirmed.', ['order' => $order->getPublicId(), 'event' => $event->getTitle()]) }}

@if ($order->getPaymentDueAt())
{{ __('Please complete payment by :deadline. Tickets and ferry seats will be released if payment is not confirmed by then.', ['deadline' => \Carbon\Carbon::parse($order->getPaymentDueAt())->setTimezone($event->getTimezone())->format('F j, Y H:i T')]) }}
@endif

{{ __('Thanks') }},
{{ $event->getTitle() }}
@endcomponent

@component('mail::message')
# {{ __('Your payment hold expired') }}

{{ __('We did not receive payment before the deadline for order :order at :event. The order was cancelled and its tickets and ferry seats have been released.', ['order' => $order->getPublicId(), 'event' => $event->getTitle()]) }}

{{ __('If you still want tickets, please place a new order.') }}

{{ __('Thanks') }},
{{ $event->getTitle() }}
@endcomponent

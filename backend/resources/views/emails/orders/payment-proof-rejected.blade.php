@component('mail::message')
# {{ __('Your payment proof did not go through') }}

{{ __('The organizer could not approve the payment proof for order :order at :event.', ['order' => $order->getPublicId(), 'event' => $event->getTitle()]) }}

@if ($reason)
{{ __('Organizer reason: :reason', ['reason' => $reason]) }}
@endif

{{ __('Please upload new payment proof by **:deadline**. Your tickets and ferry seats will be released if valid proof is not received by then.', ['deadline' => $dueAt]) }}

@component('mail::button', ['url' => $uploadUrl])
{{ __('Upload new payment proof') }}
@endcomponent

{{ __('Thanks') }},
{{ $event->getTitle() }}
@endcomponent

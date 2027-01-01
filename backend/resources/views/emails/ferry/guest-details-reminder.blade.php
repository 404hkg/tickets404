@component('mail::message')
# {{ __('Don\'t let your friends miss the boat') }}

{{ __('Some guests on your order for :event don\'t have their own email address yet. Add it before the ferry change cutoff so they receive their own ticket and any last-minute sailing updates.', ['event' => $event->getTitle()]) }}

@component('mail::button', ['url' => $orderUrl])
{{ __('Manage order') }}
@endcomponent

{{ __('Thanks') }},
{{ $event->getTitle() }}
@endcomponent

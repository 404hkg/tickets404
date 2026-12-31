@component('mail::message')
# {{ __('Two hours left to submit payment proof') }}

{{ __('Please upload valid payment proof for order :order by **:deadline**. Your tickets and ferry seats will be released if payment is not confirmed by then.', ['order' => $order->getPublicId(), 'deadline' => $dueAt]) }}

@component('mail::button', ['url' => $uploadUrl])
{{ __('Upload payment proof') }}
@endcomponent

{{ __('Thanks') }},
{{ $event->getTitle() }}
@endcomponent

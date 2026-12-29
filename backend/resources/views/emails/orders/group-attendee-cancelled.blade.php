<x-mail::message>
# {{ __('Cancelled') }}

{{ __('Event Details') }}

**{{ __('Event Name:') }}** {{ $event->getTitle() }}<br>
**{{ __('Order Number:') }}** {{ $orderPublicId }}<br>
@if($countsOnly)
**{{ __('Cancelled') }}:** {{ $attendees->count() }}
@else
@foreach($attendees as $attendee)
**{{ __('Ticket Reference') }}:** {{ $attendee->getPublicId() }}<br>
@endforeach
@endif

{{ __('If you have any questions or need assistance, please respond to this email.') }}

{{ __('Thank you') }},<br>
{{ $organizer->getName() ?: config('app.name') }}

{!! $eventSettings->getGetEmailFooterHtml() !!}
</x-mail::message>

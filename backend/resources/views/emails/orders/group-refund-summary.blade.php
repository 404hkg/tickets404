<x-mail::message>
@if($refundAmount->toFloat() > 0)
# {{ __('Refunded') }}

{{ __('You have received a refund of :refundAmount for the following event: :eventTitle.', ['refundAmount' => $refundAmount, 'eventTitle' => $event->getTitle()]) }}
@else
# {{ __('Cancelled') }}
@endif

**{{ __('Order Number:') }}** {{ $order->getPublicId() }}

@if($affectedAttendees->isNotEmpty())
@if($countsOnly)
**{{ __('Cancelled') }}:** {{ $affectedAttendees->count() }}
@else
## {{ __('Cancelled') }}
@foreach($affectedAttendees as $attendee)
- {{ trim($attendee->getFirstName().' '.$attendee->getLastName()) ?: $attendee->getPublicId() }}@if($attendee->getProduct()?->getTitle()) — {{ $attendee->getProduct()->getTitle() }}@endif
@endforeach
@endif
@endif

@if($remainingAttendees->isNotEmpty())
@if($countsOnly)
**{{ __('Active') }}:** {{ $remainingAttendees->count() }}
@else
## {{ __('Active') }}
@foreach($remainingAttendees as $attendee)
- {{ trim($attendee->getFirstName().' '.$attendee->getLastName()) ?: $attendee->getPublicId() }}@if($attendee->getProduct()?->getTitle()) — {{ $attendee->getProduct()->getTitle() }}@endif
@endforeach
@endif
@endif

{{ __('If you have any questions or need assistance, please respond to this email.') }}

{{ __('Thank you') }},<br>
{{ $organizer->getName() ?: config('app.name') }}

{!! $eventSettings->getGetEmailFooterHtml() !!}
</x-mail::message>

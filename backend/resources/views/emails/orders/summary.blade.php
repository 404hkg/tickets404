@php use Carbon\Carbon; use HiEvents\Helper\Currency; use HiEvents\Helper\DateHelper; @endphp
@php /** @var \HiEvents\DomainObjects\OrderDomainObject $order */ @endphp
@php /** @var \HiEvents\DomainObjects\EventDomainObject $event */ @endphp
@php /** @var \HiEvents\DomainObjects\OrganizerDomainObject $organizer */ @endphp
@php /** @var \HiEvents\DomainObjects\EventSettingDomainObject $eventSettings */ @endphp
@php /** @var \HiEvents\DomainObjects\EventOccurrenceDomainObject|null $occurrence */ @endphp
@php /** @var string $orderUrl */ @endphp
@php /** @var \HiEvents\Services\Domain\Lineup\DTO\EmailLineupHighlightsDTO|null $lineup */ @endphp
@php /** @var array<int, array{attendee: \HiEvents\DomainObjects\AttendeeDomainObject, ferryBookings: array}> $attendees */ @endphp
@php /** @var array<int, array{id: int, title: string, short_reminder: string}> $communityRuleReminders */ @endphp

@php /** @see \HiEvents\Mail\Order\OrderSummary */ @endphp

@php
    $displayStart = $occurrence?->getStartDate() ?? $event->getStartDate();
    $displayDate = (new Carbon(DateHelper::convertFromUTC($displayStart, $event->getTimezone())))->format('F j, Y');
    $displayTime = (new Carbon(DateHelper::convertFromUTC($displayStart, $event->getTimezone())))->format('g:i A');
@endphp

<x-mail::message>
@if($order->isOrderAwaitingOfflinePayment())
# {{ __('Order placed: payment needed') }}
@else
# {{ __('Your Order is Confirmed! ') }} 🎉
@endif

@if($order->isOrderAwaitingOfflinePayment() === false)

<p>
{{ __('Congratulations! Your order for :eventTitle on :eventDate at :eventTime was successful. Please find your order details below.', ['eventTitle' => $event->getTitle(), 'eventDate' => $displayDate, 'eventTime' => $displayTime]) }}
</p>

@else

<div>
<p>
{{ __('Your order is pending payment. Tickets have been issued but will not be valid until payment is received.') }}
</p>
@if($order->getPaymentDueAt())
<p>
{{ __('Please complete payment by') }} <strong>{{ (new Carbon($order->getPaymentDueAt()))->setTimezone($event->getTimezone())->format('F j, Y H:i T') }}</strong>.
{{ __('Your tickets and ferry seats will be released automatically if payment is not received in time.') }}
</p>
@endif

<div style="border-radius: 4px; background-color: #d7e8f8; color: #204e84; margin-bottom: 1.5rem; padding: 1rem;">
<h2>{{ __('How to pay') }}</h2>
<p>
{{ __('Amount due') }}: <b>{{ Currency::format($order->getTotalGross(), $event->getCurrency()) }}</b><br>
@if($eventSettings->getOfflinePaymentOrderReferenceEnabled())
{{ __('Payment reference') }}: <b>{{ $order->getPublicId() }}</b><br>
{{ __('Include this reference with your payment so the organizer can match it to your order.') }}
@endif
</p>
{!! $eventSettings->getOfflinePaymentInstructions() !!}
@if($eventSettings->getOfflinePaymentHelpNote())
<p>{{ $eventSettings->getOfflinePaymentHelpNote() }}</p>
@endif
</div>
</div>

@endif

<p>

## {{ __('Event Details') }}
**{{ __('Event Name:') }}** {{ $event->getTitle() }}
    <br>
**{{ __('Date & Time:') }}** {{ __(':date at :time', ['date' => $displayDate, 'time' => $displayTime]) }}
@if($occurrence?->getLabel())
    <br>
**{{ __('Session:') }}** {{ $occurrence->getLabel() }}
@endif

</p>

@include('emails.partials.lineup-highlights', ['lineup' => $lineup])

@if($attendees !== [])
@foreach($attendees as $attendeeTicket)
@if($attendeeTicket['ferryBookings'] !== [])
<div style="border: 1px solid #e5e7eb; border-radius: 6px; padding: 16px; margin: 16px 0; line-height: 1.6;">
<strong>{{ trim($attendeeTicket['attendee']->getFirstName().' '.$attendeeTicket['attendee']->getLastName()) }}</strong>
@foreach($attendeeTicket['ferryBookings'] as $booking)
<div style="margin-top: 8px; padding: 10px; border-left: 3px solid #4b5563;">
<strong>{{ $booking['direction'] === 'OUTBOUND' ? __('Outbound ferry') : __('Return ferry') }}</strong><br>
<strong>{{ __('Departure time') }}: {{ Carbon::parse($booking['departs_at'])->setTimezone($event->getTimezone())->format('M j, g:i A') }}</strong><br>
@if($booking['direction'] === 'RETURN' && filled($booking['arrival_label']))
{{ __('Departing from') }}: {{ $booking['arrival_label'] }}<br>
@endif
<strong>{{ $booking['direction'] === 'OUTBOUND' ? __('Departing from') : __('Arriving at') }}: {{ $booking['departure_pier']['name'] }}</strong>@if($booking['departure_pier']['is_tbc']) ({{ __('TBC') }})@endif<br>
@if($booking['direction'] === 'OUTBOUND' && filled($booking['arrival_label']))
{{ __('Arriving at') }}: {{ $booking['arrival_label'] }}<br>
@endif
@if($booking['arrives_at'])
{{ __('Arrival time') }}: {{ Carbon::parse($booking['arrives_at'])->setTimezone($event->getTimezone())->format('g:i A') }}<br>
@endif
@if($booking['boat_name'])
{{ $booking['boat_name'] }}<br>
@endif
@if(isset($booking['price']) && (float) $booking['price'] > 0)
{{ Currency::format($booking['price'], $event->getCurrency()) }}<br>
@endif
</div>
@endforeach
</div>
@endif
@endforeach
@if(collect($attendees)->contains(fn ($attendeeTicket) => collect($attendeeTicket['ferryBookings'])->contains(fn ($booking) => !empty($booking['arrives_at']))))
<p>{{ __('Arrival times are estimates only and depend on boarding progress and sea conditions.') }}</p>
@endif
@endif

@if($communityRuleReminders !== [])
<p>
<strong>{{ __('Community reminders') }}</strong><br>
@foreach($communityRuleReminders as $rule)
• {{ $rule['short_reminder'] }}<br>
@endforeach
</p>
@endif

@if($eventSettings->getPostCheckoutMessage() && $order->isOrderCompleted())
<p>

## {{ __('Additional Information') }}

{!! $eventSettings->getPostCheckoutMessage() !!}

</p>
@endif

## {{ __('Order Summary') }}
- **{{ __('Order Number:') }}** {{ $order->getPublicId() }}
- **{{ __('Total Amount:') }}** {{ Currency::format($order->getTotalGross(), $event->getCurrency()) }}
@if($order->getSeatLabels())
- **{{ __('Seats:') }}** {{ implode(', ', $order->getSeatLabels()) }}
@endif

<x-mail::button :url="$orderUrl">
    {{ __('View Order Summary & Tickets') }}
</x-mail::button>

{{ __('If you have any questions or need assistance, please contact') }} <a href="mailto:{{ $organizer->getEmail() }}">{{ $organizer->getEmail() }}</a>.

{{ __('Best regards,') }}<br>
{{ $organizer->getName() ?: config('app.name') }}
</x-mail::message>

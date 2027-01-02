@php use Carbon\Carbon; use HiEvents\Helper\Currency; use HiEvents\Helper\DateHelper; @endphp
@php /** @var \HiEvents\DomainObjects\EventDomainObject $event */ @endphp
@php /** @var \HiEvents\DomainObjects\EventSettingDomainObject $eventSettings */ @endphp
@php /** @var \HiEvents\DomainObjects\OrganizerDomainObject $organizer */ @endphp
@php /** @var \HiEvents\DomainObjects\OrderDomainObject $order */ @endphp
@php /** @var array<int, array{attendee: \HiEvents\DomainObjects\AttendeeDomainObject, occurrence: ?\HiEvents\DomainObjects\EventOccurrenceDomainObject, startDate: ?string, endDate: ?string, venueName: ?string, addressString: ?string, ticketUrl: string}> $tickets */ @endphp
@php /** @var \HiEvents\Services\Domain\Lineup\DTO\EmailLineupHighlightsDTO|null $lineup */ @endphp
@php /** @var array<int, array{id: int, title: string, short_reminder: string}> $communityRuleReminders */ @endphp
@php /** @see \HiEvents\Mail\Attendee\AttendeeTicketMail */ @endphp

@php
    $tz = $event->getTimezone();

    $formatDateTime = static fn(?string $utc) => $utc
        ? (new Carbon(DateHelper::convertFromUTC($utc, $tz)))->format('D, M j, Y · g:i A')
        : null;
    $formatTime = static fn(?string $utc) => $utc
        ? (new Carbon(DateHelper::convertFromUTC($utc, $tz)))->format('g:i A')
        : null;
    $designSettings = $eventSettings->getTicketDesignSettings();
    $designSettings = is_string($designSettings) ? json_decode($designSettings, true) : $designSettings;
    $dateOnly = ($designSettings['date_display_mode'] ?? null) === 'DATE_ONLY';
@endphp

<x-mail::message>
@if($order->isOrderAwaitingOfflinePayment())
# {{ __('Your order for :event is pending confirmation', ['event' => $event->getTitle()]) }}
@else
# {{ __('You\'re going to') }} {{ $event->getTitle() }}! 🎉
@endif

@if($order->isOrderAwaitingOfflinePayment())
<div style="border-radius: 4px; background-color: #f8d7da; color: #842029; margin-bottom: 1.5rem; padding: 1rem;">
<p>
{{ __('ℹ️ Your order is pending payment. Tickets have been issued but will not be valid until payment is received.') }}
</p>
</div>
@endif

{{ __('Please find your ticket details below.') }}

@if(count($tickets) > 1 && $orderUrl)
<x-mail::button :url="$orderUrl">
{{ __('View All Tickets') }}
</x-mail::button>
@elseif(count($tickets) === 1)
<x-mail::button :url="$orderUrl ?? $tickets[0]['ticketUrl']">
{{ __('View Ticket') }}
</x-mail::button>
@endif

@foreach($tickets as $ticket)
@php
    $attendee = $ticket['attendee'];
    $occurrence = $ticket['occurrence'];
    $venueName = $ticket['venueName'];
    $addressString = $ticket['addressString'];
    $displayStart = $ticket['startDate'];
    $displayEnd = $ticket['endDate'];

    $startFormatted = $dateOnly && $displayStart
        ? (new Carbon(DateHelper::convertFromUTC($displayStart, $tz)))->format('D, M j, Y')
        : $formatDateTime($displayStart);
    $endFormatted = null;
    if (!$dateOnly && $displayStart && $displayEnd) {
        $sameDay = substr($displayStart, 0, 10) === substr($displayEnd, 0, 10);
        $endFormatted = $sameDay ? $formatTime($displayEnd) : $formatDateTime($displayEnd);
    }

    $productTitle = $attendee->getProduct()?->getTitle();
    $ferryBookings = $ticket['ferryBookings'];
@endphp
<div style="border: 1px solid #e5e7eb; border-radius: 6px; padding: 16px; margin: 16px 0; line-height: 1.6;">
@if(count($tickets) > 1)
<strong>{{ trim($attendee->getFirstName() . ' ' . $attendee->getLastName()) }}</strong><br>
@endif
@if($startFormatted)
<strong>@if($dateOnly){{ __('Date') }}:@else{{ __('Date & Time:') }}@endif</strong> {{ $startFormatted }}@if($endFormatted) – {{ $endFormatted }}@endif<br>
@if($occurrence?->getLabel())
<strong>{{ __('Session:') }}</strong> {{ $occurrence->getLabel() }}<br>
@endif
@endif
@if($venueName || $addressString)
<strong>{{ __('Location:') }}</strong> {{ trim(($venueName ? $venueName . ($addressString ? ', ' : '') : '') . ($addressString ?? '')) }}<br>
@endif
@if($productTitle)
<strong>{{ __('Ticket:') }}</strong> {{ $productTitle }}<br>
@endif
@if($attendee->getSeatLabel())
<strong>{{ __('Seat:') }}</strong> {{ $attendee->getSeatLabel() }}<br>
@endif
@if(count($tickets) === 1)
<strong>{{ __('Attendee:') }}</strong> {{ trim($attendee->getFirstName() . ' ' . $attendee->getLastName()) }}
@endif
@if(count($tickets) > 1 && !$orderUrl)
<br><a href="{{ $ticket['ticketUrl'] }}">{{ __('View Ticket') }}</a>
@endif

@if($ferryBookings !== [])
<div style="border-top: 1px solid #e5e7eb; margin-top: 12px; padding-top: 12px;">
<strong>{{ __('Ferry sailings') }}</strong><br>
@foreach(collect($ferryBookings)->sortBy(fn ($booking) => $booking['direction'] === 'RETURN' ? 1 : 0) as $booking)
<div style="{{ $booking['direction'] === 'OUTBOUND' ? 'margin-top: 8px; padding: 10px; border-left: 3px solid #4b5563;' : 'margin-top: 8px; padding: 8px 10px; border-left: 1px solid #d1d5db; color: #6b7280; font-size: 13px;' }}">
<strong>{{ $booking['direction'] === 'OUTBOUND' ? __('Outbound ferry') : __('Return ferry') }}</strong><br>
@if($booking['direction'] === 'OUTBOUND')
<strong style="color: {{ $booking['departure_pier']['colour'] }}">{{ __('Departing from') }}: {{ $booking['departure_pier']['name'] }} {{ ['circle' => '●', 'triangle' => '▲', 'square' => '■', 'diamond' => '◆', 'star' => '★'][$booking['departure_pier']['symbol']] ?? '' }}</strong>@if($booking['departure_pier']['is_tbc']) ({{ __('TBC') }})@endif<br>
<strong style="font-size: 18px;">{{ __('Departure time') }}: {{ Carbon::parse($booking['departs_at'])->setTimezone($tz)->format('M j, g:i A') }}</strong>
@else
<strong>{{ __('Departs island') }}: {{ Carbon::parse($booking['departs_at'])->setTimezone($tz)->format('M j, g:i A') }}</strong><br>
<strong style="color: {{ $booking['departure_pier']['colour'] }}">{{ __('To') }}: {{ $booking['departure_pier']['name'] }} {{ ['circle' => '●', 'triangle' => '▲', 'square' => '■', 'diamond' => '◆', 'star' => '★'][$booking['departure_pier']['symbol']] ?? '' }}</strong>@if($booking['departure_pier']['is_tbc']) ({{ __('TBC') }})@endif
@endif
@if($booking['boat_name'])<br>{{ $booking['boat_name'] }}@endif<br>
@if(isset($booking['price']) && (float) $booking['price'] > 0)
{{ Currency::format($booking['price'], $event->getCurrency()) }}<br>
@endif
@foreach([$booking['departure_pier']['short_description'] ?? null, $booking['description'] ?? null] as $ferryNote)
@if($ferryNote)
@php $ferryNoteParts = preg_split('/(https?:\/\/[^\s<]+)/i', $ferryNote, -1, PREG_SPLIT_DELIM_CAPTURE); @endphp
<span style="font-size: 13px; color: #4b5563;">@foreach($ferryNoteParts as $ferryNotePart)@if(preg_match('/^https?:\/\//i', $ferryNotePart))<a href="{{ $ferryNotePart }}" target="_blank" rel="noopener noreferrer">{{ $ferryNotePart }}</a>@else{{ $ferryNotePart }}@endif @endforeach</span><br>
@endif
@endforeach
</div>
@endforeach
</div>
@endif
</div>
@endforeach

@if($addOns !== [])
<p>{{ __('Thank you for your support!') }}</p>
@foreach($addOns as $addOn)
{{ $addOn['quantity'] }} × {{ $addOn['productName'] }}<br>
@endforeach
@endif

@if($communityRuleReminders !== [])
<div style="border-radius: 6px; background-color: #fff7ed; color: #7c2d12; margin: 1.5rem 0; padding: 1rem;">
<strong>{{ __('Community reminders') }}</strong>
<ul>
@foreach($communityRuleReminders as $rule)
<li>{{ $rule['short_reminder'] }}</li>
@endforeach
</ul>
</div>
@endif

@include('emails.partials.lineup-highlights', ['lineup' => $lineup])

{{ __('If you have any questions or need assistance, please reply to this email or contact the event organizer') }}
{{ __('at') }} <a href="mailto:{{$eventSettings->getSupportEmail()}}">{{$eventSettings->getSupportEmail()}}</a>.

{{ __('Best regards,') }}<br>
{{ $organizer->getName() ?: config('app.name') }}

</x-mail::message>

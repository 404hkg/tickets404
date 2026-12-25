@php use Carbon\Carbon; @endphp
@php /** @var \HiEvents\DomainObjects\EventDomainObject $event */ @endphp
@php /** @var array $oldSailing */ @endphp
@php /** @var array $newSailing */ @endphp
@php /** @var string|null $changeNote */ @endphp
@php
    $formatDateTime = static fn(?string $date) => $date
        ? Carbon::parse($date)->setTimezone($event->getTimezone())->format('D, M j, Y · g:i A')
        : __('Not set');
@endphp

<x-mail::message>
# {{ __('Ferry sailing update') }}

{{ __('The details of a ferry sailing for :event have changed.', ['event' => $event->getTitle()]) }}

## {{ __('Previous details') }}
**{{ __('Departure pier') }}:** {{ $oldSailing['departure_pier']['name'] }}<br>
**{{ __('Departure time') }}:** {{ $formatDateTime($oldSailing['departs_at']) }}<br>
**{{ __('Arrival time') }}:** {{ $formatDateTime($oldSailing['arrives_at']) }}<br>
**{{ __('Arrival') }}:** {{ $oldSailing['arrival_label'] }}<br>
**{{ __('Boat name') }}:** {{ $oldSailing['boat_name'] ?: __('Not set') }}

## {{ __('Updated details') }}
**{{ __('Departure pier') }}:** {{ $newSailing['departure_pier']['name'] }}@if($newSailing['departure_pier']['is_tbc']) ({{ __('TBC') }})@endif<br>
**{{ __('Departure time') }}:** {{ $formatDateTime($newSailing['departs_at']) }}<br>
**{{ __('Arrival time') }}:** {{ $formatDateTime($newSailing['arrives_at']) }}<br>
**{{ __('Arrival') }}:** {{ $newSailing['arrival_label'] }}<br>
**{{ __('Boat name') }}:** {{ $newSailing['boat_name'] ?: __('Not set') }}

@if($changeNote)
## {{ __('Note from the organiser') }}
{{ $changeNote }}
@endif

</x-mail::message>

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
@if($oldSailing['direction'] === 'OUTBOUND')
**{{ __('Departing from') }}:** {{ $oldSailing['departure_pier']['name'] }}@if($oldSailing['departure_pier']['is_tbc']) ({{ __('TBC') }})@endif<br>
**{{ __('Departure time') }}:** {{ $formatDateTime($oldSailing['departs_at']) }}<br>
@else
**{{ __('Departs island') }}:** {{ $formatDateTime($oldSailing['departs_at']) }}<br>
**{{ __('To') }}:** {{ $oldSailing['arrival_label'] ?: $oldSailing['departure_pier']['name'] }}<br>
@endif
**{{ __('Boat name') }}:** {{ $oldSailing['boat_name'] ?: __('Not set') }}

## {{ __('Updated details') }}
@if($newSailing['direction'] === 'OUTBOUND')
**{{ __('Departing from') }}:** {{ $newSailing['departure_pier']['name'] }}@if($newSailing['departure_pier']['is_tbc']) ({{ __('TBC') }})@endif<br>
**{{ __('Departure time') }}:** {{ $formatDateTime($newSailing['departs_at']) }}<br>
@else
**{{ __('Departs island') }}:** {{ $formatDateTime($newSailing['departs_at']) }}<br>
**{{ __('To') }}:** {{ $newSailing['arrival_label'] ?: $newSailing['departure_pier']['name'] }}<br>
@endif
**{{ __('Boat name') }}:** {{ $newSailing['boat_name'] ?: __('Not set') }}

@if($changeNote)
## {{ __('Note from the organiser') }}
{{ $changeNote }}
@endif

@if(!empty($sailings))
## {{ __('Ferry sailings') }}
@foreach($sailings as $sailing)
**{{ $sailing['direction'] === 'OUTBOUND' ? __('Outbound ferry') : __('Return ferry') }}:**<br>
@if($sailing['direction'] === 'OUTBOUND')
**{{ __('Departing from') }}:** {{ $sailing['departure_pier']['name'] }}@if($sailing['departure_pier']['is_tbc']) ({{ __('TBC') }})@endif<br>
**{{ __('Departure time') }}:** {{ $formatDateTime($sailing['departs_at']) }}<br>
@else
**{{ __('Departs island') }}:** {{ $formatDateTime($sailing['departs_at']) }}<br>
**{{ __('To') }}:** {{ $sailing['arrival_label'] ?: $sailing['departure_pier']['name'] }}<br>
@endif
@if($sailing['boat_name'])
**{{ __('Boat name') }}:** {{ $sailing['boat_name'] }}<br>
@endif
@endforeach
@endif

@foreach($groupRecaps ?? [] as $recap)
## {{ __('Group ferry recap') }}
@foreach($recap as $entry)
@php $sailing = $entry['sailing']; @endphp
**{{ $sailing['direction'] === 'OUTBOUND' ? __('Outbound ferry') : __('Return ferry') }} — {{ trans_choice(':count guest|:count guests', count($entry['names']), ['count' => count($entry['names'])]) }}:** {{ $sailing['departure_pier']['name'] }}@if($sailing['departure_pier']['is_tbc']) ({{ __('TBC') }})@endif, {{ $formatDateTime($sailing['departs_at']) }}<br>
@if(!$entry['countOnly'])
@foreach($entry['names'] as $name)
- {{ $name }}
@endforeach
@endif
@endforeach
@endforeach

@if(!empty($reminders))
## {{ __('Community reminders') }}
@foreach($reminders as $rule)
- {{ $rule['short_reminder'] }}
@endforeach
@endif

</x-mail::message>

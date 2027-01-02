@component('mail::message')
@if(in_array($type, ['OFFER', 'REMINDER'], true))
**{{ $type === 'REMINDER' ? __('Two hours left to claim') : __('Claim this sailing by') }} {{ $deadline }}**
@endif

# {{ $event->getTitle() }}

{{ __(':direction ferry sailing', ['direction' => strtolower($sailing->direction)]) }}

@if($sailing->direction === 'OUTBOUND')
{{ __('Departing from :pier', ['pier' => $sailing->departure_pier_name]) }}
{{ __('Departure time') }}: {{ \Illuminate\Support\Carbon::parse($sailing->departs_at, $timezone)->isoFormat('dddd, MMMM D [at] h:mm A z') }}
@else
{{ __('Departs island') }}: {{ \Illuminate\Support\Carbon::parse($sailing->departs_at, $timezone)->isoFormat('dddd, MMMM D [at] h:mm A z') }}
{{ __('To :pier', ['pier' => $sailing->arrival_label ?: $sailing->departure_pier_name]) }}
@endif

@if($type === 'OFFER' || $type === 'REMINDER')
{{ __('A seat has been held for you for 12 hours. Claim before the deadline above.') }}
@if($heldSeats > 1)

{{ __(':count seats are being held for your group. Select which attendees should switch when claiming.', ['count' => $heldSeats]) }}
@endif

@component('mail::button', ['url' => $actionUrl])
{{ __('Claim this sailing') }}
@endcomponent

@component('mail::button', ['url' => $releaseUrl, 'color' => 'secondary'])
{{ __('Release this seat (no longer interested)') }}
@endcomponent
@elseif($type === 'JOINED')
{{ __('You are #:position on the waitlist. We will email you if a seat opens up. Once notified, you will have 12 hours to claim it.', ['position' => $position]) }}

@component('mail::button', ['url' => $manageUrl, 'color' => 'secondary'])
{{ __('Leave this waitlist') }}
@endcomponent
@elseif($type === 'PAUSED')
{{ __('We have paused your waitlist spot so other guests are not delayed.') }}

@component('mail::button', ['url' => $rejoinUrl])
{{ __('Rejoin the waitlist') }}
@endcomponent
@elseif($type === 'CLAIMED')
{{ __('Your booking has been moved to this sailing.') }}
@else
{{ __('Your 12-hour window passed and this seat has been offered to the next guest. You are still #1 for the next seat that opens up.') }}
@endif

@endcomponent

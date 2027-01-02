@php
    $dateFormat = 'dddd, MMMM D, YYYY [at] h:mm A z';
    $formatSailingTime = static fn (string $date) => \Illuminate\Support\Carbon::parse($date, $event->getTimezone())->isoFormat($dateFormat);
@endphp
@if ($type === 'CONFIRMED')
{{ __('Your provisional ferry sailing for :event has been confirmed.', ['event' => $event->getTitle()]) }}

@if($sailingDetails['direction'] === 'OUTBOUND')
{{ __('Departing from :pier', ['pier' => $sailingDetails['pier_name']]) }}
{{ __('Departure time') }}: {{ $formatSailingTime($sailingDetails['departs_at']) }}
@else
{{ __('Departs island') }}: {{ $formatSailingTime($sailingDetails['departs_at']) }}
{{ __('To :pier', ['pier' => $sailingDetails['pier_name']]) }}
@endif

@foreach ($updates as $update)
@if (isset($update['actionUrls']['KEEP_BACKUP']))
[{{ __('Keep my backup sailing instead') }}]({{ $update['actionUrls']['KEEP_BACKUP'] }})
@endif
@endforeach
@else
@foreach ($updates as $update)
@if ($type === 'REFUND_SUBMITTED' && ! $update['backup'])
{{ __('Your chosen sailing (:pier, departing :departure) did not reach the minimum passengers required to run. Since you did not select a backup sailing, your ticket will be cancelled and a refund request has been submitted. For offline payments, the organizer will handle the refund.', ['pier' => $sailingDetails['pier_name'], 'departure' => $formatSailingTime($sailingDetails['departs_at'])]) }}

{{ __('We are sorry you could not be part of this year’s festival and sincerely hope you can join us next year.') }}
@else
{{ __('The provisional ferry sailing for :event will not run because it did not reach its passenger minimum.', ['event' => $event->getTitle()]) }}

@if ($update['backup'])
@if($update['backup']->direction === 'OUTBOUND')
{{ __('Departing from :pier', ['pier' => $update['backup']->pier_name]) }}
{{ __('Departure time') }}: {{ $formatSailingTime($update['backup']->departs_at) }}
@else
{{ __('Departs island') }}: {{ $formatSailingTime($update['backup']->departs_at) }}
{{ __('To :pier', ['pier' => $update['backup']->pier_name]) }}
@endif
@else
{{ __('You do not have a backup sailing.') }}
@endif
@endif

@if ($type === 'REFUND_SUBMITTED')
{{ __('Your refund request has been submitted. For offline payments, the organizer will handle the payment.') }}
@elseif ($type === 'REFUND_FAILED')
{{ __('Your refund could not be submitted. Please contact the organizer.') }}
@elseif ($type === 'CANCELLED' && ! $update['backup'])
{{ __('Please contact the organizer about your booking.') }}
@endif

@if (isset($update['actionUrls']['CHANGE_SAILING']))
[{{ __('Change to another sailing') }}]({{ $update['actionUrls']['CHANGE_SAILING'] }})
@endif

@if (isset($update['actionUrls']['REQUEST_REFUND']))
[{{ __('Request a refund') }}]({{ $update['actionUrls']['REQUEST_REFUND'] }})

{{ __('The refund request deadline is :deadline.', ['deadline' => \Illuminate\Support\Carbon::parse($update['refundDeadline'])->setTimezone($event->getTimezone())->isoFormat($dateFormat)]) }}
@endif
@endif
@endforeach
@endif

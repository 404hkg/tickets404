@if ($type === 'CONFIRMED')
{{ __('Your provisional ferry sailing for :event has been confirmed.', ['event' => $event->getTitle()]) }}

{{ __('You are now booked on the sailing departing :departure.', ['departure' => $sailing->departs_at]) }}

@foreach ($updates as $update)
@if (isset($update['actionUrls']['KEEP_BACKUP']))
[{{ __('Keep my backup sailing instead') }}]({{ $update['actionUrls']['KEEP_BACKUP'] }})
@endif
@endforeach
@else
{{ __('The provisional ferry sailing for :event will not run because it did not reach its passenger minimum.', ['event' => $event->getTitle()]) }}

@foreach ($updates as $update)
@if ($update['backup'])
{{ __('Your confirmed backup departs :departure from :pier.', ['departure' => $update['backup']?->departs_at, 'pier' => $update['backup']?->pier_name]) }}
@else
{{ __('You do not have a backup sailing.') }}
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

{{ __('The refund request deadline is :deadline.', ['deadline' => $update['refundDeadline']]) }}
@endif
@endforeach
@endif

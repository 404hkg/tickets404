@if ($type === 'CONFIRMED')
{{ __('Your provisional ferry sailing for :event has been confirmed.', ['event' => $event->getTitle()]) }}

{{ __('You are now booked on the sailing departing :departure.', ['departure' => $sailing->departs_at]) }}

@foreach ($updates as $update)
[{{ __('Keep my backup sailing instead') }}]({{ $update['actionUrls']['KEEP_BACKUP'] }})
@endforeach
@else
{{ __('The provisional ferry sailing for :event will not run because it did not reach its passenger minimum.', ['event' => $event->getTitle()]) }}

@foreach ($updates as $update)
{{ __('Your confirmed backup departs :departure from :pier.', ['departure' => $update['backup']?->departs_at, 'pier' => $update['backup']?->pier_name]) }}

[{{ __('Change to another sailing') }}]({{ $update['actionUrls']['CHANGE_SAILING'] }})

@if (isset($update['actionUrls']['REQUEST_REFUND']))
[{{ __('Request a refund') }}]({{ $update['actionUrls']['REQUEST_REFUND'] }})
@endif

{{ __('The refund request deadline is :deadline.', ['deadline' => $update['refundDeadline']]) }}
@endforeach
@endif

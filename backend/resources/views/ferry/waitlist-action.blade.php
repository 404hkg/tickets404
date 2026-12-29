<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Ferry waitlist') }}</title>
</head>
<body>
<main>
    <h1>{{ $event_title }}</h1>
    <p>{{ __(':direction ferry sailing on :date', ['direction' => strtolower($sailing->direction), 'date' => $departure_date]) }}</p>
    <p>{{ $sailing->departure_pier_name }} @if($sailing->arrival_label) → {{ $sailing->arrival_label }} @endif</p>
    <p>{{ __('This offer expires :deadline.', ['deadline' => $expires_at]) }}</p>
    @if($action === 'release')
        <form method="post" action="{{ $claim_url }}">
            <input type="hidden" name="_action" value="release">
            <button type="submit">{{ __('Release this seat (no longer interested)') }}</button>
        </form>
    @else
        <form method="post" action="{{ $claim_url }}">
            <input type="hidden" name="_action" value="claim">
            @if(count($attendees) > 1 || $preference === 'ANY_SINGLE_SEAT')
                <fieldset>
                    <legend>{{ __('Choose up to :count attendee(s) to switch', ['count' => $held_seats]) }}</legend>
                    @foreach($attendees as $index => $attendee)
                        <label>
                            <input type="checkbox" name="attendee_short_ids[]" value="{{ $attendee['short_id'] }}" @checked($preference === 'WHOLE_GROUP' || $index < $held_seats)>
                            {{ $attendee['name'] }}
                        </label>
                    @endforeach
                </fieldset>
            @endif
            <button type="submit">{{ __('Claim this sailing') }}</button>
        </form>
    @endif
</main>
</body>
</html>

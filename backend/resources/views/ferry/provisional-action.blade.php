<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ __('Ferry sailing update') }}</title></head>
<body>
<main>
    @if ($action === 'KEEP_BACKUP')
        <h1>{{ __('Keep your confirmed backup sailing?') }}</h1>
    @elseif ($action === 'CHANGE_SAILING')
        <h1>{{ __('Change to another confirmed sailing') }}</h1>
        <form method="post">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <label for="target_sailing_id">{{ __('Available sailings') }}</label>
            <select id="target_sailing_id" name="target_sailing_id" required>
                @foreach ($targets as $target)
                    <option value="{{ $target->id }}">{{ \Illuminate\Support\Carbon::parse($target->departs_at, $timezone)->isoFormat('dddd, MMMM D, YYYY [at] h:mm A z') }}</option>
                @endforeach
            </select>
            <button type="submit">{{ __('Change sailing') }}</button>
        </form>
    @else
        <h1>{{ __('Request a refund') }}</h1>
        <p>{{ __('Refund requests close at :deadline.', ['deadline' => \Illuminate\Support\Carbon::parse($refund_deadline_at, 'UTC')->setTimezone($timezone)->isoFormat('dddd, MMMM D, YYYY [at] h:mm A z')]) }}</p>
        <form method="post">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit">{{ __('Request refund') }}</button>
        </form>
    @endif
    @if ($action === 'KEEP_BACKUP')
        <form method="post">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit">{{ __('Keep my backup sailing') }}</button>
        </form>
    @endif
</main>
</body>
</html>

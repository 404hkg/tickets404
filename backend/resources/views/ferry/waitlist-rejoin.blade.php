<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Rejoin ferry waitlist') }}</title>
</head>
<body>
<main>
    <h1>{{ __('Rejoin ferry waitlist') }}</h1>
    <p>{{ __('Rejoining places you at the back of the queue and resets your missed-offer count.') }}</p>
    <form method="post" action="{{ $rejoin_url }}">
        <button type="submit">{{ __('Rejoin the waitlist') }}</button>
    </form>
</main>
</body>
</html>

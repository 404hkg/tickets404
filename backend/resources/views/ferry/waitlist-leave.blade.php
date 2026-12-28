<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Leave ferry waitlist') }}</title>
</head>
<body>
<main>
    <h1>{{ __('Leave ferry waitlist') }}</h1>
    <form method="post" action="{{ $leave_url }}">
        <button type="submit">{{ __('Leave this waitlist') }}</button>
    </form>
</main>
</body>
</html>

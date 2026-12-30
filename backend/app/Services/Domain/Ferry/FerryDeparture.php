<?php

namespace HiEvents\Services\Domain\Ferry;

use Carbon\Carbon;

class FerryDeparture
{
    public static function hasDeparted(object $sailing, string $timezone): bool
    {
        return Carbon::parse($sailing->departs_at, $timezone)->lessThanOrEqualTo(now($timezone));
    }
}

<?php

namespace HiEvents\Services\Domain\Ferry;

use Carbon\Carbon;

class FerryDeparture
{
    public const WAITLIST_FREEZE_HOURS = 12;

    private const DEFAULT_CHANGE_CUTOFF_HOURS = 2;

    public static function hasDeparted(object $sailing, string $timezone): bool
    {
        return self::departsWithin($sailing, $timezone, 0);
    }

    public static function departsWithin(object $sailing, string $timezone, int $hours): bool
    {
        return Carbon::parse($sailing->departs_at, $timezone)->lessThanOrEqualTo(now($timezone)->addHours($hours));
    }

    public static function changeCutoffHours(object $sailing, object $event): int
    {
        return (int) ($sailing->change_cutoff_hours ?? $event->ferry_change_cutoff_hours ?? self::DEFAULT_CHANGE_CUTOFF_HOURS);
    }

    public static function isInsideChangeCutoff(object $sailing, object $event): bool
    {
        return self::departsWithin($sailing, $event->timezone ?: 'UTC', self::changeCutoffHours($sailing, $event));
    }

    public static function isClosedToChanges(object $sailing, object $event): bool
    {
        return filter_var($sailing->manifest_locked ?? false, FILTER_VALIDATE_BOOLEAN)
            || self::isInsideChangeCutoff($sailing, $event);
    }
}

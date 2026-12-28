<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Resolves the "now" pivot used to compare against activity times.
 *
 * Activity start/end are naive Europe/Berlin wall clock values, while
 * config('app.timezone') is UTC — so the pivot must always be built from the
 * Berlin clock, never from a bare now().
 *
 * When the clock falls outside the event window the date is projected onto
 * event day 1 while the real time of day is kept, so previews and day-of tools
 * behave on a test date exactly as they would on the event day.
 */
final class EventDayClock
{
    public const TZ = 'Europe/Berlin';

    /**
     * Berlin wall clock, with the date projected onto the event window.
     */
    public static function pivot(?string $eventDate, int $eventDays = 1): Carbon
    {
        $clock = now(self::TZ);
        if (! $eventDate) {
            return $clock;
        }

        $eventStart = Carbon::createFromFormat('Y-m-d', substr($eventDate, 0, 10), self::TZ)->startOfDay();
        $eventEnd = $eventStart->copy()->addDays(max(1, $eventDays) - 1)->endOfDay();

        if ($clock->betweenIncluded($eventStart, $eventEnd)) {
            return $clock;
        }

        return Carbon::createFromFormat(
            'Y-m-d H:i',
            $eventStart->format('Y-m-d').' '.$clock->format('H:i'),
            self::TZ
        );
    }

    /**
     * The pivot for a running clock: off the event day pivot() drops the seconds.
     */
    public static function live(?string $eventDate, int $eventDays = 1): Carbon
    {
        return self::pivot($eventDate, $eventDays)->setSecond(now()->second);
    }

    /**
     * Whether a chosen time may replace the clock. On the days of the event only the real one counts.
     */
    public static function testAllowed(?string $eventDate, int $eventDays = 1): bool
    {
        if (! $eventDate) {
            return false;
        }

        $first = Carbon::createFromFormat('Y-m-d', substr($eventDate, 0, 10), self::TZ)->startOfDay();
        $last = $first->copy()->addDays(max(1, $eventDays) - 1)->endOfDay();

        return ! now(self::TZ)->betweenIncluded($first, $last);
    }

    /**
     * A chosen time (HH:MM) on an event day, for testing. Null if it is no valid time.
     */
    public static function at(?string $eventDate, int $eventDays, string $time, int $day = 1): ?Carbon
    {
        if (! $eventDate || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d H:i', substr($eventDate, 0, 10).' '.$time, self::TZ)
            ->startOfMinute()
            ->addDays(min(max(1, $eventDays), max(1, $day)) - 1);
    }
}

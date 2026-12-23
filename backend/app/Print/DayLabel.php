<?php

declare(strict_types=1);

namespace App\Print;

use DateTimeImmutable;

/**
 * Day headings for print sheets of multi-day events (the finale), e.g. "Freitag, 9. April".
 */
final class DayLabel
{
    private const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

    private const MONTHS = [
        1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni',
        7 => 'Juli', 8 => 'August', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember',
    ];

    /** The calendar day ("Y-m-d") of a date or datetime string; '' when there is none. */
    public static function dayOf(mixed $value): string
    {
        if (! is_string($value) || preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($value), $match) !== 1) {
            return '';
        }

        return $match[1];
    }

    /** "Freitag, 9. April" for "2027-04-09"; '' when the day is not a valid date. */
    public static function label(string $day): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($date === false || $date->format('Y-m-d') !== $day) {
            return '';
        }

        return self::WEEKDAYS[(int) $date->format('w')].', '.(int) $date->format('j').'. '.self::MONTHS[(int) $date->format('n')];
    }

    /**
     * Whether the days name more than one calendar day. Only then the sheets print day headings,
     * so one-day events stay as they are.
     *
     * @param  iterable<string>  $days
     */
    public static function spansDays(iterable $days): bool
    {
        $seen = [];
        foreach ($days as $day) {
            if ($day !== '') {
                $seen[$day] = true;
            }
        }

        return count($seen) > 1;
    }
}

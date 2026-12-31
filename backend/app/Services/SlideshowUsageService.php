<?php

namespace App\Services;

use App\Models\Event;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** How long slideshows ran on screens, summed over all screens of an event. */
class SlideshowUsageService
{
    /** Days are calendar days at the place of the event. */
    private const TIMEZONE = 'Europe/Berlin';

    /** A screen that was open for less than a minute counts as one minute. */
    public static function minutes(string $start, string $lastSeen): int
    {
        return max(1, (int) round(Carbon::parse($start)->diffInSeconds(Carbon::parse($lastSeen), true) / 60));
    }

    /**
     * @param  list<int>  $eventIds
     * @return array<int, array{count: int, minutes: int}>
     */
    public function totals(array $eventIds): array
    {
        $out = array_fill_keys($eventIds, ['count' => 0, 'minutes' => 0]);
        if ($eventIds === []) {
            return $out;
        }

        $counts = DB::table('slideshow')
            ->whereIn('event', $eventIds)
            ->select('event', DB::raw('COUNT(*) as count'))
            ->groupBy('event')
            ->get();
        foreach ($counts as $row) {
            $out[(int) $row->event]['count'] = (int) $row->count;
        }

        foreach (DB::table('s_display_session')->whereIn('event', $eventIds)->get(['event', 'start', 'last_seen']) as $row) {
            $out[(int) $row->event]['minutes'] += self::minutes($row->start, $row->last_seen);
        }

        return $out;
    }

    /**
     * Days on which something ran, oldest first. A screen left on over midnight counts on both days.
     *
     * @return list<array{date: string, minutes: int, screens: int, event_day: bool}>
     */
    public function byDay(Event $event): array
    {
        $minutes = [];
        $screens = [];
        $sessions = DB::table('s_display_session')->where('event', $event->id)->get(['device_id', 'start', 'last_seen']);
        foreach ($sessions as $session) {
            $from = Carbon::parse($session->start)->timezone(self::TIMEZONE);
            $end = $from->copy()->addMinutes(self::minutes($session->start, $session->last_seen));
            while ($from < $end) {
                $to = $from->copy()->addDay()->startOfDay()->min($end);
                $day = $from->toDateString();
                $minutes[$day] = ($minutes[$day] ?? 0) + $from->diffInSeconds($to, true) / 60;
                $screens[$day][$session->device_id] = true;
                $from = $to;
            }
        }
        ksort($minutes);

        $firstDay = $event->date ? Carbon::parse($event->date)->toDateString() : null;
        $lastDay = $firstDay ? Carbon::parse($firstDay)->addDays(max(1, (int) $event->days) - 1)->toDateString() : null;

        $out = [];
        foreach ($minutes as $day => $value) {
            $out[] = [
                'date' => $day,
                'minutes' => max(1, (int) round($value)),
                'screens' => count($screens[$day]),
                'event_day' => $firstDay !== null && $day >= $firstDay && $day <= $lastDay,
            ];
        }

        return $out;
    }
}

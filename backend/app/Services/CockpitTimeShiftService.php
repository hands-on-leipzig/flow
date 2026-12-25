<?php

namespace App\Services;

use App\Models\Event;
use App\Support\EventDayClock;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Shifts the remainder of the running event day.
 *
 * Only `activity` rows are touched. The extra_block / slot_block_team source
 * rows keep their original times, so regenerating the plan restores them —
 * which is the documented escape hatch for this irreversible action.
 */
class CockpitTimeShiftService
{
    public const MIN_MINUTES = 5;

    public const MAX_MINUTES = 60;

    public const STEP_MINUTES = 5;

    public static function isValidMinutes(int $minutes): bool
    {
        return $minutes >= self::MIN_MINUTES
            && $minutes <= self::MAX_MINUTES
            && $minutes % self::STEP_MINUTES === 0;
    }

    /**
     * @param  Carbon|null  $now  Only for the admin test clock in FLOW; the app always uses the server clock.
     * @return array{plan_id: int, locked: bool, current_day_date: string, now_time: string, end_of_day_time: ?string, upcoming_end_time: ?string, upcoming_count: int}
     */
    public function state(Event $event, ?Carbon $now = null): array
    {
        [$planId, $locked, $pivot] = $this->context($event, $now);
        $day = $pivot->format('Y-m-d');

        return [
            'plan_id' => $planId,
            'locked' => $locked,
            'current_day_date' => $day,
            'now_time' => $pivot->format('H:i'),
            'upcoming_count' => $this->upcomingQuery($planId, $day, $pivot)->count(),
            ...$this->dayTimes($planId, $day, $pivot),
        ];
    }

    /**
     * @return array{shifted_count: int, current_day_date: string, end_of_day_time: ?string, upcoming_end_time: ?string}
     */
    public function shift(Event $event, int $minutes, ?Carbon $now = null): array
    {
        [$planId, $locked, $pivot] = $this->context($event, $now);

        if ($locked) {
            abort(423, 'Der Plan ist gesperrt.');
        }

        $day = $pivot->format('Y-m-d');

        $shifted = DB::transaction(function () use ($planId, $day, $pivot, $minutes) {
            return $this->upcomingQuery($planId, $day, $pivot)->update([
                'start' => DB::raw($this->addMinutesSql('start', $minutes)),
                'end' => DB::raw($this->addMinutesSql('end', $minutes)),
            ]);
        });

        Log::info('Cockpit timeshift applied', [
            'plan_id' => $planId,
            'minutes' => $minutes,
            'pivot' => $pivot->format('Y-m-d H:i:s'),
            'shifted_count' => $shifted,
        ]);

        return [
            'shifted_count' => $shifted,
            'current_day_date' => $day,
            ...$this->dayTimes($planId, $day, $pivot),
        ];
    }

    /**
     * @return array{0: int, 1: bool, 2: Carbon}
     */
    private function context(Event $event, ?Carbon $now): array
    {
        $plan = DB::table('plan')
            ->where('event', $event->id)
            ->select('id', 'locked')
            ->first();

        if (! $plan) {
            abort(404, 'Plan not found');
        }

        return [
            (int) $plan->id,
            (bool) ($plan->locked ?? false),
            $now ?? EventDayClock::pivot(
                $event->date ? Carbon::parse($event->date)->format('Y-m-d') : null,
                max(1, (int) ($event->days ?? 1)),
            ),
        ];
    }

    /**
     * Activities of the given day that have not started yet.
     *
     * The complement (`start <= pivot`) is what actionNow treats as running or
     * past, so anything the public plan shows as running is never moved.
     */
    private function upcomingQuery(int $planId, string $day, Carbon $pivot)
    {
        return $this->dayQuery($planId, $day)
            ->where('start', '>', $pivot->format('Y-m-d H:i:s'));
    }

    /**
     * `upcoming_end_time` lets the UI project the new end of day: only the
     * activities that still move contribute to it, so a day whose last
     * activity is already running keeps its end.
     *
     * @return array{end_of_day_time: ?string, upcoming_end_time: ?string}
     */
    private function dayTimes(int $planId, string $day, Carbon $pivot): array
    {
        $endOfDay = $this->dayQuery($planId, $day)->max('end');
        $upcomingEnd = $this->upcomingQuery($planId, $day, $pivot)->max('end');

        return [
            'end_of_day_time' => $endOfDay ? Carbon::parse($endOfDay)->format('H:i') : null,
            'upcoming_end_time' => $upcomingEnd ? Carbon::parse($upcomingEnd)->format('H:i') : null,
        ];
    }

    private function dayQuery(int $planId, string $day)
    {
        return DB::table('activity')
            ->whereIn('activity_group', function ($sub) use ($planId) {
                $sub->select('id')->from('activity_group')->where('plan', $planId);
            })
            ->whereRaw('DATE(start) = ?', [$day]);
    }

    /**
     * Wall-clock addition on the naive column, per driver. A 5-60 minute
     * same-day shift never crosses a DST boundary, so this stays exact.
     */
    private function addMinutesSql(string $column, int $minutes): string
    {
        $quoted = DB::getQueryGrammar()->wrap($column);

        return DB::connection()->getDriverName() === 'sqlite'
            ? "datetime({$quoted}, '+{$minutes} minutes')"
            : "DATE_ADD({$quoted}, INTERVAL {$minutes} MINUTE)";
    }
}

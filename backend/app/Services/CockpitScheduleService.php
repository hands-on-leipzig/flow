<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Publication;
use App\Print\ExploreGroups;
use App\Support\EventDayClock;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Jetzt" and "Danach" for the Cockpit, in FLOW and in the app.
 *
 * Works on whole activity groups and shows internal ones too. AudienceSchedule
 * compares single activities, so there a group vanishes during its own pauses
 * and can be running and upcoming at once.
 */
class CockpitScheduleService
{
    /** Bucket for groups without a program (first_program NULL or 0). */
    private const JOINT = 0;

    public function __construct(private ActivityFetcherService $activities) {}

    /**
     * @return array{has_plan: bool, public_level: int, clock: array<string, mixed>, now: list<array<string, mixed>>, next: list<array<string, mixed>>}
     */
    public function state(Event $event, ?Carbon $pivot = null): array
    {
        $pivot ??= EventDayClock::live(
            $event->date ? Carbon::parse($event->date)->format('Y-m-d') : null,
            max(1, (int) ($event->days ?? 1)),
        );
        $planId = DB::table('plan')->where('event', $event->id)->orderBy('id')->value('id');
        $rows = $planId === null
            ? collect()
            : $this->activities->fetchActivities((int) $planId, includeRooms: true, includeGroupMeta: true);

        return [
            'has_plan' => $planId !== null,
            'public_level' => Publication::levelOf((int) $event->id),
            'clock' => $this->clock($event, $pivot),
            ...$this->nowAndNext($rows, $this->programs((int) $event->id), $pivot, ExploreGroups::forPlan((int) $planId)),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows  Activity rows with group meta and rooms.
     * @param  array<int, array{name: ?string, logo_stem: ?string, sequence: int}>  $programs  Programs of the event by id.
     * @param  ExploreGroups|null  $halfDays  With two Explore groups the names say which one is meant.
     * @return array{now: list<array<string, mixed>>, next: list<array<string, mixed>>}
     */
    public function nowAndNext(Collection $rows, array $programs, Carbon $pivot, ?ExploreGroups $halfDays = null): array
    {
        $at = $pivot->format('Y-m-d H:i');
        $groups = $this->groupsOfDay($rows, $programs, $pivot->format('Y-m-d'), $halfDays);

        // A group without duration (e.g. "Ende der Veranstaltung ca.") runs for its one minute.
        $now = array_filter($groups, fn (array $g) => $g['start'] <= $at && ($g['end'] > $at || $g['start'] === $at));
        $upcoming = array_filter($groups, fn (array $g) => $g['start'] > $at);

        $firstStart = [];
        foreach ($upcoming as $g) {
            $key = $g['program_id'] ?? self::JOINT;
            $firstStart[$key] = min($firstStart[$key] ?? $g['start'], $g['start']);
        }
        $next = array_filter($upcoming, fn (array $g) => $g['start'] === $firstStart[$g['program_id'] ?? self::JOINT]);

        return [
            'now' => $this->present($now, $programs),
            'next' => $this->present($next, $programs),
        ];
    }

    /**
     * @param  Collection<int, object>  $rows
     * @param  array<int, array{name: ?string, logo_stem: ?string, sequence: int}>  $programs
     * @return array<int, array<string, mixed>>
     */
    private function groupsOfDay(Collection $rows, array $programs, string $day, ?ExploreGroups $halfDays): array
    {
        $groups = [];
        foreach ($rows as $row) {
            if (substr((string) $row->start_time, 0, 10) !== $day) {
                continue;
            }
            $programId = (int) ($row->group_first_program_id ?? 0) ?: null;
            if ($programId !== null && ! isset($programs[$programId])) {
                continue;
            }

            $id = (int) $row->activity_group_id;
            $start = substr((string) $row->start_time, 0, 16);
            $end = substr((string) $row->end_time, 0, 16);
            $exploreGroup = $halfDays?->ofActivity($row->group_explore_group ?? null);
            $groups[$id] ??= [
                'id' => $id,
                'name' => ExploreGroups::withLabel((string) ($row->group_atd_name ?? ''), $exploreGroup),
                'explore_group' => $exploreGroup,
                'program_id' => $programId,
                'start' => $start,
                'end' => $end,
                'rooms' => [],
            ];
            $groups[$id]['start'] = min($groups[$id]['start'], $start);
            $groups[$id]['end'] = max($groups[$id]['end'], $end);

            $room = trim((string) ($row->room_name ?? ''));
            if ($room !== '') {
                $groups[$id]['rooms'][$room] = (int) ($row->room_sequence ?? PHP_INT_MAX);
            }
        }

        return $groups;
    }

    /**
     * Without program first, then m_first_program.sequence, then by time.
     *
     * @param  array<int, array<string, mixed>>  $groups
     * @param  array<int, array{name: ?string, logo_stem: ?string, sequence: int}>  $programs
     * @return list<array<string, mixed>>
     */
    private function present(array $groups, array $programs): array
    {
        $order = fn (array $g) => [
            $g['program_id'] === null ? -1 : $programs[$g['program_id']]['sequence'],
            $g['start'],
            $g['end'],
            $g['id'],
        ];
        usort($groups, fn (array $a, array $b) => $order($a) <=> $order($b));

        return array_map(function (array $g) use ($programs) {
            $program = $g['program_id'] === null ? null : $programs[$g['program_id']];
            uksort($g['rooms'], fn ($a, $b) => [$g['rooms'][$a], $a] <=> [$g['rooms'][$b], $b]);

            return [
                'id' => $g['id'],
                'name' => $g['name'],
                'program_id' => $g['program_id'],
                'program_name' => $program['name'] ?? null,
                'logo_stem' => $program['logo_stem'] ?? null,
                'explore_group' => $g['explore_group'],
                'start' => substr($g['start'], 11),
                'end' => substr($g['end'], 11),
                'rooms' => array_map('strval', array_keys($g['rooms'])),
            ];
        }, $groups);
    }

    /**
     * @return array<int, array{name: ?string, logo_stem: ?string, sequence: int}>
     */
    private function programs(int $eventId): array
    {
        return DB::table('event_program as ep')
            ->join('m_first_program as fp', 'fp.id', '=', 'ep.first_program')
            ->where('ep.event', $eventId)
            ->select('fp.id', 'fp.name', 'fp.logo_stem', 'fp.sequence')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->id => [
                'name' => $row->name,
                'logo_stem' => $row->logo_stem,
                'sequence' => (int) $row->sequence,
            ]])
            ->all();
    }

    /**
     * @return array{date: string, time: string, day: int, days: int}
     */
    private function clock(Event $event, Carbon $pivot): array
    {
        $days = max(1, (int) ($event->days ?? 1));
        $day = 1;
        if ($event->date) {
            $start = Carbon::parse($event->date)->format('Y-m-d');
            $day = (int) Carbon::parse($start)->diffInDays(Carbon::parse($pivot->format('Y-m-d'))) + 1;
        }

        return [
            'date' => $pivot->format('Y-m-d'),
            'time' => $pivot->format('H:i:s'),
            'day' => min($days, max(1, $day)),
            'days' => $days,
            'test_allowed' => CockpitService::testClockAllowed($event),
        ];
    }
}

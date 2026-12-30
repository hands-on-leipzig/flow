<?php

namespace App\Export\Rooms;

use App\Export\Spreadsheet\SpreadsheetColumn;
use App\Export\Spreadsheet\SpreadsheetColumnType;
use App\Export\Spreadsheet\SpreadsheetDocument;
use App\Export\Spreadsheet\SpreadsheetSheet;
use App\Export\Spreadsheet\SpreadsheetSource;
use App\Models\Event;
use App\Services\ActivityFetcherService;
use App\Services\EventTitleService;
use App\Services\PracticeTables;
use App\Support\TeamPeopleCounts;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What the page "Räume" shows, with times: one row per activity, group and room, plus what is there all day. */
final class RoomUsageSpreadsheetSource implements SpreadsheetSource
{
    private const WITHOUT_ROOM = 'ohne Raum';

    private const JOINT = 'Übergreifend';

    /**
     * @param  array<int, int|null>|null  $peopleByTeamId  null = ask DRAHT
     */
    public function __construct(
        private readonly Event $event,
        private readonly ?array $peopleByTeamId = null,
    ) {}

    public function document(): SpreadsheetDocument
    {
        return new SpreadsheetDocument(
            'Raumnutzung',
            $this->event->date,
            [new SpreadsheetSheet('Raumnutzung', [
                new SpreadsheetColumn('day', 'Tag', SpreadsheetColumnType::Day),
                new SpreadsheetColumn('room', 'Raum'),
                new SpreadsheetColumn('start', 'Beginn'),
                new SpreadsheetColumn('end', 'Ende'),
                new SpreadsheetColumn('duration', 'Dauer (Minuten)', SpreadsheetColumnType::Number),
                new SpreadsheetColumn('program', 'Programm'),
                new SpreadsheetColumn('activity', 'Aktivität'),
            ], $this->rows())],
            app(EventTitleService::class)->getEventTitleLong($this->event),
        );
    }

    /**
     * Rooms by name, A2 before A10 and Ü like U.
     *
     * @return array<int, string> room id => name
     */
    private function roomsByName(): array
    {
        $rooms = DB::table('room')->where('event', $this->event->id)
            ->pluck('name', 'id')->all();
        uasort($rooms, fn (string $a, string $b) => strnatcasecmp(Str::ascii($a), Str::ascii($b)));

        return $rooms;
    }

    /**
     * What the Excel says, for printing: day => list of rooms with their rows [time, program, activity].
     * Same names and order as the Excel. Rooms in use only; team rooms name their teams.
     *
     * @return array<string, list<array{room: string, rows: list<array{time: string, program: string, activity: string}>}>>
     */
    public function overview(): array
    {
        $planId = DB::table('plan')->where('event', $this->event->id)->value('id');
        $programs = DB::table('m_first_program')->orderBy('sequence')->pluck('display_name', 'id')->all();
        $activityRows = $planId ? $this->activityRows((int) $planId, $programs) : [];
        $allDayRows = $this->allDayRows($planId, $programs, withPeople: false);

        $eventDays = $this->days();
        $days = array_unique([...$eventDays, ...array_keys($activityRows)]);
        sort($days);

        $overview = [];
        foreach ($days as $day) {
            $isEventDay = in_array($day, $eventDays, true);
            foreach ($this->roomsByName() as $roomId => $roomName) {
                $used = [...($isEventDay ? $allDayRows[$roomId] ?? [] : []), ...($activityRows[$day][$roomId] ?? [])];
                // By start, end, program and activity; all-day rows have no start and come first.
                usort($used, fn (array $a, array $b) => [$a[0], $a[1], $a[3], $a[4]] <=> [$b[0], $b[1], $b[3], $b[4]]);
                $rows = array_map(fn (array $row) => [
                    'time' => $row[0] === null ? 'ganzer Tag' : $row[0].'–'.$row[1],
                    'program' => (string) $row[3],
                    'activity' => (string) $row[4],
                ], $used);
                if ($rows !== []) {
                    $overview[$day][] = ['room' => $roomName, 'rows' => $rows];
                }
            }
        }

        return $overview;
    }

    /**
     * @return list<list<mixed>>
     */
    private function rows(): array
    {
        $planId = DB::table('plan')->where('event', $this->event->id)->value('id');
        $programs = DB::table('m_first_program')->orderBy('sequence')->pluck('display_name', 'id')->all();
        $allDayRows = $this->allDayRows($planId, $programs);
        $activityRows = $planId ? $this->activityRows((int) $planId, $programs) : [];

        $rooms = $this->roomsByName();
        $rooms[0] = self::WITHOUT_ROOM;

        $rows = [];
        $eventDays = $this->days();
        // Own blocks may lie outside the event, e.g. setting up the day before.
        $days = array_unique([...$eventDays, ...array_keys($activityRows)]);
        sort($days);
        foreach ($days as $day) {
            $isEventDay = in_array($day, $eventDays, true);
            foreach ($rooms as $roomId => $roomName) {
                $used = [...($isEventDay ? $allDayRows[$roomId] ?? [] : []), ...($activityRows[$day][$roomId] ?? [])];
                if ($used === [] && $isEventDay && $roomId !== 0) {
                    $used = [[null, null, null, null, null]];
                }
                // By start, end, program and activity; all-day rows have no start and come first.
                usort($used, fn (array $a, array $b) => [$a[0], $a[1], $a[3], $a[4]] <=> [$b[0], $b[1], $b[3], $b[4]]);
                foreach ($used as $row) {
                    $rows[] = [$day, $roomName, ...$row];
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function days(): array
    {
        $first = Carbon::parse($this->event->date);

        return array_map(
            fn (int $offset) => $first->copy()->addDays($offset)->toDateString(),
            range(0, max(1, (int) $this->event->days) - 1),
        );
    }

    /**
     * @param  array<int, string|null>  $programs
     * @return array<string, array<int, list<list<mixed>>>> day => room id (0 = none) => rows
     */
    private function activityRows(int $planId, array $programs): array
    {
        $activities = app(ActivityFetcherService::class)
            ->fetchActivities($planId, includeRooms: true, includeGroupMeta: true, include_past: true)
            // Like on the page: only a room type or an own block can get a room, "Ende der Veranstaltung" cannot.
            ->filter(fn (object $row) => $row->room_type_id || $row->extra_block_id);

        // The names on the page. One that covers several groups, e.g. all rounds, also says which one.
        $itemKey = fn (object $row) => $row->extra_block_id ? 'eb'.$row->extra_block_id : 'rt'.$row->room_type_id;
        $groupNames = $activities->groupBy($itemKey)
            ->map(fn (Collection $rows) => $rows->pluck('group_atd_name')->unique()->count());

        $groups = $activities
            ->groupBy(fn (object $row) => implode('|', [
                substr((string) $row->start_time, 0, 10),
                (int) $row->room_id,
                $row->activity_group_id,
                $itemKey($row),
            ]));

        $rows = [];
        foreach ($groups as $group) {
            $first = $group->first();
            $name = $first->extra_block_id ? $first->group_atd_name : $first->room_type_name;
            if ($groupNames[$itemKey($first)] > 1) {
                $name .= ' ('.$first->group_atd_name.')';
            }
            $start = Carbon::parse($group->min('start_time'));
            $end = Carbon::parse($group->max('end_time'));
            $rows[$start->toDateString()][(int) $first->room_id][] = [
                $start->format('H:i'),
                $end->format('H:i'),
                (int) $start->diffInMinutes($end),
                $programs[(int) $first->group_first_program_id] ?? self::JOINT,
                $name,
            ];
        }

        return $rows;
    }

    /**
     * Team rooms, then practice tables and mats.
     *
     * @param  array<int, string|null>  $programs
     * @return array<int, list<list<mixed>>> room id (0 = none) => rows
     */
    private function allDayRows(?int $planId, array $programs, bool $withPeople = true): array
    {
        $rows = $this->teamRows($planId, $programs, $withPeople);
        foreach ($planId ? app(PracticeTables::class)->roomsByProgram($planId) : [] as $programId => $practice) {
            foreach ($practice['rooms'] as $room) {
                $rows[(int) $room?->id][] = [null, null, 'ganzer Tag', $programs[$programId] ?? self::JOINT, $practice['label']];
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, string|null>  $programs
     * @return array<int, list<list<mixed>>> room id (0 = none) => rows
     */
    private function teamRows(?int $planId, array $programs, bool $withPeople = true): array
    {
        $teams = DB::table('team')
            ->leftJoin('team_plan', fn ($join) => $join->on('team_plan.team', '=', 'team.id')
                ->where('team_plan.plan', $planId))
            ->where('team.event', $this->event->id)
            ->orderBy('team.name')
            ->get(['team.id', 'team.name', 'team.first_program', 'team_plan.room']);
        if ($teams->isEmpty()) {
            return [];
        }
        // The overview has no numbers, so it does not ask DRAHT.
        $people = ! $withPeople ? [] : ($this->peopleByTeamId ?? TeamPeopleCounts::countsByTeamIdForEvent($this->event));

        $rows = [];
        foreach ($programs as $programId => $programName) {
            $byRoom = $teams->where('first_program', $programId)->groupBy(fn (object $team) => (int) $team->room);
            foreach ($byRoom as $roomId => $roomTeams) {
                $rows[$roomId][] = [
                    null,
                    null,
                    'ganzer Tag',
                    $programName,
                    'Teamraum: '.$roomTeams->pluck('name')->implode(', ').$this->peopleSuffix($roomTeams, $people),
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  Collection<int, object>  $teams
     * @param  array<int, int|null>  $people
     */
    private function peopleSuffix(Collection $teams, array $people): string
    {
        $known = $teams->map(fn (object $team) => $people[$team->id] ?? null)->reject(fn (?int $count) => $count === null);
        if ($known->isEmpty()) {
            return '';
        }

        return ' ('.($known->count() < $teams->count() ? 'mind. ' : '').$known->sum().')';
    }
}

<?php

declare(strict_types=1);

namespace App\Print;

use App\Enums\FirstProgram;
use App\Models\Event;
use App\Services\ActivityFetcherService;
use App\Services\EventTitleService;
use App\Services\ImportantTimesService;
use App\Services\TeamJuryAssignmentService;
use App\Support\ProgramCatalog;
use Illuminate\Support\Facades\DB;

final class TeamlisteAssembler
{
    public function __construct(
        private EventTitleService $titles,
        private TeamJuryAssignmentService $jury,
        private ImportantTimesService $importantTimes,
        private ActivityFetcherService $fetcher,
    ) {}

    /**
     * @return array{
     *     title_short: string,
     *     title_long: string,
     *     sections: list<array<string, mixed>>
     * }|null
     */
    public function assemble(int $planId): ?array
    {
        $plan = DB::table('plan')
            ->join('event', 'event.id', '=', 'plan.event')
            ->where('plan.id', $planId)
            ->select(
                'plan.id as plan_id',
                'plan.event as event_id',
                'event.name as event_name',
                'event.level as event_level',
            )
            ->first();
        if (! $plan) {
            return null;
        }

        $eventId = (int) $plan->event_id;
        $programs = $this->eventPrograms($eventId);
        $titles = $this->titles->titles($this->eventObject($plan, $programs));
        $event = Event::find($eventId);
        $people = $event ? TeamPrintPeople::byTeamIdForEvent($event) : [];

        $teams = DB::table('team_plan')
            ->join('team', 'team.id', '=', 'team_plan.team')
            ->leftJoin('room', 'team_plan.room', '=', 'room.id')
            ->where('team_plan.plan', $planId)
            ->orderBy('team.name')
            ->select([
                'team.id as team_id',
                'team.name as team_name',
                'team.organization as team_organization',
                'team.location as team_location',
                'team.team_number_hot',
                'team.first_program',
                'team_plan.team_number_plan',
                'team_plan.noshow',
                'room.name as room_name',
            ])
            ->get();

        $byProgram = [];
        foreach ($teams as $team) {
            $byProgram[(int) $team->first_program][] = $team;
        }

        $times = $this->timesByProgram($planId);

        $sections = [];
        foreach ($programs as $program) {
            $rows = $byProgram[$program['id']] ?? [];
            if ($rows === []) {
                continue;
            }
            $assignments = $this->jury->assignmentsForProgram($planId, $program['id']);
            $kind = FirstProgram::tryFrom($program['id']);
            $groupHeader = ($kind?->isExplore() ?? false)
                ? 'Gutachter:innen-Gruppe'
                : 'Jury-Gruppe';

            $printed = [];
            $groups = ($kind?->isExplore() ?? false) ? ExploreGroups::forPlan($planId) : null;
            foreach ($rows as $team) {
                $teamId = (int) $team->team_id;
                $peopleRow = $people[$teamId] ?? [
                    'coach_names' => '',
                    'first_phone' => null,
                    'coaches' => null,
                    'players' => null,
                ];
                $planNo = (int) ($team->team_number_plan ?? 0);
                $group = ($planNo > 0 && isset($assignments[$planNo])) ? (string) $assignments[$planNo] : '';
                $room = trim((string) ($team->room_name ?? ''));
                $printed[] = [
                    'number' => $team->team_number_hot !== null && $team->team_number_hot !== ''
                        ? (string) $team->team_number_hot
                        : '',
                    'name' => (string) ($team->team_name ?? ''),
                    'detail' => self::detail($team->team_organization ?? null, $team->team_location ?? null),
                    'noshow' => (bool) ($team->noshow ?? false),
                    'room' => $room !== '' ? $room : '–',
                    'group' => $group,
                    'half' => $groups?->ofTeam($planNo),
                    'coaches' => (string) ($peopleRow['coach_names'] ?? ''),
                    'phone' => (string) ($peopleRow['first_phone'] ?? ''),
                    'coach_count' => $peopleRow['coaches'] === null ? '' : (string) $peopleRow['coaches'],
                    'player_count' => $peopleRow['players'] === null ? '' : (string) $peopleRow['players'],
                ];
            }

            if ($groups?->active()) {
                // Two Explore groups: morning first, then afternoon, each in its own block (stable: names stay in order)
                usort($printed, fn (array $a, array $b): int => ($a['half'] ?? 0) <=> ($b['half'] ?? 0));
            }

            $sections[] = [
                'subject' => 'Teamliste',
                'color_hex' => EventPrintPdf::HOT_ORANGE,
                'display_name' => $program['display_name'],
                'official_name' => $program['official_name'] ?? $program['display_name'],
                'logo_stem' => $program['logo_stem'],
                'group_header' => $groupHeader,
                'times' => $times[$program['id']] ?? [],
                'rows' => $printed,
            ];
        }

        return [
            'title_short' => $titles['title_short'],
            'title_long' => $titles['title_long'],
            'sections' => $sections,
        ];
    }

    /**
     * Rooms as the other print sheets resolve them.
     *
     * @return array<int, string> activity id => room name
     */
    private function roomsByActivity(int $planId): array
    {
        $rooms = [];
        foreach ($this->fetcher->fetchActivities($planId, [], true) as $row) {
            $name = trim((string) ($row->room_name ?? ''));
            if ($name !== '') {
                $rooms[(int) $row->activity_id] ??= $name;
            }
        }

        return $rooms;
    }

    /**
     * Institution and place under the team name, whatever of the two is known.
     */
    public static function detail(mixed $organization, mixed $location): string
    {
        $parts = array_values(array_filter([
            trim((string) $organization),
            trim((string) $location),
        ], fn (string $part): bool => $part !== ''));

        return implode(', ', $parts);
    }

    /**
     * The same important times the online plan shows, per program. All days for a multi-day event
     * (finale); one-day events keep the first day only, as before.
     *
     * @return array<int, list<array{day:string,time:string,label:string,room:string}>>
     */
    private function timesByProgram(int $planId): array
    {
        $rooms = $this->roomsByActivity($planId);
        $days = (int) DB::table('plan')
            ->join('event', 'event.id', '=', 'plan.event')
            ->where('plan.id', $planId)
            ->value('event.days');

        $byProgram = [];
        foreach ($this->importantTimes->buildPayload($planId, '', true, $days > 1)['lanes'] as $lane) {
            $byProgram[(int) $lane['program_id']] = array_map(
                fn (array $time): array => [
                    'day' => DayLabel::dayOf($time['value']),
                    'time' => date('H:i', (int) strtotime($time['value'])),
                    'label' => $time['label'],
                    'room' => $rooms[$time['activity_id']] ?? '',
                ],
                $lane['times'],
            );
        }

        return $byProgram;
    }

    /**
     * @return list<array{id:int,display_name:string,name:string,logo_stem:?string,sequence:int}>
     */
    private function eventPrograms(int $eventId): array
    {
        $rows = DB::table('event_program as ep')
            ->join('m_first_program as fp', 'fp.id', '=', 'ep.first_program')
            ->where('ep.event', $eventId)
            ->orderBy('fp.sequence')
            ->orderBy('fp.id')
            ->get([
                'fp.id',
                'fp.name',
                'fp.display_name',
                'fp.sequence',
                'fp.logo_stem',
            ]);

        $programs = [];
        foreach ($rows as $row) {
            $display = trim((string) ($row->display_name ?? ''));
            $display = $display !== '' ? $display : (string) $row->name;
            $programs[] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'display_name' => $display,
                'official_name' => ProgramCatalog::officialNameHtml((int) $row->id, $display),
                'sequence' => (int) $row->sequence,
                'logo_stem' => $row->logo_stem !== null && $row->logo_stem !== '' ? (string) $row->logo_stem : null,
            ];
        }

        return $programs;
    }

    /**
     * @param  list<array{id:int,display_name:string,name:string,logo_stem:?string,sequence:int}>  $programs
     */
    private function eventObject(object $plan, array $programs): object
    {
        $named = [];
        foreach ($programs as $program) {
            $named[] = (object) ['name' => $program['name']];
        }

        return (object) [
            'name' => $plan->event_name ?? '',
            'level' => $plan->event_level ?? 0,
            'programs' => $named,
        ];
    }
}

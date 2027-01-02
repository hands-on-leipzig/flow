<?php

namespace App\Services;

use App\Http\Controllers\Api\DrahtController;
use App\Http\Controllers\Api\PlanRoomTypeController;
use App\Models\Event;
use App\Models\EventNoticeHidden;
use App\Models\MNotice;
use App\Models\VolunteerInquiry;
use App\Support\EventOrderSummary;
use App\Support\ExpectedTeamCount;
use App\Support\ProgramCatalog;
use App\Support\TeamPlayers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class NoticeService
{
    public function __construct(
        private StaffingSyncService $staffingSync,
    ) {}

    /**
     * @return array{messages: list<array<string, mixed>>, dots: array<string, mixed>, restore_available: bool}
     */
    public function payload(Event $event, ?Carbon $today = null): array
    {
        $event->loadMissing('programs.firstProgram');

        $today = ($today ?? Carbon::today(config('app.timezone')))->copy()->startOfDay();
        $eventDate = $this->eventDate($event);

        $conditions = $this->evaluateConditions($event, $today);
        $hiddenIds = EventNoticeHidden::query()
            ->where('event', $event->id)
            ->pluck('notice')
            ->map(fn ($id) => (int) $id)
            ->all();
        $hiddenSet = array_fill_keys($hiddenIds, true);

        $catalog = MNotice::query()
            ->with('helpScreen')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $redDot = [];
        $time = [];
        $restoreAvailable = false;

        foreach ($catalog as $row) {
            if ($row->kind === 'red_dot') {
                foreach ($this->instantiateRedDot($row, $event, $conditions) as $message) {
                    $redDot[] = $message;
                }

                continue;
            }

            if ($row->kind !== 'time') {
                continue;
            }

            if (! $this->inTimeWindow($row, $today, $eventDate)) {
                continue;
            }

            // A time notice with a condition only shows while that condition holds.
            if ($row->condition_key && ! ($conditions[$row->condition_key] ?? false)) {
                continue;
            }

            if (isset($hiddenSet[(int) $row->id])) {
                $restoreAvailable = true;

                continue;
            }

            $time[] = $this->singletonMessage($row, hideable: true);
        }

        usort($redDot, fn (array $a, array $b) => $this->sortMessages($a, $b, $catalog));
        usort($time, fn (array $a, array $b) => $this->sortMessages($a, $b, $catalog));

        return [
            'messages' => array_values(array_merge($redDot, $time)),
            'dots' => $this->dots($event, $conditions),
            'restore_available' => $restoreAvailable,
        ];
    }

    /**
     * The menu dot at Teamdaten for the admin cockpit: registration changes, teams missing in a qualification or
     * the finale, incomplete teams after the deadline, or missing order answers. Null when DRAHT did not answer and nothing else is red.
     */
    public function teamDot(Event $event, ?Carbon $today = null): ?bool
    {
        $today = ($today ?? Carbon::today(config('app.timezone')))->copy()->startOfDay();
        $event->loadMissing('programs.firstProgram');
        $programs = $event->programs;

        try {
            // Unlike show(), looking at an event here must not detach programs.
            $draht = app(DrahtController::class)->fetchScheduleData($event, false)['data'];
        } catch (\Throwable $e) {
            Log::error('NoticeService DRAHT fetch failed for event '.$event->id.': '.$e->getMessage());

            return null;
        }

        $plan = DB::table('plan')->where('event', $event->id)->first();
        $countsOff = $this->registrationCountsOff($event, $this->scheduleCountsByProgram($event, $plan, $draht));

        $answered = true;
        foreach ($programs as $program) {
            $row = collect($draht['programs'] ?? [])->firstWhere('first_program', $program->first_program);
            if ($program->draht_id && $row !== null && $row['scheduledata'] === null) {
                $answered = false;

                continue;
            }
            if (($countsOff[$this->programCompact((string) $program->name)] ?? false)
                || $this->programHasDiscrepancy($event, $program, $draht)) {
                return true; // The people request is slow, so it is skipped once the answer is clear.
            }
        }

        $event->setRelation('programs', $programs);
        $people = $this->peopleByProgram($event);
        if ($this->incompleteTeamsAfterDeadline($event, $plan, $people, $today) > 0
            || EventOrderSummary::openAnswers($event, $this->peopleCountByTeam($event, $people))['teams']) {
            return true;
        }

        foreach ($programs as $program) {
            if ($program->draht_id && $people[$this->programCompact((string) $program->name)]['data'] === null) {
                $answered = false;
            }
        }

        return $answered ? false : null;
    }

    public function hide(Event $event, MNotice $notice): void
    {
        if ($notice->kind === 'red_dot') {
            abort(403, 'Red-dot notices cannot be hidden.');
        }

        EventNoticeHidden::query()->firstOrCreate([
            'event' => $event->id,
            'notice' => $notice->id,
        ]);
    }

    public function restore(Event $event): void
    {
        EventNoticeHidden::query()->where('event', $event->id)->delete();
    }

    /**
     * @return array{
     *     teams_by_program: array<string, bool>,
     *     teams_meta: array<string, array{slug: string, display: string, name: string}>,
     *     schedule_counts: bool,
     *     schedule_counts_by_program: array<string, bool>,
     *     rooms_activities: bool,
     *     event_day: bool,
     *     rooms_teams: bool,
     *     staffing_below_min: array<string, string>,
     *     staffing_surplus: bool,
     *     schedule_counts_detail: array<string, array{planned: int, registered: int, expected: int}>,
     *     registration_counts_by_program: array<string, bool>,
     *     team_data_incomplete: int,
     *     team_data_no_deadline: bool,
     *     volunteer_inquiries_pending: bool,
     *     orders_missing: array{teams: bool, helpers: bool}
     * }
     */
    private function evaluateConditions(Event $event, Carbon $today): array
    {
        $plan = DB::table('plan')->where('event', $event->id)->first();
        $draht = $this->drahtData($event);
        $people = $this->peopleByProgram($event);

        $teamsByProgram = [];
        $teamsMeta = [];
        foreach ($event->programs as $program) {
            $name = (string) $program->name;
            $compact = $this->programCompact($name);
            $teamsMeta[$compact] = [
                'slug' => $this->programSlug($name),
                'display' => ProgramCatalog::displayName($name, $name),
                'name' => $name,
            ];
            $teamsByProgram[$compact] = $this->programHasDiscrepancy($event, $program, $draht);
        }
        $countsDetail = $this->scheduleCountsByProgram($event, $plan, $draht);
        $countsByProgram = array_map(
            fn (array $counts) => $counts['planned'] !== $counts['expected'],
            $countsDetail,
        );

        return [
            'schedule_counts_detail' => $countsDetail,
            'registration_counts_by_program' => $this->registrationCountsOff($event, $countsDetail),
            'team_data_incomplete' => $this->incompleteTeamsAfterDeadline($event, $plan, $people, $today),
            'team_data_no_deadline' => $this->noTeamDataDeadline($people),
            'teams_by_program' => $teamsByProgram,
            'teams_meta' => $teamsMeta,
            'schedule_counts' => in_array(true, $countsByProgram, true),
            'schedule_counts_by_program' => $countsByProgram,
            'rooms_activities' => ! $this->roomsActivitiesOk($plan),
            'rooms_teams' => ! $this->roomsTeamsOk($event, $plan),
            'staffing_below_min' => $this->staffingBelowMinScopes($event),
            'staffing_surplus' => $this->hasStaffingSurplus((int) $event->id),
            'volunteer_inquiries_pending' => $this->hasPendingVolunteerInquiries((int) $event->id),
            'orders_missing' => EventOrderSummary::openAnswers($event, $this->peopleCountByTeam($event, $people)),
            'event_day' => $this->eventDate($event)?->equalTo($today) ?? false,
        ];
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<array<string, mixed>>
     */
    private function instantiateRedDot(MNotice $row, Event $event, array $conditions): array
    {
        $key = (string) ($row->condition_key ?: $row->key);

        return match ($key) {
            'teams_discrepancy' => $this->teamsMessages($row, $conditions),
            'schedule_counts' => $this->scheduleCountsMessages($row, $conditions),
            'registration_counts' => $this->perProgramMessages(
                $row,
                $conditions['registration_counts_by_program'] ?? [],
                $conditions,
                $this->countPlaceholders($conditions),
            ),
            'team_data_incomplete' => $this->teamDataIncompleteMessages($row, $conditions),
            'rooms_activities' => ($conditions['rooms_activities'] ?? false)
                ? [$this->singletonMessage($row, hideable: false)]
                : [],
            'rooms_teams' => ($conditions['rooms_teams'] ?? false)
                ? [$this->singletonMessage($row, hideable: false)]
                : [],
            'staffing_below_min' => $this->staffingBelowMinMessages($row, $conditions),
            'staffing_surplus' => ($conditions['staffing_surplus'] ?? false)
                ? [$this->singletonMessage($row, hideable: false)]
                : [],
            'volunteer_inquiries_pending' => ($conditions['volunteer_inquiries_pending'] ?? false)
                ? [$this->singletonMessage($row, hideable: false)]
                : [],
            'orders_missing_teams' => ($conditions['orders_missing']['teams'] ?? false)
                ? [$this->singletonMessage($row, hideable: false)]
                : [],
            'orders_missing_helpers' => ($conditions['orders_missing']['helpers'] ?? false)
                ? [$this->singletonMessage($row, hideable: false)]
                : [],
            'event_day' => ($conditions['event_day'] ?? false)
                ? [$this->singletonMessage($row, hideable: false)]
                : [],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<array<string, mixed>>
     */
    private function teamsMessages(MNotice $row, array $conditions): array
    {
        return $this->perProgramMessages($row, $conditions['teams_by_program'] ?? [], $conditions);
    }

    /**
     * One notice per program on the per-program teams screen, else one for the whole event.
     *
     * @param  array<string, mixed>  $conditions
     * @return list<array<string, mixed>>
     */
    private function scheduleCountsMessages(MNotice $row, array $conditions): array
    {
        if ($this->isPerProgramScreen($row)) {
            return $this->perProgramMessages(
                $row,
                $conditions['schedule_counts_by_program'] ?? [],
                $conditions,
                $this->countPlaceholders($conditions),
            );
        }

        return ($conditions['schedule_counts'] ?? false)
            ? [$this->singletonMessage($row, hideable: false)]
            : [];
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return array<string, array<string, string>> program compact => {placeholder} => value
     */
    private function countPlaceholders(array $conditions): array
    {
        return array_map(fn (array $counts) => [
            '{planned}' => (string) $counts['planned'],
            '{registered}' => (string) $counts['registered'],
        ], $conditions['schedule_counts_detail'] ?? []);
    }

    private function isPerProgramScreen(MNotice $row): bool
    {
        return $row->helpScreen?->route_path === '/plan/teams/:program';
    }

    /**
     * @param  array<string, bool>  $byProgram
     * @param  array<string, mixed>  $conditions
     * @param  array<string, array<string, string>>  $placeholders  program compact => extra {placeholder} => value
     * @return list<array<string, mixed>>
     */
    private function perProgramMessages(MNotice $row, array $byProgram, array $conditions, array $placeholders = []): array
    {
        $messages = [];
        $meta = $conditions['teams_meta'] ?? [];
        // Only the per-program screen has a program in its path; any other screen uses its own route.
        $perProgramScreen = $this->isPerProgramScreen($row);

        foreach ($byProgram as $compact => $on) {
            if (! $on) {
                continue;
            }
            $info = $meta[$compact] ?? ['slug' => $compact, 'display' => $compact, 'name' => $compact];
            $messages[] = $this->message($row, [
                'id' => $row->id.':'.$compact,
                'body' => strtr((string) $row->body, ['{program}' => (string) $info['display']] + ($placeholders[$compact] ?? [])),
                'jump_path' => $perProgramScreen ? '/plan/teams/'.$info['slug'] : null,
                'hideable' => false,
                'program' => $info['slug'],
                'scope' => null,
            ]);
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<array<string, mixed>>
     */
    private function staffingBelowMinMessages(MNotice $row, array $conditions): array
    {
        $messages = [];
        $scopes = $conditions['staffing_below_min'] ?? [];
        foreach ($scopes as $scopeKey => $label) {
            $messages[] = $this->message($row, [
                'id' => $row->id.':'.$scopeKey,
                'body' => str_replace('{scope}', (string) $label, (string) $row->body),
                'hideable' => false,
                'program' => null,
                'scope' => (string) $scopeKey,
            ]);
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<array<string, mixed>>
     */
    private function teamDataIncompleteMessages(MNotice $row, array $conditions): array
    {
        $count = (int) ($conditions['team_data_incomplete'] ?? 0);
        if ($count <= 0) {
            return [];
        }

        return [$this->message($row, [
            'body' => str_replace('{teams}', $count === 1 ? '1 Team' : $count.' Teams', (string) $row->body),
            'hideable' => false,
            'program' => null,
            'scope' => null,
        ])];
    }

    private function singletonMessage(MNotice $row, bool $hideable): array
    {
        return $this->message($row, [
            'id' => (string) $row->id,
            'body' => (string) $row->body,
            'hideable' => $hideable,
            'program' => null,
            'scope' => null,
        ]);
    }

    /**
     * @param  array{id?: string, body?: string, jump_path?: string, hideable: bool, program: ?string, scope: ?string}  $override
     * @return array<string, mixed>
     */
    private function message(MNotice $row, array $override): array
    {
        $screen = $row->helpScreen;

        return [
            'id' => $override['id'] ?? (string) $row->id,
            'notice_id' => (int) $row->id,
            'kind' => $row->kind,
            'key' => $row->key,
            'condition_key' => $row->condition_key,
            'body' => $override['body'] ?? (string) $row->body,
            'screen_key' => $screen?->key,
            'jump_path' => $override['jump_path'] ?? ($screen?->route_path ?: null),
            'hideable' => $override['hideable'],
            'program' => $override['program'],
            'scope' => $override['scope'],
        ];
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return array<string, mixed>
     */
    private function dots(Event $event, array $conditions): array
    {
        $teamsByProgram = [];
        $countsByProgram = [];
        foreach ($event->programs as $program) {
            $compact = $this->programCompact((string) $program->name);
            $teamsByProgram[$compact] = (bool) ($conditions['teams_by_program'][$compact] ?? false);
            $countsByProgram[$compact] = (bool) ($conditions['schedule_counts_by_program'][$compact] ?? false);
        }

        $roomsActivities = (bool) ($conditions['rooms_activities'] ?? false);
        $roomsTeams = (bool) ($conditions['rooms_teams'] ?? false);
        $belowMin = $conditions['staffing_below_min'] ?? [];
        $surplus = (bool) ($conditions['staffing_surplus'] ?? false);

        return [
            'schedule' => (bool) ($conditions['schedule_counts'] ?? false),
            'rooms' => $roomsActivities || $roomsTeams,
            'rooms_activities' => $roomsActivities,
            'rooms_teams' => $roomsTeams,
            'volunteers_staffing' => $belowMin !== [] || $surplus,
            'teams_by_program' => $teamsByProgram,
            'schedule_counts_by_program' => $countsByProgram,
            'registration_counts' => in_array(true, $conditions['registration_counts_by_program'] ?? [], true),
            'team_data' => (int) ($conditions['team_data_incomplete'] ?? 0) > 0,
            'volunteer_inquiries' => (bool) ($conditions['volunteer_inquiries_pending'] ?? false),
            'orders_teams' => (bool) ($conditions['orders_missing']['teams'] ?? false),
            'orders_helpers' => (bool) ($conditions['orders_missing']['helpers'] ?? false),
            'event_day' => (bool) ($conditions['event_day'] ?? false),
        ];
    }

    private function inTimeWindow(MNotice $row, Carbon $today, ?Carbon $eventDate): bool
    {
        if ($row->time_mode === 'absolute') {
            if ($row->abs_start === null || $row->abs_end === null) {
                return false;
            }
            $start = Carbon::parse($row->abs_start, config('app.timezone'))->startOfDay();
            $end = Carbon::parse($row->abs_end, config('app.timezone'))->startOfDay();

            return $today->gte($start) && $today->lte($end);
        }

        if ($row->time_mode === 'relative') {
            if ($eventDate === null || $row->rel_start_days === null || $row->rel_end_days === null) {
                return false;
            }
            $start = $eventDate->copy()->addDays((int) $row->rel_start_days);
            $end = $eventDate->copy()->addDays((int) $row->rel_end_days);

            return $today->gte($start) && $today->lte($end);
        }

        return false;
    }

    private function eventDate(Event $event): ?Carbon
    {
        if (! $event->date) {
            return null;
        }

        return Carbon::parse($event->date, config('app.timezone'))->startOfDay();
    }

    private function drahtData(Event $event): array
    {
        try {
            $response = app(DrahtController::class)->show($event);
            $data = $response->getData(true);

            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            Log::error('NoticeService DRAHT fetch failed for event '.$event->id.': '.$e->getMessage());

            return ['programs' => []];
        }
    }

    /**
     * DRAHT people data (coaches, completeness, deadlines) per program; data is null when DRAHT gave none.
     *
     * @return array<string, array{first_program: int, data: array<string, mixed>|null}>
     */
    private function peopleByProgram(Event $event): array
    {
        $result = [];
        foreach ($event->programs as $program) {
            $compact = $this->programCompact((string) $program->name);
            $drahtId = (int) ($program->draht_id ?? 0);
            $data = null;
            if ($drahtId > 0) {
                try {
                    $response = app(DrahtController::class)->getPeople($drahtId);
                    if ($response->getStatusCode() === 200) {
                        $payload = $response->getData(true);
                        $data = is_array($payload) ? $payload : null;
                    }
                } catch (\Throwable $e) {
                    Log::error('NoticeService DRAHT people fetch failed for event '.$event->id.': '.$e->getMessage());
                }
            }
            $result[$compact] = ['first_program' => (int) $program->first_program, 'data' => $data];
        }

        return $result;
    }

    /**
     * Team entries of a DRAHT people payload, keyed by team number (team_number_hot).
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function peopleTeams(array $data): array
    {
        $teams = [];
        foreach ($data as $key => $team) {
            if (! is_array($team) || (int) $key <= 0) {
                continue;
            }
            $teams[(int) $key] = $team;
        }

        return $teams;
    }

    /**
     * Coaches and team members per team; teams DRAHT does not know are left out.
     *
     * @param  array<string, array{first_program: int, data: array<string, mixed>|null}>  $people
     * @return array<int, int> team.id => number of people
     */
    private function peopleCountByTeam(Event $event, array $people): array
    {
        $teams = DB::table('team')->where('event', $event->id)->get(['id', 'first_program', 'team_number_hot']);
        $counts = [];
        foreach ($people as $entry) {
            if (! is_array($entry['data'])) {
                continue;
            }
            $peopleTeams = $this->peopleTeams($entry['data']);
            foreach ($teams->where('first_program', $entry['first_program']) as $team) {
                $teamData = $peopleTeams[(int) $team->team_number_hot] ?? null;
                if ($teamData === null) {
                    continue;
                }
                $coaches = is_array($teamData['coaches'] ?? null) ? count($teamData['coaches']) : 0;
                $counts[(int) $team->id] = $coaches + count(TeamPlayers::serializeList($teamData['players'] ?? null));
            }
        }

        return $counts;
    }

    /**
     * Teams whose coach has not yet clicked "Teamdaten vollständig" in JOIN although the deadline has passed.
     * No-show teams don't count.
     *
     * @param  array<string, array{first_program: int, data: array<string, mixed>|null}>  $people
     */
    private function incompleteTeamsAfterDeadline(Event $event, mixed $plan, array $people, Carbon $today): int
    {
        $noshow = [];
        if ($plan) {
            $noshow = DB::table('team_plan')
                ->where('plan', $plan->id)
                ->where('noshow', true)
                ->pluck('team')
                ->map(fn ($id) => (int) $id)
                ->flip()
                ->all();
        }

        $count = 0;
        foreach ($people as $entry) {
            $data = $entry['data'];
            $deadline = is_array($data) ? ($data['team_data_deadline'] ?? null) : null;
            if (! is_string($deadline) || $deadline === '') {
                continue;
            }
            if ($today->lte(Carbon::parse($deadline, config('app.timezone'))->startOfDay())) {
                continue;
            }

            $peopleTeams = $this->peopleTeams($data);
            $teams = DB::table('team')
                ->where('event', $event->id)
                ->where('first_program', $entry['first_program'])
                ->get(['id', 'team_number_hot']);
            foreach ($teams as $team) {
                if (isset($noshow[(int) $team->id])) {
                    continue;
                }
                $teamData = $peopleTeams[(int) $team->team_number_hot] ?? null;
                if (is_array($teamData) && array_key_exists('players_complete', $teamData) && ! $teamData['players_complete']) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * DRAHT answered for at least one program and none of them has a team data deadline yet.
     *
     * @param  array<string, array{first_program: int, data: array<string, mixed>|null}>  $people
     */
    private function noTeamDataDeadline(array $people): bool
    {
        $answered = array_filter($people, fn (array $entry) => is_array($entry['data']));
        if ($answered === []) {
            return false;
        }
        foreach ($answered as $entry) {
            $deadline = $entry['data']['team_data_deadline'] ?? null;
            if (is_string($deadline) && $deadline !== '') {
                return false;
            }
        }

        return true;
    }

    private function programHasDiscrepancy(Event $event, $program, array $draht): bool
    {
        $localTeams = $this->normalizeTeamList(
            DB::table('team')
                ->where('event', $event->id)
                ->where('first_program', $program->first_program)
                ->get(['team_number_hot', 'name'])
                ->map(fn ($row) => ['team_number_hot' => $row->team_number_hot, 'name' => $row->name])
                ->all()
        );

        $drahtProgram = collect($draht['programs'] ?? [])
            ->first(function ($row) use ($program) {
                if ((int) ($row['first_program'] ?? 0) === (int) $program->first_program) {
                    return true;
                }

                return strcasecmp((string) ($row['name'] ?? ''), (string) $program->name) === 0;
            });

        $drahtTeams = $this->normalizeTeamList($drahtProgram['teams'] ?? []);

        return $this->hasDiscrepancy($localTeams, $drahtTeams);
    }

    private function normalizeTeamList(mixed $teams): array
    {
        if (! is_array($teams)) {
            return [];
        }

        $isList = array_is_list($teams);
        $items = $isList ? $teams : array_values($teams);

        return array_values(array_filter($items, fn ($team) => is_array($team)));
    }

    private function hasDiscrepancy(array $localTeams, array $drahtTeams): bool
    {
        $normalizeTeamNumber = function ($num) {
            if ($num == null || $num === '' || $num === 0) {
                return null;
            }
            $normalized = (int) $num;

            return ($normalized === 0) ? null : $normalized;
        };

        $localMap = [];
        foreach ($localTeams as $team) {
            $num = $normalizeTeamNumber($team['team_number_hot'] ?? null);
            if ($num != null) {
                $localMap[$num] = $team;
            }
        }

        $drahtMap = [];
        foreach ($drahtTeams as $team) {
            $num = $normalizeTeamNumber($team['ref'] ?? $team['number'] ?? null);
            if ($num != null) {
                $drahtMap[$num] = $team;
            }
        }

        $allNumbers = array_unique(array_merge(array_keys($localMap), array_keys($drahtMap)));
        foreach ($allNumbers as $number) {
            $local = $localMap[$number] ?? null;
            $draht = $drahtMap[$number] ?? null;
            if ($local && $draht && ($local['name'] ?? '') !== ($draht['name'] ?? '')) {
                return true;
            }
            if ($draht && ! $local) {
                return true;
            }
            if ($local && ! $draht) {
                return true;
            }
        }

        return false;
    }

    /**
     * Planned team count (plan parameter), registered teams and the count the plan has to match, per program.
     *
     * @return array<string, array{planned: int, registered: int, expected: int}> program compact => team counts
     */
    private function scheduleCountsByProgram(Event $event, mixed $plan, array $draht): array
    {
        if (! $plan) {
            return [];
        }

        $planned = ExpectedTeamCount::planned((int) $plan->id);

        $drahtPrograms = collect($draht['programs'] ?? []);
        $byProgram = [];
        foreach ($event->programs as $program) {
            $name = (string) $program->name;
            if (strcasecmp($name, ProgramCatalog::EXPLORE) === 0) {
                $param = 'e_teams';
                $match = fn ($p) => strcasecmp((string) ($p['name'] ?? ''), ProgramCatalog::EXPLORE) === 0;
            } elseif (strcasecmp($name, ProgramCatalog::CHALLENGE) === 0) {
                $param = 'c_teams';
                $match = fn ($p) => strcasecmp((string) ($p['name'] ?? ''), ProgramCatalog::CHALLENGE) === 0;
            } elseif (ProgramCatalog::isFuture($name)) {
                $param = 'f8_teams';
                $match = fn ($p) => ProgramCatalog::isFuture($p['name'] ?? null);
            } else {
                continue;
            }
            $row = $drahtPrograms->first($match);
            $byProgram[$this->programCompact($name)] = [
                'planned' => $planned[$param] ?? 0,
                'registered' => ExpectedTeamCount::registered($row),
                'expected' => ExpectedTeamCount::for($event, $row),
            ];
        }

        return $byProgram;
    }

    /**
     * Where the schedule follows the capacity, its dot says nothing about the registration. So Teamdaten compares
     * the plan with the registered teams there. Everywhere else the schedule dot already does.
     *
     * @param  array<string, array{planned: int, registered: int, expected: int}>  $counts
     * @return array<string, bool> program compact => planned and registered teams differ
     */
    private function registrationCountsOff(Event $event, array $counts): array
    {
        $off = [];
        foreach ($event->programs as $program) {
            $row = $counts[$this->programCompact((string) $program->name)] ?? null;
            if ($row !== null && ExpectedTeamCount::usesCapacity($event, $program->name)) {
                $off[$this->programCompact((string) $program->name)] = $row['planned'] !== $row['registered'];
            }
        }

        return $off;
    }

    private function roomsActivitiesOk(mixed $plan): bool
    {
        if (! $plan) {
            return false;
        }

        try {
            $response = app(PlanRoomTypeController::class)->unmappedRoomTypes((int) $plan->id);
            $unmapped = $response->getData(true);

            return empty($unmapped);
        } catch (\Throwable $e) {
            Log::error('NoticeService room activity mapping failed: '.$e->getMessage());

            return false;
        }
    }

    private function roomsTeamsOk(Event $event, mixed $plan): bool
    {
        if (! $plan) {
            return false;
        }

        foreach ($event->programs as $program) {
            $teams = DB::table('team')
                ->leftJoin('team_plan', function ($join) use ($plan) {
                    $join->on('team.id', '=', 'team_plan.team')
                        ->where('team_plan.plan', '=', $plan->id);
                })
                ->where('team.event', $event->id)
                ->where('team.first_program', $program->first_program)
                ->select('team.id', 'team_plan.room')
                ->get();

            $withoutRoom = $teams->whereNull('room')->count();
            if (! $teams->isEmpty() && $withoutRoom > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function staffingBelowMinScopes(Event $event): array
    {
        $programIds = $event->programs
            ->pluck('first_program')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $summary = $this->staffingSync->summaryByScope((int) $event->id, $programIds);
        $scopes = [];
        foreach ($summary as $row) {
            if ((int) ($row['missing_min'] ?? 0) <= 0) {
                continue;
            }
            $key = (string) $row['key'];
            $scopes[$key] = $this->scopeLabel($key, $event);
        }

        return $scopes;
    }

    /** HERO inquiries for an open role that nobody has accepted or declined yet. */
    private function hasPendingVolunteerInquiries(int $eventId): bool
    {
        return VolunteerInquiry::query()
            ->where('event', $eventId)
            ->where('status', VolunteerInquiry::STATUS_PENDING)
            ->exists();
    }

    private function hasStaffingSurplus(int $eventId): bool
    {
        $roles = \App\Models\EventStaffingRole::query()
            ->where('event', $eventId)
            ->with(['groups.assignments', 'assignments'])
            ->get();

        if ($roles->isEmpty()) {
            return false;
        }

        foreach ($roles as $role) {
            if ($role->isGrouped()) {
                foreach ($role->groups as $group) {
                    if ($group->surplus && $group->assignments->count() > 0) {
                        return true;
                    }
                }

                continue;
            }
            if ($role->surplus && $role->assignments->count() > 0) {
                return true;
            }
        }

        return false;
    }

    private function scopeLabel(string $scopeKey, Event $event): string
    {
        if ($scopeKey === 'cross') {
            return 'Übergreifend';
        }
        if ($scopeKey === 'local') {
            return 'Zusätzlich';
        }
        if (str_starts_with($scopeKey, 'program:')) {
            $id = (int) substr($scopeKey, strlen('program:'));
            $program = $event->programs->firstWhere('first_program', $id);
            $name = (string) ($program?->name ?? '');

            return ProgramCatalog::displayName($name !== '' ? $name : $id, $name);
        }

        return $scopeKey;
    }

    private function programSlug(?string $name): string
    {
        return str_replace('-', '_', strtolower((string) $name));
    }

    private function programCompact(?string $name): string
    {
        return str_replace('_', '', $this->programSlug($name));
    }

    /**
     * @param  \Illuminate\Support\Collection<int, MNotice>  $catalog
     */
    private function sortMessages(array $a, array $b, $catalog): int
    {
        $orderA = (int) ($catalog->firstWhere('id', $a['notice_id'])?->sort_order ?? 0);
        $orderB = (int) ($catalog->firstWhere('id', $b['notice_id'])?->sort_order ?? 0);
        if ($orderA !== $orderB) {
            return $orderA <=> $orderB;
        }

        return ((int) $a['notice_id']) <=> ((int) $b['notice_id']);
    }
}

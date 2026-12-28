<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Support\PlanParameter;
use App\Support\QualityTeamActivityGroups;
use App\Support\VolunteerFit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The team that fills the empty place of a match without being scored (odd team count).
 *
 * It is written to match.volunteer_team and to activity.volunteer_team of the match and its robot check or
 * alliance talk. table_1_team / table_2_team keep 0, so nothing scores the match by accident.
 * Outputs get the team from ActivityFetcherService once publication.volunteer_public is on.
 */
class VolunteerTeams
{
    /** Added to the team name wherever an output names it. */
    public const SUFFIX = ' (ohne Wertung)';

    private const CODES = [
        FirstProgram::CHALLENGE->value => [
            'jury' => ['j_with_team', 'lc_with_team'], 'match' => 'r_match', 'before' => 'r_check', 'prefix' => 'c',
        ],
        FirstProgram::FUTURE_8->value => [
            'jury' => ['f8_j_with_team'], 'match' => 'f8_r_match', 'before' => 'f8_r_alliance', 'prefix' => 'f8',
        ],
    ];

    /** Look for a team for every empty place of the plan. Replaces what was there, also a choice by hand. */
    public function assign(int $planId): void
    {
        foreach (array_keys(self::CODES) as $program) {
            $schedule = $this->schedule($planId, $program);
            [$ratings, $teams] = $this->proposals($schedule);
            foreach ($schedule['places'] as $matchId => $place) {
                $team = $teams[$matchId] ?? null;
                $this->store($matchId, $place, $team, $team === null ? VolunteerFit::NONE : $ratings[$matchId][$team]['fit']);
            }
        }
    }

    /**
     * All empty places by program, in the order of the rounds, with what assign() would propose right now.
     * Programs without an empty place are left out. Teams are numbers in the plan.
     *
     * @return array<int, array{teams: list<int>, places: list<array{match: int, round: int, opponent: int, possible: list<int>, proposal: int|null}>}>
     */
    public function overview(int $planId): array
    {
        $overview = [];
        foreach (array_keys(self::CODES) as $program) {
            $schedule = $this->schedule($planId, $program);
            if ($schedule['places'] === []) {
                continue;
            }
            [$ratings, $teams] = $this->proposals($schedule);
            $places = [];
            foreach ($schedule['places'] as $matchId => $place) {
                $places[] = [
                    'match' => $matchId,
                    'round' => $place['round'],
                    'opponent' => $place['opponent'],
                    'possible' => array_keys($ratings[$matchId]),
                    'proposal' => $teams[$matchId] ?? null,
                ];
            }
            usort($places, static fn ($a, $b) => $a['round'] <=> $b['round']);
            $numbers = array_keys($schedule['matches']);
            sort($numbers);
            $overview[$program] = ['teams' => $numbers, 'places' => $places];
        }

        return $overview;
    }

    /**
     * The empty places nobody is named for: no team chosen, or the team is not released yet (publication.volunteer_public).
     * For the visitors' "volunteers wanted" line, in the order of the program and time. Times are as stored.
     *
     * @return list<array{program: int, round: int, check_start: ?string, start: string, end: string, table: int, opponent: int, activities: list<int>}>
     */
    public function openPlaces(int $planId): array
    {
        $public = $this->isPublic($planId);
        $open = [];
        foreach (array_keys(self::CODES) as $program) {
            $schedule = $this->schedule($planId, $program);
            if ($schedule['places'] === []) {
                continue;
            }
            $matchCode = self::CODES[$program]['match'];
            $matches = DB::table('match')->whereIn('id', array_keys($schedule['places']))->get()->keyBy('id');
            $ids = array_merge(...array_column($schedule['places'], 'activities'));
            $activities = DB::table('activity as a')
                ->join('m_activity_type_detail as atd', 'atd.id', '=', 'a.activity_type_detail')
                ->whereIn('a.id', $ids)
                ->get(['a.id', 'a.start', 'a.end', 'a.table_1', 'a.table_1_team', 'a.table_2', 'a.table_2_team', 'atd.code'])
                ->keyBy('id');

            foreach ($schedule['places'] as $matchId => $place) {
                $match = $matches->get($matchId);
                if ($match === null || ($public && (int) $match->volunteer_team >= 1)) {
                    continue;
                }
                $game = null;
                $check = null;
                foreach ($place['activities'] as $id) {
                    $row = $activities->get($id);
                    if ($row === null) {
                        continue;
                    }
                    $row->code === $matchCode ? $game = $row : $check = $row;
                }
                if ($game === null) {
                    continue;
                }
                $open[] = [
                    'program' => $program,
                    'round' => $place['round'],
                    'check_start' => $check->start ?? null,
                    'start' => $game->start,
                    'end' => $game->end,
                    // The volunteer plays on the side without a team.
                    'table' => (int) ($game->table_1_team !== null && (int) $game->table_1_team === 0 ? $game->table_1 : $game->table_2),
                    'opponent' => $place['opponent'],
                    'activities' => $place['activities'],
                ];
            }
        }
        usort($open, static fn (array $a, array $b) => [$a['program'], $a['start']] <=> [$b['program'], $b['start']]);

        return $open;
    }

    /**
     * All teams that could fill the empty place, best first.
     *
     * @return array<int, array{fit: string, missing: int}> by team number in the plan
     */
    public function candidates(int $matchId): array
    {
        [$schedule, $place] = $this->placeOf($matchId);

        return $place === null ? [] : $this->ratings($schedule, $place);
    }

    /**
     * A choice by hand; null leaves the place empty.
     *
     * @throws \InvalidArgumentException when the match has no empty place or the team cannot play there
     */
    public function set(int $matchId, ?int $team): void
    {
        [$schedule, $place] = $this->placeOf($matchId);
        if ($place === null) {
            throw new \InvalidArgumentException('In diesem Match ist kein Platz frei.');
        }
        $rating = $team === null ? null : ($this->ratings($schedule, $place)[$team] ?? null);
        if ($team !== null && $rating === null) {
            throw new \InvalidArgumentException('Dieses Team kann hier nicht spielen.');
        }
        $this->store($matchId, $place, $team, $rating['fit'] ?? VolunteerFit::NONE);
    }

    /** Whether outputs may name the teams; follows the latest publication of the event. */
    public function isPublic(int $planId): bool
    {
        return (bool) DB::table('publication')
            ->where('event', DB::table('plan')->where('id', $planId)->value('event'))
            ->orderByDesc('last_change')
            ->orderByDesc('id')
            ->value('volunteer_public');
    }

    /**
     * Best team per place; among equally good ones a different team each time if possible.
     *
     * @param  array<int, array<int, array{fit: string, missing: int}>>  $ratings  by place and team, best first
     * @return array<int, int> team by place
     */
    public static function spread(array $ratings): array
    {
        $best = [];
        foreach ($ratings as $place => $teams) {
            $top = $teams === [] ? null : VolunteerFit::rank(reset($teams));
            $best[$place] = array_keys(array_filter($teams, static fn ($rating) => VolunteerFit::rank($rating) === $top));
        }

        $placeOf = [];
        $find = function (int $place, array &$tried) use (&$find, &$placeOf, $best): bool {
            foreach ($best[$place] as $team) {
                if (isset($tried[$team])) {
                    continue;
                }
                $tried[$team] = true;
                if (! isset($placeOf[$team]) || $find($placeOf[$team], $tried)) {
                    $placeOf[$team] = $place;

                    return true;
                }
            }

            return false;
        };
        foreach (array_keys($best) as $place) {
            $tried = [];
            $find($place, $tried);
        }

        $teamOf = array_flip($placeOf);
        $used = array_fill_keys($teamOf, 1);
        foreach ($best as $place => $teams) {
            if (isset($teamOf[$place]) || $teams === []) {
                continue;
            }
            // Someone has to play twice: whoever has played least so far.
            usort($teams, static fn ($a, $b) => ($used[$a] ?? 0) <=> ($used[$b] ?? 0));
            $teamOf[$place] = $teams[0];
            $used[$teams[0]] = ($used[$teams[0]] ?? 0) + 1;
        }

        return $teamOf;
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @return array{0: array<int, array<int, array{fit: string, missing: int}>>, 1: array<int, int>} ratings and team by match
     */
    private function proposals(array $schedule): array
    {
        $ratings = array_map(fn (array $place) => $this->ratings($schedule, $place), $schedule['places']);

        return [$ratings, self::spread($ratings)];
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @param  array{round: int, opponent: int, time: array{0: int, 1: int}, activities: list<int>}  $place
     * @return array<int, array{fit: string, missing: int}>
     */
    private function ratings(array $schedule, array $place): array
    {
        $ratings = [];
        foreach ($schedule['matches'] as $team => $matches) {
            if ($team === $place['opponent'] || in_array($team, $schedule['noshow'], true)) {
                continue;
            }
            $rating = $schedule['fit']->rate($place['time'], $place['round'], $schedule['jury'][$team] ?? [], $matches);
            if ($rating['fit'] !== VolunteerFit::NONE) {
                $ratings[$team] = $rating;
            }
        }
        ksort($ratings);
        uasort($ratings, static fn ($a, $b) => VolunteerFit::rank($a) <=> VolunteerFit::rank($b));

        return $ratings;
    }

    /**
     * When matches and jury happen in a plan with an odd team count, for the search of match plans.
     *
     * @return array{fit: VolunteerFit, jury: array<int, list<array{0: int, 1: int}>>, times: array<int, array<int, array{0: int, 1: int}>>}|null
     *                                                                                                                                            times by round and match_no
     */
    public function timetable(int $planId, int $program): ?array
    {
        $schedule = $this->schedule($planId, $program);

        return $schedule['fit'] === null
            ? null
            : ['fit' => $schedule['fit'], 'jury' => $schedule['jury'], 'times' => $schedule['times']];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>|null} */
    private function placeOf(int $matchId): array
    {
        $match = DB::table('match')->where('id', $matchId)->first();
        if ($match === null || ! isset(self::CODES[(int) $match->first_program])) {
            return [[], null];
        }
        $schedule = $this->schedule((int) $match->plan, (int) $match->first_program);

        return [$schedule, $schedule['places'][$matchId] ?? null];
    }

    /** @param  array{activities: list<int>}  $place */
    private function store(int $matchId, array $place, ?int $team, string $fit): void
    {
        DB::table('match')->where('id', $matchId)->update(['volunteer_team' => $team, 'volunteer_fit' => $fit]);
        DB::table('activity')->whereIn('id', $place['activities'])->update(['volunteer_team' => $team]);
    }

    /**
     * Busy times of every team and the empty places, from the activities of the plan.
     *
     * @return array{
     *   fit: ?VolunteerFit,
     *   noshow: list<int>,
     *   jury: array<int, list<array{0: int, 1: int}>>,
     *   matches: array<int, array<int, array{0: int, 1: int}>>,
     *   times: array<int, array<int, array{0: int, 1: int}>>,
     *   places: array<int, array{round: int, opponent: int, time: array{0: int, 1: int}, activities: list<int>}>
     * }
     */
    private function schedule(int $planId, int $program): array
    {
        $result = ['fit' => null, 'noshow' => [], 'jury' => [], 'matches' => [], 'times' => [], 'places' => []];

        $matches = DB::table('match')
            ->where('plan', $planId)
            ->where('first_program', $program)
            ->get()
            ->keyBy(fn ($match) => self::key((int) $match->round, $match));
        if (! $matches->contains(fn ($match) => self::opponent($match) !== null)) {
            return $result;
        }

        $codes = self::CODES[$program];
        $params = PlanParameter::load($planId);
        $transfer = (int) $params->get($codes['prefix'].'_duration_transfer');
        $result['fit'] = new VolunteerFit(
            $transfer,
            // Without the parameter (master data not updated yet) the full transfer time counts.
            (int) $params->get($codes['prefix'].'_duration_transfer_reduced', $transfer),
        );
        $result['noshow'] = $this->noshows($planId, $program);

        $activities = $this->activities($planId, $program);
        $before = $activities->where('code', $codes['before'])->values();
        foreach ($activities as $activity) {
            if (in_array($activity->code, $codes['jury'], true)) {
                $result['jury'][(int) $activity->jury_team][] = [self::minutes($activity->start), self::minutes($activity->end)];

                continue;
            }
            $round = self::round((string) $activity->group_code);
            if ($activity->code !== $codes['match'] || $round === null) {
                continue;
            }

            // The robot check or alliance talk right before belongs to the match.
            $check = $before->last(fn ($row) => $row->activity_group === $activity->activity_group
                && self::key($round, $row) === self::key($round, $activity)
                && $row->end <= $activity->start);
            $time = [self::minutes($check->start ?? $activity->start), self::minutes($activity->end)];

            foreach ([(int) $activity->table_1_team, (int) $activity->table_2_team] as $team) {
                if ($team > 0) {
                    $result['matches'][$team][$round] = $time;
                }
            }
            $match = $matches->get(self::key($round, $activity));
            if ($match === null) {
                continue;
            }
            $result['times'][$round][(int) $match->match_no] = $time;
            $opponent = self::opponent($match);
            if ($opponent !== null) {
                $result['places'][(int) $match->id] = [
                    'round' => $round,
                    'opponent' => $opponent,
                    'time' => $time,
                    'activities' => array_values(array_filter([$check->id ?? null, $activity->id])),
                ];
            }
        }

        return $result;
    }

    /** @return Collection<int, object> in time order */
    private function activities(int $planId, int $program): Collection
    {
        $codes = self::CODES[$program];

        return DB::table('activity as a')
            ->join('activity_group as ag', 'ag.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as atd', 'atd.id', '=', 'a.activity_type_detail')
            ->join('m_activity_type_detail as group_atd', 'group_atd.id', '=', 'ag.activity_type_detail')
            ->where('ag.plan', $planId)
            ->whereIn('group_atd.code', QualityTeamActivityGroups::fetch($program))
            ->whereIn('atd.code', [...$codes['jury'], $codes['match'], $codes['before']])
            ->orderBy('a.start')
            ->orderBy('a.id')
            ->get([
                'a.id', 'a.activity_group', 'a.start', 'a.end', 'a.jury_team',
                'a.table_1', 'a.table_1_team', 'a.table_2', 'a.table_2_team',
                'atd.code', 'group_atd.code as group_code',
            ]);
    }

    /** @return list<int> team numbers in the plan */
    private function noshows(int $planId, int $program): array
    {
        return DB::table('team_plan')
            ->join('team', 'team.id', '=', 'team_plan.team')
            ->where('team_plan.plan', $planId)
            ->where('team.first_program', $program)
            ->where('team_plan.noshow', 1)
            ->pluck('team_plan.team_number_plan')
            ->map(fn ($number) => (int) $number)
            ->all();
    }

    /** The team next to the empty place; null when the match has no empty place or no team at all. */
    private static function opponent(object $match): ?int
    {
        $teams = array_values(array_filter([(int) $match->table_1_team, (int) $match->table_2_team]));

        return count($teams) === 1 ? $teams[0] : null;
    }

    /** Round of an activity group: 0 = test round, null = no match round. */
    private static function round(string $groupCode): ?int
    {
        if (str_ends_with($groupCode, 'test_round')) {
            return 0;
        }

        return preg_match('/round_(\d+)$/', $groupCode, $found) === 1 ? (int) $found[1] : null;
    }

    private static function key(int $round, object $row): string
    {
        return implode('|', [$round, (int) $row->table_1, (int) $row->table_1_team, (int) $row->table_2, (int) $row->table_2_team]);
    }

    private static function minutes(string $time): int
    {
        return intdiv(strtotime($time), 60);
    }
}

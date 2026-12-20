<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Support\FutureRounds;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** Every allowed number of game rounds, alone and together with Challenge. */
class FutureGameRoundsTest extends TestCase
{
    private const F8 = FirstProgram::FUTURE_8->value;

    private const C = FirstProgram::CHALLENGE->value;

    private const TRANSFER = 15;

    private const CHALLENGE = ['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4];

    private const ROUNDS = ['f8_test_round', 'f8_round_1', 'f8_round_2', 'f8_round_3', 'f8_round_4', 'f8_round_5'];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        (require database_path('migrations/2026_12_19_120000_add_afternoon_block.php'))->up();
        (require database_path('migrations/2026_12_19_130000_add_separate_rooms_to_extra_block.php'))->up();
        DB::table('m_match')->where('first_program', self::F8)->delete();
        // For as long as the export in the repo lacks the parameter.
        if (! DB::table('m_parameter')->where('name', 'f8_r_rounds')->exists()) {
            $fields = (array) DB::table('m_parameter')->where('name', 'f8_fields')->first();
            unset($fields['id']);
            DB::table('m_parameter')->insert(['name' => 'f8_r_rounds', 'value' => null, 'min' => 3, 'max' => 5, 'step' => 1] + $fields);
        }
    }

    /** @return array<string, array{list<int>, array<string, int>}> programs, parameters */
    public static function stages(): array
    {
        return [
            'alone' => [[self::F8], []],
            'alone, alliance in match' => [[self::F8], ['f8_r_alliance_meeting' => 0]],
            'shared, flip per round' => [[self::C, self::F8], self::CHALLENGE + ['c+f8_flip_after_round' => 1]],
            'shared, flip per round, Future first, test rounds apart' => [[self::C, self::F8], self::CHALLENGE + ['c+f8_flip_after_round' => 1, 'c+f8_future_first' => 1, 'c+f8_tr_parallel' => 0]],
            'shared, flip per match' => [[self::C, self::F8], self::CHALLENGE + ['c+f8_flip_after_round' => 0]],
            'separate rooms' => [[self::C, self::F8], self::CHALLENGE + ['g_separate_rooms' => 1]],
        ];
    }

    /**
     * @param  list<int>  $programs
     * @param  array<string, int>  $params
     */
    #[DataProvider('stages')]
    public function test_every_combination_keeps_the_rules(array $programs, array $params): void
    {
        $shared = count($programs) > 1 && ! isset($params['g_separate_rooms']);
        $problems = [];
        $count = 0;
        foreach (self::combinations() as [$teams, $lanes, $gameRounds]) {
            foreach ([2, 4] as $fields) {
                $this->storeMatches($teams, $lanes, $fields, $gameRounds);
                $plan = GeneratorSchema::plan($programs, $params + [
                    'f8_teams' => $teams, 'f8_lanes' => $lanes, 'f8_fields' => $fields, 'f8_r_rounds' => $gameRounds,
                    'f8_j_deliberations_flex' => $count % 2,
                ]);
                PlanGeneratorCore::generate($plan);
                foreach ($this->problems($plan, $teams, $lanes, $gameRounds, $shared, (bool) ($count % 2)) as $problem) {
                    $problems[] = "{$teams}-{$lanes}-{$fields} s{$gameRounds}: {$problem}";
                }
                $count++;
            }
        }

        $this->assertSame(260, $count);
        $this->assertSame([], array_slice($problems, 0, 20), count($problems).' problems');
    }

    /** @return list<array{int, int, int}> teams, lanes, game rounds */
    private static function combinations(): array
    {
        $combinations = [];
        foreach (range(3, 25) as $teams) {
            foreach (range(1, 5) as $lanes) {
                $judgingRounds = FutureRounds::judgingRounds($teams, $lanes);
                foreach ([3, 4, 5] as $gameRounds) {
                    if ($judgingRounds >= 3 && $judgingRounds <= 6 && $judgingRounds <= $gameRounds + 1) {
                        $combinations[] = [$teams, $lanes, $gameRounds];
                    }
                }
            }
        }

        return $combinations;
    }

    /** @return list<string> */
    private function problems(int $plan, int $teams, int $lanes, int $gameRounds, bool $shared, bool $flexible): array
    {
        $rows = DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->join('m_activity_type_detail as gd', 'gd.id', '=', 'g.activity_type_detail')
            ->where('g.plan', $plan)
            ->where('d.code', 'like', 'f8_%')
            ->get(['d.code', 'gd.code as group', 'a.start', 'a.end', 'a.jury_team', 'a.table_1_team', 'a.table_2_team'])
            ->map(fn ($row) => [...(array) $row, 'start' => strtotime($row->start) / 60, 'end' => strtotime($row->end) / 60]);

        $problems = [];
        $rounds = [];
        $judging = [];
        $perTeam = array_fill(1, $teams, []);
        foreach ($rows as $row) {
            $round = array_search($row['group'], self::ROUNDS, true);
            if ($round !== false) {
                $rounds[$round]['start'] = min($rounds[$round]['start'] ?? INF, $row['start']);
                $rounds[$round]['end'] = max($rounds[$round]['end'] ?? 0, $row['end']);
                foreach ([$row['table_1_team'], $row['table_2_team']] as $team) {
                    if ($team) {
                        $perTeam[$team][$round]['start'] = min($perTeam[$team][$round]['start'] ?? INF, $row['start']);
                        $perTeam[$team][$round]['end'] = max($perTeam[$team][$round]['end'] ?? 0, $row['end']);
                    }
                }
            } elseif ($row['code'] === 'f8_j_with_team') {
                $judging[(int) ceil($row['jury_team'] / $lanes)] = $row;
                $perTeam[$row['jury_team']]['jury'] = $row;
            }
        }
        ksort($rounds);
        if (array_keys($rounds) !== range(0, $gameRounds)) {
            return ['game rounds '.implode(',', array_keys($rounds))];
        }

        foreach ($perTeam as $team => $slots) {
            if (count($slots) !== $gameRounds + 2) {
                $problems[] = "team {$team} has ".count($slots).' slots';
            }
            usort($slots, fn ($a, $b) => $a['start'] <=> $b['start']);
            foreach (array_slice($slots, 1) as $index => $slot) {
                if ($slot['start'] - $slots[$index]['end'] < self::TRANSFER) {
                    $problems[] = "team {$team} has only ".($slot['start'] - $slots[$index]['end']).' min';
                }
            }
        }

        $coupling = FutureRounds::coupling(count($judging), $gameRounds);
        foreach ($coupling as $block => $round) {
            $start = $judging[$block]['start'];
            if ($start > $rounds[$round]['end'] || ($round > 0 && $start < $rounds[$round - 1]['start'])) {
                $problems[] = "judging {$block} is not next to round {$round}";
            }
            if ($round > 0 && ! in_array($round - 1, $coupling, true) && $start < $rounds[$round - 1]['end'] + self::TRANSFER) {
                $problems[] = "judging {$block} does not wait for round ".($round - 1);
            }
        }

        $lunch = $shared ? 1 : FutureRounds::lunchRound($gameRounds);
        if ($rounds[$lunch + 1]['start'] - $rounds[$lunch]['end'] < 30) {
            $problems[] = "no lunch after round {$lunch}";
        }

        $blockAtLunch = array_search($lunch, $coupling, true);
        $nextBlock = array_key_first(array_filter($coupling, fn ($round) => $round > $lunch));
        $judgesFree = $blockAtLunch === false ? $rounds[$lunch]['end'] : $judging[$blockAtLunch]['end'] + 10;
        if ($nextBlock !== null && $judging[$nextBlock]['start'] < $judgesFree + 30) {
            $problems[] = "no lunch for the judges after round {$lunch}";
        }

        $deliberations = $rows->firstWhere('code', 'f8_j_deliberations');
        $judged = end($judging)['end'] + 10 + 10; // scoring, change
        $gamesEnd = $rounds[$gameRounds]['end'];
        $start = $flexible ? $judged : max($judged, $gamesEnd);
        if ($deliberations['start'] != $start || $deliberations['end'] != max($start + 45, $gamesEnd)) {
            $problems[] = 'deliberations '.($deliberations['start'] - $start).' / '.($deliberations['end'] - max($start + 45, $gamesEnd));
        }

        return $problems;
    }

    /** A plain plan that only respects judging: who is judged now plays last, who is next plays first. */
    private function storeMatches(int $teams, int $lanes, int $fields, int $gameRounds): void
    {
        DB::table('m_match')->where('first_program', self::F8)->delete();
        $perRound = (int) ceil($teams / 2);
        $blocks = array_flip(FutureRounds::coupling(FutureRounds::judgingRounds($teams, $lanes), $gameRounds));
        $judged = fn (int $block) => array_values(array_filter(range(1, $teams), fn ($team) => (int) ceil($team / $lanes) === $block));
        $rows = [];
        for ($round = 0; $round <= $gameRounds; $round++) {
            $now = isset($blocks[$round]) ? $judged($blocks[$round]) : [];
            $next = isset($blocks[$round], $blocks[$round + 1]) ? $judged($blocks[$round + 1]) : [];
            $slots = array_fill(0, $perRound, []);
            $position = $perRound;
            foreach (array_reverse($now) as $index => $team) {
                if (count($now) < $lanes || $index % 2 === 0) {
                    $position = max(0, $position - 1);
                }
                $slots[$position][] = $team;
            }
            $open = [...$next, ...array_diff(range(1, $teams), $now, $next), 0];
            foreach ($slots as $match => $pair) {
                while (count($pair) < 2) {
                    $pair[] = array_shift($open) ?? 0;
                }
                $left = $fields === 4 && $match % 2 === 1 ? 3 : 1;
                $rows[] = [
                    'first_program' => self::F8, 'teams' => $teams, 'lanes' => $lanes, 'tables' => $fields, 'game_rounds' => $gameRounds,
                    'round' => $round, 'match_no' => $match + 1, 'table_1' => $left, 'table_2' => $left + 1,
                    'table_1_team' => $pair[0], 'table_2_team' => $pair[1],
                ];
            }
        }
        DB::table('m_match')->insert($rows);
    }
}

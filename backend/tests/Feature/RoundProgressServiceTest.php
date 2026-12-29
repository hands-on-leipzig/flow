<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Controllers\Api\ContaoController;
use App\Models\Event;
use App\Scor\ScorPublicGame;
use App\Services\CockpitResultsService;
use App\Services\RoundProgressService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RoundProgressServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        config(['database.connections.contao' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'tl_']]);
        DB::purge('contao');
        $this->createSchema();
        DB::table('event')->insert(['id' => 1, 'name' => 'Test']);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
    }

    public function test_challenge_counts_teams_with_a_confirmed_sheet(): void
    {
        $this->seedTeams(FirstProgram::CHALLENGE, 4);
        $this->seedMatches(FirstProgram::CHALLENGE, [1, 2, 3], [[1, 2], [3, 4]]);
        $this->seedHotRound(1, 'VR', 6);
        // Round 1 complete for teams 1 to 3, team 4 waits for the team's confirmation.
        foreach ([1, 2, 3] as $team) {
            $this->hotSheet(1, 10 + $team, $team);
        }
        $this->hotSheet(1, 12, 4, confirmedTeam: 0);
        // Round 2: only team 1.
        $this->hotSheet(1, 13, 1);

        $progress = $this->progress();

        $this->assertSame(['done' => 3, 'total' => 4], $progress['vr1']);
        $this->assertSame(['done' => 1, 'total' => 4], $progress['vr2']);
        $this->assertSame(['done' => 0, 'total' => 4], $progress['vr3']);
        $this->assertArrayNotHasKey('vf', $progress);
    }

    public function test_no_show_and_empty_places_are_not_waited_for(): void
    {
        $this->seedTeams(FirstProgram::CHALLENGE, 5);
        // 1 against no-show 2, 3 alone, 4 against 5, a match without any team.
        $this->seedMatches(FirstProgram::CHALLENGE, [1], [[1, 2], [3, 0], [4, 5], [7, 8]]);
        DB::table('team_plan')->where('team_number_plan', 2)->update(['noshow' => 1]);
        $this->seedHotRound(1, 'VR', 9);
        $this->hotSheet(1, 11, 1);
        $this->hotSheet(1, 12, 3);

        $this->assertSame(['done' => 2, 'total' => 4], $this->progress()['vr1']);
    }

    public function test_finals_count_two_teams_per_match(): void
    {
        $this->seedHotRound(1, 'VF', 4);
        $this->seedHotRound(2, 'HF', 2);
        $this->hotSheet(1, 21, 1);
        $this->hotSheet(1, 21, 2);
        $this->hotSheet(1, 22, 3);

        $this->assertSame([
            'vf' => ['done' => 3, 'total' => 8],
            'hf' => ['done' => 0, 'total' => 4],
        ], $this->progress());
    }

    public function test_without_score_the_teams_are_still_known(): void
    {
        $this->seedTeams(FirstProgram::CHALLENGE, 4);
        $this->seedMatches(FirstProgram::CHALLENGE, [1, 2], [[1, 2], [3, 4]]);
        $this->planFinals(['r_final_4' => 2]);
        Schema::connection('contao')->drop('hot_round');

        $this->assertSame([
            'vr1' => ['done' => null, 'total' => 4],
            'vr2' => ['done' => null, 'total' => 4],
            'hf' => ['done' => null, 'total' => 4],
        ], $this->progress());
        $this->assertSame([], $this->publicChallenge(), 'Nothing goes public without scores');
    }

    public function test_finals_not_yet_in_score_come_from_the_plan(): void
    {
        $this->planFinals(['r_final_8' => 4, 'r_final_4' => 2, 'r_final_2' => 2]);

        $this->assertSame([
            'vf' => ['done' => 0, 'total' => 8],
            'hf' => ['done' => 0, 'total' => 4],
        ], $this->progress());
    }

    public function test_the_semi_final_is_never_public(): void
    {
        DB::table('contao_public_rounds')->insert(['event_id' => 1, 'vf' => 1, 'hf' => 1]);
        app(ContaoController::class)->saveRoundsToShow(new Request(['hf' => true]), 1);

        $this->assertSame(['vf'], $this->publicChallenge());
    }

    public function test_future_counts_by_round_and_ignores_the_test_round(): void
    {
        $this->seedTeams(FirstProgram::FUTURE_8, 4);
        $this->seedMatches(FirstProgram::FUTURE_8, [0, 1, 2], [[1, 2], [3, 4]]);
        foreach ([[1, 1, 1], [2, 1, 1], [3, 1, 1], [4, 1, 0], [1, 2, 1]] as [$team, $round, $confirmed]) {
            DB::table('scor_sheet')->insert([
                'event' => 1, 'kind' => 'referee', 'team' => 100 + $team, 'round' => $round,
                'confirmed_referee' => 1, 'confirmed_team' => $confirmed,
            ]);
        }

        $this->assertSame([
            1 => ['done' => 3, 'total' => 4],
            2 => ['done' => 1, 'total' => 4],
        ], app(RoundProgressService::class)->future(Event::find(1)));
    }

    public function test_a_challenge_round_goes_public_once_complete_and_the_next_one_started(): void
    {
        $this->seedChallengeDay();
        foreach ([1, 2, 3] as $team) {
            $this->hotSheet(1, 10 + $team, $team);
        }
        $this->hotSheet(1, 21, 1);
        $this->assertSame([], $this->publicChallenge(), 'Team 4 is missing');

        $this->hotSheet(1, 14, 4);
        $this->assertSame(['vr1'], $this->publicChallenge());

        // One sheet of the quarter final is not enough for an incomplete round 3.
        $this->hotSheet(2, 31, 1);
        $this->assertSame(['vr1'], $this->publicChallenge());
    }

    public function test_a_complete_round_waits_for_the_next_one(): void
    {
        $this->seedChallengeDay();
        $this->playPreliminaryRounds();
        $this->assertSame(['vr1', 'vr2'], $this->publicChallenge());

        $this->hotSheet(2, 31, 1);
        $this->assertSame(['vr1', 'vr2', 'vr3'], $this->publicChallenge());

        foreach ([[31, 2], [32, 3], [32, 4]] as [$match, $team]) {
            $this->hotSheet(2, $match, $team);
        }
        $this->hotSheet(3, 41, 1);
        $this->hotSheet(3, 41, 2);
        $this->assertSame(['vr1', 'vr2', 'vr3', 'vf'], $this->publicChallenge(), 'The last round is released by hand');
    }

    public function test_by_hand_wins_until_the_switch_is_turned_on_again(): void
    {
        $this->seedChallengeDay();
        $this->playPreliminaryRounds();
        $this->publicChallenge();

        $contao = app(ContaoController::class);
        $contao->saveRoundsToShow(new Request(['vr1' => false]), 1);
        $this->assertSame(['vr2'], $this->publicChallenge());

        $results = app(CockpitResultsService::class);
        $results->setAutoRelease(Event::find(1), false);
        $this->hotSheet(2, 31, 1);
        $this->assertSame(['vr2'], $this->publicChallenge(), 'Off: nothing new goes public, what is public stays');

        $results->setAutoRelease(Event::find(1), true);
        $this->assertSame(['vr1', 'vr2', 'vr3'], $this->publicChallenge());
    }

    public function test_future_follows_the_same_rule_and_the_same_switch(): void
    {
        $this->seedTeams(FirstProgram::FUTURE_8, 2);
        $this->seedMatches(FirstProgram::FUTURE_8, [0, 1, 2, 3], [[1, 2]]);
        $game = app(ScorPublicGame::class);
        $visible = fn () => array_column($game->rounds(1)['rounds'], 'visible');

        $this->futureSheets([[1, 1], [2, 1]]);
        $this->assertSame([false, false, false], $visible(), 'Round 2 has not started');

        DB::table('event')->update(['results_auto_release' => 0]);
        $this->futureSheets([[1, 2]]);
        $this->assertSame([false, false, false], $visible(), 'Switched off');

        DB::table('event')->update(['results_auto_release' => 1]);
        $this->assertSame([true, false, false], $visible());

        $game->setRound(1, 1, false);
        $this->futureSheets([[2, 2], [1, 3], [2, 3]]);
        $this->assertSame([false, true, false], $visible(), 'Hidden by hand stays hidden, the last round waits');

        app(CockpitResultsService::class)->setAutoRelease(Event::find(1), true);
        $this->assertSame([true, true, false], $visible());
    }

    public function test_public_challenge_scores_name_the_released_rounds(): void
    {
        $this->seedChallengeDay();
        $this->playPreliminaryRounds();
        foreach ([[31, 1], [31, 2], [32, 3], [32, 4]] as [$match, $team]) {
            $this->hotSheet(2, $match, $team);
        }
        $this->hotSheet(3, 41, 1);
        DB::connection('contao')->table('hot_assessment')->update(['points' => 50]);
        app(ContaoController::class)->saveRoundsToShow(new Request(['vr2' => false]), 1);

        $scores = app(ContaoController::class)->getScore(new Request(['event_id' => 1]))->getData(true);

        $this->assertSame(['vr1', 'vr3', 'vf'], $scores['released']);
        $this->assertSame(['VR', 'VF'], array_keys($scores['rounds']));
        $this->assertSame([50, 0, 50], array_column($scores['rounds']['VR'][1]['scores'], 'points'));
    }

    /** @param array<string, int> $rounds matches by group code */
    private function planFinals(array $rounds): void
    {
        $match = DB::table('m_activity_type_detail')->insertGetId(['code' => 'r_match']);
        foreach ($rounds as $code => $matches) {
            $type = DB::table('m_activity_type_detail')->insertGetId(['code' => $code]);
            $group = DB::table('activity_group')->insertGetId(['plan' => 1, 'activity_type_detail' => $type]);
            for ($i = 0; $i < $matches; $i++) {
                DB::table('activity')->insert(['activity_group' => $group, 'activity_type_detail' => $match]);
            }
        }
    }

    /** @param list<array{int, int}> $sheets team, round */
    private function futureSheets(array $sheets): void
    {
        foreach ($sheets as [$team, $round]) {
            DB::table('scor_sheet')->insert([
                'event' => 1, 'kind' => 'referee', 'team' => 100 + $team, 'round' => $round,
                'confirmed_referee' => 1, 'confirmed_team' => 1,
            ]);
        }
    }

    private function seedChallengeDay(): void
    {
        $this->seedTeams(FirstProgram::CHALLENGE, 4);
        $this->seedMatches(FirstProgram::CHALLENGE, [1, 2, 3], [[1, 2], [3, 4]]);
        $this->seedHotRound(1, 'VR', 6);
        $this->seedHotRound(2, 'VF', 2);
        $this->seedHotRound(3, 'HF', 1);
    }

    private function playPreliminaryRounds(): void
    {
        foreach ([1, 2, 3] as $round) {
            foreach ([1, 2, 3, 4] as $team) {
                $this->hotSheet(1, 100 + 10 * $round + $team, $team);
            }
        }
    }

    /** @return list<string> */
    private function publicChallenge(): array
    {
        $rounds = app(ContaoController::class)->getRoundsToShowEndpoint(new Request, 1)->getData(true);
        unset($rounds['progress']);

        return array_keys(array_filter($rounds));
    }

    /** @return array<string, array{done: int, total: int}> */
    private function progress(): array
    {
        return app(RoundProgressService::class)->challenge(Event::find(1));
    }

    private function seedTeams(FirstProgram $program, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            DB::table('team')->insert([
                'id' => 100 + $i, 'event' => 1, 'first_program' => $program->value, 'name' => "Team $i", 'team_number_hot' => 1000 + $i,
            ]);
            DB::table('team_plan')->insert(['team' => 100 + $i, 'plan' => 1, 'team_number_plan' => $i, 'noshow' => 0]);
            DB::connection('contao')->table('hot_teams')->insert(['id' => $i, 'team_id' => 1000 + $i]);
        }
    }

    /**
     * @param  list<int>  $rounds
     * @param  list<array{int, int}>  $pairs
     */
    private function seedMatches(FirstProgram $program, array $rounds, array $pairs): void
    {
        foreach ($rounds as $round) {
            foreach ($pairs as [$one, $two]) {
                DB::table('match')->insert([
                    'plan' => 1, 'first_program' => $program->value, 'round' => $round, 'table_1_team' => $one, 'table_2_team' => $two,
                ]);
            }
        }
    }

    private function seedHotRound(int $id, string $type, int $matches): void
    {
        DB::connection('contao')->table('hot_tournament')->insertOrIgnore(['id' => 1, 'region' => 1]);
        DB::connection('contao')->table('hot_round')->insert(['id' => $id, 'tournament' => 1, 'type' => $type, 'matches' => $matches]);
    }

    private function hotSheet(int $round, int $match, int $team, int $confirmedTeam = 1): void
    {
        DB::connection('contao')->table('hot_match')->insertOrIgnore(['id' => $match, 'round' => $round]);
        DB::connection('contao')->table('hot_assessment')->insert([
            'matchx' => $match, 'team' => $team, 'confirmed_team' => $confirmedTeam, 'confirmed_referee' => 1,
        ]);
    }

    private function createSchema(): void
    {
        $tables = [
            'event' => ['name', 'results_auto_release'],
            'scor_event' => ['event', 'public_rounds'],
            'contao_public_rounds' => ['event_id', 'vr1', 'vr2', 'vr3', 'vf', 'hf'],
            'plan' => ['event'],
            'm_activity_type_detail' => ['code'],
            'activity_group' => ['plan', 'activity_type_detail'],
            'activity' => ['activity_group', 'activity_type_detail'],
            'm_first_program' => ['name', 'sequence', 'logo_stem'],
            'event_program' => ['event', 'first_program', 'draht_id', 'contao_id'],
            'team' => ['event', 'first_program', 'name', 'team_number_hot'],
            'team_plan' => ['team', 'plan', 'team_number_plan', 'noshow'],
            'match' => ['plan', 'first_program', 'round', 'table_1_team', 'table_2_team'],
            'scor_sheet' => ['event', 'kind', 'team', 'round', 'confirmed_referee', 'confirmed_team'],
        ];
        $hot = [
            'hot_tournament' => ['region', 'name'],
            'hot_round' => ['tournament', 'type', 'matches'],
            'hot_match' => ['round'],
            'hot_assessment' => ['matchx', 'team', 'confirmed_team', 'confirmed_referee', 'points', 'crdate'],
            'hot_teams' => ['team_id', 'team_name'],
        ];
        foreach ([null => $tables, 'contao' => $hot] as $connection => $set) {
            foreach ($set as $name => $columns) {
                Schema::connection($connection ?: null)->dropIfExists($name);
                Schema::connection($connection ?: null)->create($name, function (Blueprint $table) use ($columns) {
                    in_array('event_id', $columns, true) ? $table->unique('event_id') : $table->id();
                    foreach ($columns as $column) {
                        in_array($column, ['name', 'team_name', 'kind', 'type', 'logo_stem', 'public_rounds', 'code'], true)
                            ? $table->string($column)->nullable()
                            : $table->integer($column)->nullable();
                    }
                });
            }
        }
    }
}

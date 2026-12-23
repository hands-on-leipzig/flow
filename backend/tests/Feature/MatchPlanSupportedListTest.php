<?php

namespace Tests\Feature;

use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** Left column of the match plan screen: m_supported_plan plus quality of the stored plan. */
class MatchPlanSupportedListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(KeycloakJwtMiddleware::class);

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Schema::dropAllTables();
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('max_match_rounds')->nullable();
        });
        Schema::create('m_supported_plan', function (Blueprint $table) {
            $table->id();
            foreach (['first_program', 'teams', 'lanes', 'tables'] as $column) {
                $table->unsignedInteger($column);
            }
            $table->unsignedInteger('game_rounds')->nullable();
        });
        Schema::create('m_match', function (Blueprint $table) {
            $table->id();
            foreach (['first_program', 'teams', 'lanes', 'tables', 'round', 'match_no', 'table_1', 'table_2', 'table_1_team', 'table_2_team'] as $column) {
                $table->unsignedInteger($column);
            }
            $table->unsignedInteger('game_rounds')->nullable();
            $table->text('comment')->nullable();
        });

        DB::table('m_first_program')->insert([
            ['id' => 3, 'name' => 'CHALLENGE', 'max_match_rounds' => 3],
            ['id' => 8, 'name' => 'FUTURE_8', 'max_match_rounds' => 5],
        ]);
        DB::table('m_supported_plan')->insert([
            ['first_program' => 8, 'teams' => 4, 'lanes' => 1, 'tables' => 2],
            ['first_program' => 8, 'teams' => 3, 'lanes' => 1, 'tables' => 2],
            ['first_program' => 3, 'teams' => 4, 'lanes' => 1, 'tables' => 2],
        ]);

        // 4 teams, test round + 2 rounds; teams 1 and 2 meet twice
        $rounds = [[[1, 2], [3, 4]], [[1, 2], [3, 4]], [[2, 1], [3, 4]]];
        foreach ($rounds as $round => $pairs) {
            foreach ($pairs as $index => [$team1, $team2]) {
                DB::table('m_match')->insert([
                    'first_program' => 8, 'teams' => 4, 'lanes' => 1, 'tables' => 2,
                    'round' => $round, 'match_no' => $index + 1, 'table_1' => 1, 'table_2' => 2,
                    'table_1_team' => $team1, 'table_2_team' => $team2,
                ]);
            }
        }
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_lists_supported_combinations_with_quality_of_the_stored_plan(): void
    {
        $this->actingAsUser(admin: true);

        $this->getJson('/api/admin/match-plans/supported?first_program=8')
            ->assertOk()
            ->assertJson(['plans' => [
                ['teams' => 3, 'lanes' => 1, 'tables' => 2, 'quality' => null],
                ['teams' => 4, 'lanes' => 1, 'tables' => 2, 'quality' => [
                    'q4_ok_count' => 4,
                    'q2_ok_count' => 2, // teams 1 and 2 swap sides in round 2
                    'q2_1_count' => 2,
                    'q3_ok_count' => 0,
                    'q3_2_count' => 0,
                    'q5_idle_stddev' => 0,
                ]],
            ]])
            ->assertJsonCount(2, 'plans');
    }

    public function test_quality_of_the_edited_plan_includes_pauses_in_match_order(): void
    {
        $this->actingAsUser(admin: true);

        // Round 1 runs in reverse order of the test round; rows arrive unsorted
        $matches = [];
        foreach ([[0, 1, 1, 2], [0, 2, 3, 4], [1, 2, 1, 2], [1, 1, 3, 4]] as [$round, $matchNo, $team1, $team2]) {
            $matches[] = [
                'round' => $round, 'match_no' => $matchNo, 'table_1' => 1, 'table_2' => 2,
                'table_1_team' => $team1, 'table_2_team' => $team2,
            ];
        }

        $this->postJson('/api/admin/match-plans/quality', ['first_program' => 8, 'teams' => 4, 'lanes' => 1, 'tables' => 2, 'matches' => $matches])
            ->assertOk()
            ->assertJsonPath('pauses.teams.1.gaps', [2])
            ->assertJsonPath('pauses.teams.3.gaps', [0])
            ->assertJsonPath('pauses.stddev', 1)
            ->assertJsonPath('violations.0', '2 Runden inklusive Testrunde statt 4.');
    }

    public function test_proposal_is_calculated_but_not_stored(): void
    {
        $this->actingAsUser(admin: true);
        DB::table('m_supported_plan')->insert(['first_program' => 8, 'teams' => 2, 'lanes' => 1, 'tables' => 2]);
        $before = DB::table('m_match')->count();

        $this->postJson('/api/admin/match-plans/propose', $this->combination(teams: 2))
            ->assertOk()
            ->assertJsonCount(4, 'matches')
            ->assertJsonPath('violations', [])
            ->assertJsonPath('better', true) // no stored plan yet
            ->assertJsonPath('quality.q3_ok_count', 2);

        $this->assertSame($before, DB::table('m_match')->count());
    }

    public function test_proposal_only_for_supported_combinations_that_fit_the_rules(): void
    {
        $this->actingAsUser(admin: true);
        $this->postJson('/api/admin/match-plans/propose', $this->combination(teams: 6))->assertStatus(422);
        $this->postJson('/api/admin/match-plans/propose', ['first_program' => 2] + $this->combination(teams: 4))->assertStatus(422);

        DB::table('m_supported_plan')->insert(['first_program' => 8, 'teams' => 7, 'lanes' => 1, 'tables' => 2]);
        $problem = 'Braucht 7 Runden inklusive Testrunde, erlaubt sind 6.';
        $this->postJson('/api/admin/match-plans/propose', $this->combination(teams: 7))
            ->assertStatus(422)
            ->assertJsonPath('error', $problem);
        $this->getJson('/api/admin/match-plans/supported?first_program=8')->assertJsonPath('plans.2.problem', $problem);
    }

    public function test_challenge_has_its_own_rules(): void
    {
        $this->actingAsUser(admin: true);

        $this->postJson('/api/admin/match-plans/propose', ['first_program' => 3] + $this->combination(teams: 4))
            ->assertOk()
            ->assertJsonCount(8, 'matches') // test round + 3 rounds
            ->assertJsonPath('violations', [])
            ->assertJsonPath('better', true);

        // Judging round 2 runs without matches when there are 5
        DB::table('m_supported_plan')->insert(['first_program' => 3, 'teams' => 5, 'lanes' => 1, 'tables' => 2]);
        DB::table('m_match')->insert([
            'first_program' => 3, 'teams' => 5, 'lanes' => 1, 'tables' => 2, 'round' => 1, 'match_no' => 1,
            'table_1' => 1, 'table_2' => 2, 'table_1_team' => 1, 'table_2_team' => 2,
        ]);
        $this->getJson('/api/admin/match-plans?first_program=3&teams=5&lanes=1&tables=2')
            ->assertOk()
            ->assertJsonPath('jury_windows.rounds.1.now', [3])
            ->assertJsonPath('jury_windows.rounds.3.now', [5]);
    }

    public function test_two_numbers_of_game_rounds_for_one_combination_stay_apart(): void
    {
        $this->actingAsUser(admin: true);
        DB::table('m_supported_plan')->where('first_program', 8)->where('teams', 4)->update(['game_rounds' => 3]);
        DB::table('m_supported_plan')->insert($this->combination(teams: 4) + ['game_rounds' => 5]);
        DB::table('m_match')->update(['game_rounds' => 3]);

        $matches = [];
        foreach ([0, 1] as $round) {
            foreach ([[1, 2], [3, 4]] as $index => [$team1, $team2]) {
                $matches[] = [
                    'round' => $round, 'match_no' => $index + 1, 'table_1' => 1, 'table_2' => 2,
                    'table_1_team' => $team1, 'table_2_team' => $team2,
                ];
            }
        }
        $key = $this->combination(teams: 4);
        $this->putJson('/api/admin/match-plans', $key + ['game_rounds' => 5, 'matches' => $matches])
            ->assertOk()->assertJsonCount(4, 'matches');

        $this->getJson('/api/admin/match-plans?'.http_build_query($key))->assertJsonCount(6, 'matches')->assertJsonPath('game_rounds', 3);
        $this->getJson('/api/admin/match-plans?'.http_build_query($key + ['game_rounds' => 5]))->assertJsonCount(4, 'matches');
        $this->getJson('/api/admin/match-plans/supported?first_program=8')
            ->assertJsonCount(3, 'plans')
            ->assertJsonPath('plans.1.game_rounds', 3)
            ->assertJsonPath('plans.2.game_rounds', 5)
            ->assertJsonPath('plans.2.quality.q4_ok_count', 4);

        $this->deleteJson('/api/admin/match-plans', $key + ['game_rounds' => 5])->assertJsonPath('deleted', 4);
        $this->assertSame(6, DB::table('m_match')->count());
    }

    public function test_requires_admin(): void
    {
        $this->actingAsUser(admin: false);

        $this->getJson('/api/admin/match-plans/supported?first_program=8')->assertForbidden();
        $this->postJson('/api/admin/match-plans/propose', $this->combination(teams: 4))->assertForbidden();
    }

    /** @return array<string, int> */
    private function combination(int $teams): array
    {
        return ['first_program' => 8, 'teams' => $teams, 'lanes' => 1, 'tables' => 2];
    }

    private function actingAsUser(bool $admin): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $this->actingAs($user);
    }
}

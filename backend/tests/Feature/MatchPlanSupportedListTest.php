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
        });
        Schema::create('m_supported_plan', function (Blueprint $table) {
            $table->id();
            foreach (['first_program', 'teams', 'lanes', 'tables'] as $column) {
                $table->unsignedInteger($column);
            }
        });
        Schema::create('m_match', function (Blueprint $table) {
            $table->id();
            foreach (['first_program', 'teams', 'lanes', 'tables', 'round', 'match_no', 'table_1', 'table_2', 'table_1_team', 'table_2_team'] as $column) {
                $table->unsignedInteger($column);
            }
        });

        DB::table('m_first_program')->insert([['id' => 3, 'name' => 'CHALLENGE'], ['id' => 8, 'name' => 'FUTURE_8']]);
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

        $this->postJson('/api/admin/match-plans/quality', ['teams' => 4, 'tables' => 2, 'matches' => $matches])
            ->assertOk()
            ->assertJsonPath('pauses.teams.1.gaps', [2])
            ->assertJsonPath('pauses.teams.3.gaps', [0])
            ->assertJsonPath('pauses.stddev', 1);
    }

    public function test_requires_admin(): void
    {
        $this->actingAsUser(admin: false);

        $this->getJson('/api/admin/match-plans/supported?first_program=8')->assertForbidden();
    }

    private function actingAsUser(bool $admin): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $this->actingAs($user);
    }
}

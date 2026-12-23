<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Middleware\KeycloakJwtMiddleware;
use App\Models\MMatch;
use App\Models\User;
use App\Services\MatchPlanOptimizer;
use App\Services\MatchPlanRules;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** The one finale plan (16 teams, 3 lanes, 4 tables, 4 rounds) that Challenge and Future share. */
class FinaleMatchPlanCatalogTest extends TestCase
{
    private const COMBINATION = ['teams' => 16, 'lanes' => 3, 'tables' => 4];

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
            $table->boolean('finale')->default(false);
        });
        Schema::create('m_match', function (Blueprint $table) {
            $table->id();
            foreach (['first_program', 'teams', 'lanes', 'tables', 'round', 'match_no', 'table_1', 'table_2', 'table_1_team', 'table_2_team'] as $column) {
                $table->unsignedInteger($column);
            }
            $table->unsignedInteger('game_rounds')->nullable();
            $table->boolean('finale')->default(false);
            $table->text('comment')->nullable();
        });

        DB::table('m_first_program')->insert([
            ['id' => 3, 'name' => 'CHALLENGE', 'max_match_rounds' => 3],
            ['id' => 8, 'name' => 'FUTURE_8', 'max_match_rounds' => 5],
        ]);
        DB::table('m_supported_plan')->insert([
            ['first_program' => 3, 'game_rounds' => 3, 'finale' => false] + self::COMBINATION,
            ['first_program' => 3, 'game_rounds' => 4, 'finale' => true] + self::COMBINATION,
        ]);
    }

    public function test_finale_rules_couple_two_judging_rounds_with_one_game_round(): void
    {
        $rules = (new MatchPlanRules)->forFinale();
        $windows = $rules->juryWindows(FirstProgram::CHALLENGE, 16, 3)['rounds'];

        $this->assertSame(5, $rules->rounds(FirstProgram::CHALLENGE, 16, 3));
        $this->assertSame([[], []], [$windows[0]['now'], $windows[0]['next']]);
        $this->assertSame([[1, 2, 3], 7, [4, 5, 6], 2], array_values(array_intersect_key($windows[1], array_flip(['now', 'now_from', 'next', 'next_to']))));
        $this->assertSame([[7, 8, 9], [10, 11, 12]], [$windows[2]['now'], $windows[2]['next']]);
        $this->assertSame([[13, 14, 15], [16]], [$windows[3]['now'], $windows[3]['next']]);
        $this->assertSame([[], []], [$windows[4]['now'], $windows[4]['next']], 'Round 4 is Future only, without judging');
        $this->assertNull($rules->problem(FirstProgram::CHALLENGE, 16, 3, MatchPlanRules::FINALE_GAME_ROUNDS));
        $this->assertNotNull($rules->problem(FirstProgram::CHALLENGE, 16, 4, MatchPlanRules::FINALE_GAME_ROUNDS));
        $this->assertFalse($rules->needsMatchBetweenRounds(FirstProgram::CHALLENGE, 16));
    }

    public function test_regular_rules_stay_unchanged(): void
    {
        $rules = new MatchPlanRules;

        $this->assertSame(4, $rules->rounds(FirstProgram::CHALLENGE, 16, 3));
        $this->assertTrue($rules->needsMatchBetweenRounds(FirstProgram::CHALLENGE, 16));
        $this->assertSame([1, 2, 3], $rules->juryWindows(FirstProgram::CHALLENGE, 16, 3)['rounds'][0]['now']);
    }

    public function test_optimizer_finds_a_finale_plan_without_violations(): void
    {
        $matches = $this->app->make(MatchPlanOptimizer::class)->forFinale()
            ->optimize(FirstProgram::CHALLENGE, 16, 3, 4, 2.0, seed: 1);

        $this->assertSame([0, 1, 2, 3, 4], array_values(array_unique(array_column($matches, 'round'))));
        $this->assertSame([], (new MatchPlanRules)->forFinale()->violations(FirstProgram::CHALLENGE, $matches, 16, 3, 4));
    }

    public function test_finale_list_shows_only_the_finale_row(): void
    {
        $this->actingAsUser(admin: true);

        $this->getJson('/api/admin/match-plans/supported?first_program=3&finale=1')
            ->assertOk()
            ->assertJsonCount(1, 'plans')
            ->assertJsonPath('plans.0.game_rounds', 4)
            ->assertJsonPath('plans.0.problem', null);

        $this->getJson('/api/admin/match-plans/supported?first_program=3&finale=0')
            ->assertOk()
            ->assertJsonCount(1, 'plans')
            ->assertJsonPath('plans.0.game_rounds', 3);
    }

    public function test_saving_the_finale_plan_keeps_regular_events_away_from_it(): void
    {
        $this->actingAsUser(admin: true);
        $matches = $this->app->make(MatchPlanOptimizer::class)->forFinale()
            ->optimize(FirstProgram::CHALLENGE, 16, 3, 4, 1.0, seed: 1);
        $key = ['first_program' => 3, 'finale' => 1, 'game_rounds' => 4] + self::COMBINATION;

        $this->putJson('/api/admin/match-plans', $key + ['matches' => $matches])
            ->assertOk()
            ->assertJsonPath('finale', true)
            ->assertJsonCount(40, 'matches');

        $this->assertSame(40, DB::table('m_match')->where('finale', true)->count());
        $this->assertSame(0, MMatch::query()->count(), 'Regular readers never see the finale plan');
        $this->assertCount(40, MMatch::storedPlan(3, 16, 3, 4, 4, finale: true));

        $this->getJson('/api/admin/match-plans?'.http_build_query($key))
            ->assertOk()
            ->assertJsonPath('exists', true)
            ->assertJsonPath('max_match_rounds', MatchPlanRules::FINALE_GAME_ROUNDS)
            ->assertJsonPath('jury_windows.rounds.1.now', [1, 2, 3]);

        $this->deleteJson('/api/admin/match-plans', $key)->assertOk()->assertJsonPath('deleted', 40);
        $this->assertSame(0, DB::table('m_match')->count());
    }

    public function test_finale_is_always_stored_under_challenge(): void
    {
        $this->actingAsUser(admin: true);
        $matches = $this->app->make(MatchPlanOptimizer::class)->forFinale()
            ->optimize(FirstProgram::CHALLENGE, 16, 3, 4, 1.0, seed: 1);

        $this->putJson('/api/admin/match-plans', ['first_program' => 8, 'finale' => 1, 'game_rounds' => 4] + self::COMBINATION + ['matches' => $matches])
            ->assertOk();

        $this->assertSame([3], DB::table('m_match')->distinct()->pluck('first_program')->all());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function actingAsUser(bool $admin): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $this->actingAs($user);
    }
}

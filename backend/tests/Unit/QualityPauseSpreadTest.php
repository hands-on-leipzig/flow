<?php

namespace Tests\Unit;

use App\Enums\FirstProgram;
use App\Services\QualityEvaluatorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/** Q5 as stored by the evaluator: spread of all single pauses, not of the team averages. */
class QualityPauseSpreadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Schema::dropAllTables();
        Schema::create('plan', fn (Blueprint $table) => $table->id());
        Schema::create('m_parameter', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('value')->nullable();
        });
        Schema::create('plan_param_value', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('plan');
            $table->unsignedInteger('parameter');
            $table->string('set_value')->nullable();
        });
        Schema::create('q_plan', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('plan');
            $table->unsignedInteger('first_program');
            $table->unsignedInteger('c_teams');
            $table->float('q5_idle_avg')->nullable();
            $table->float('q5_idle_stddev')->nullable();
        });
        Schema::create('q_plan_team', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('q_plan');
            $table->unsignedInteger('team');
            $table->unsignedInteger('q5_idle_0_1')->default(0);
            $table->unsignedInteger('q5_idle_1_2')->default(0);
            $table->unsignedInteger('q5_idle_2_3')->default(0);
            $table->float('q5_idle_avg')->default(0);
        });
        Schema::create('match', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('plan');
            $table->unsignedInteger('first_program');
            $table->unsignedInteger('round');
            $table->unsignedInteger('match_no');
            $table->unsignedInteger('table_1');
            $table->unsignedInteger('table_2');
            $table->unsignedInteger('table_1_team');
            $table->unsignedInteger('table_2_team');
        });
    }

    public function test_future_stores_spread_of_all_pauses(): void
    {
        $program = FirstProgram::FUTURE_8->value;
        DB::table('plan')->insert(['id' => 7]);
        DB::table('q_plan')->insert(['id' => 1, 'plan' => 7, 'first_program' => $program, 'c_teams' => 4]);
        foreach (range(1, 4) as $team) {
            DB::table('q_plan_team')->insert(['q_plan' => 1, 'team' => $team]);
        }

        // Match order per round: every team averages one match of pause, but single pauses are 0 or 2
        $rounds = [[[3, 4], [1, 2]], [[1, 2], [3, 4]], [[3, 4], [1, 2]]];
        foreach ($rounds as $round => $pairs) {
            foreach ($pairs as $index => [$team1, $team2]) {
                DB::table('match')->insert([
                    'plan' => 7, 'first_program' => $program, 'round' => $round, 'match_no' => $index + 1,
                    'table_1' => 1, 'table_2' => 2, 'table_1_team' => $team1, 'table_2_team' => $team2,
                ]);
            }
        }

        (new ReflectionMethod(QualityEvaluatorService::class, 'calculateQ5'))
            ->invoke(app(QualityEvaluatorService::class), 1);

        $plan = DB::table('q_plan')->find(1);
        $this->assertEqualsWithDelta(1.0, $plan->q5_idle_avg, 0.001);
        $this->assertEqualsWithDelta(1.0, $plan->q5_idle_stddev, 0.001);

        $team3 = DB::table('q_plan_team')->where('team', 3)->first();
        $this->assertSame([2, 0], [(int) $team3->q5_idle_0_1, (int) $team3->q5_idle_1_2]);
        $this->assertEqualsWithDelta(1.0, $team3->q5_idle_avg, 0.001);
    }
}

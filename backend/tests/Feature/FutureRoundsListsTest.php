<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Http\Controllers\Api\ParameterController;
use App\Http\Controllers\Api\QualityController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Game rounds in the lists the settings and the mass test show. */
class FutureRoundsListsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        Schema::dropAllTables();
        Schema::create('m_supported_plan', function (Blueprint $table) {
            $table->id();
            foreach (['first_program', 'teams', 'lanes', 'tables', 'game_rounds', 'alert_level'] as $column) {
                $table->unsignedInteger($column)->nullable();
            }
            $table->text('note')->nullable();
        });
        Schema::create('m_parameter', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('plan_param_value', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('plan');
            $table->unsignedInteger('parameter');
            $table->string('set_value')->nullable();
        });
        Schema::create('q_plan', function (Blueprint $table) {
            $table->id();
            foreach (['q_run', 'plan', 'first_program', 'c_teams', 'j_lanes', 'r_tables', 'r_robot_check', 'calculated'] as $column) {
                $table->unsignedInteger($column)->default(0);
            }
        });
    }

    public function test_settings_get_the_game_rounds_of_each_combination(): void
    {
        $combination = ['first_program' => FirstProgram::FUTURE_8->value, 'teams' => 8, 'lanes' => 2, 'tables' => 2];
        DB::table('m_supported_plan')->insert([
            $combination + ['game_rounds' => 3, 'alert_level' => 0],
            $combination + ['game_rounds' => 4, 'alert_level' => 1],
        ]);

        $rows = (new ParameterController)->listLanesOptions()->getData(true);

        $this->assertSame([3, 4], array_column($rows, 'game_rounds'));
        $this->assertSame([false, true], array_column($rows, 'recommended'));
    }

    public function test_mass_test_lists_chosen_or_assumed_game_rounds(): void
    {
        DB::table('m_parameter')->insert(['id' => 191, 'name' => 'f8_r_rounds']);
        DB::table('plan_param_value')->insert(['plan' => 1, 'parameter' => 191, 'set_value' => '5']);
        foreach ([1 => FirstProgram::FUTURE_8, 2 => FirstProgram::FUTURE_8, 3 => FirstProgram::CHALLENGE] as $plan => $program) {
            DB::table('q_plan')->insert([
                'q_run' => 1, 'plan' => $plan, 'first_program' => $program->value,
                'c_teams' => 10, 'j_lanes' => 2, 'r_tables' => 4, 'calculated' => 1,
            ]);
        }

        $rows = (new QualityController)->listQPlans(1)->getData(true);

        $this->assertSame([1 => 5, 2 => 4, 3 => null], array_column($rows, 'game_rounds', 'plan'));
    }
}

<?php

namespace Tests\Feature;

use App\Enums\FirstProgram;
use App\Services\QualityEvaluatorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** The mass test builds pure Challenge or pure Future plans: one event per program, nothing else attached. */
class QualityEventPerProgramTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        Schema::create('regional_partner', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('region')->nullable();
        });
        foreach (['regional_partner', 'season'] as $column) {
            if (! Schema::hasColumn('event', $column)) {
                Schema::table('event', fn (Blueprint $table) => $table->string($column)->nullable());
            }
        }
        if (! Schema::hasColumn('event_program', 'draht_id')) {
            Schema::table('event_program', function (Blueprint $table) {
                $table->string('draht_id')->nullable();
                $table->string('contao_id')->nullable();
            });
        }
        if (! Schema::hasColumn('plan', 'created')) {
            Schema::table('plan', fn (Blueprint $table) => $table->string('created')->nullable());
        }
        Schema::create('q_run', function (Blueprint $table) {
            $table->id();
            foreach (['name', 'first_program', 'selection', 'qplans_total', 'status'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('q_plan', function (Blueprint $table) {
            $table->id();
            foreach ([
                'plan', 'q_run', 'first_program', 'name', 'c_teams', 'r_tables', 'j_lanes', 'j_rounds', 'r_asym',
                'r_robot_check', 'r_duration_robot_check', 'c_duration_transfer', 'q1_ok_count', 'q2_ok_count',
                'q3_ok_count', 'q4_ok_count', 'q5_idle_avg', 'q5_idle_stddev', 'q6_duration', 'calculated',
                'evaluation_status', 'evaluation_reasons', 'created_at', 'updated_at',
            ] as $column) {
                $table->string($column)->nullable();
            }
        });
    }

    public function test_each_program_gets_its_own_event(): void
    {
        $service = new QualityEvaluatorService;
        $events = [];
        foreach ([FirstProgram::CHALLENGE->value, FirstProgram::FUTURE_8->value] as $program) {
            $run = DB::table('q_run')->insertGetId(['name' => 'test', 'selection' => json_encode([
                'first_program' => $program, 'min_teams' => 8, 'max_teams' => 8, 'jury_lanes' => [2],
                'tables' => [2, 4], 'jury_rounds' => [3, 4, 5, 6], 'robot_check' => ['off'],
            ])]);
            $service->generateQPlansFromSelection($run);

            $plans = DB::table('q_plan')->where('q_run', $run)->pluck('plan');
            $this->assertNotEmpty($plans, "program {$program}");
            $planEvents = DB::table('plan')->whereIn('id', $plans)->distinct()->pluck('event');
            $this->assertCount(1, $planEvents);
            $events[$program] = $planEvents->first();

            $this->assertEquals([$program], DB::table('event_program')->where('event', $events[$program])
                ->pluck('first_program')->map(fn ($p) => (int) $p)->all());

            // No parameters of another program
            $other = $program === FirstProgram::CHALLENGE->value ? 'f8_' : 'c_';
            $this->assertSame(0, DB::table('plan_param_value as v')
                ->join('m_parameter as m', 'm.id', '=', 'v.parameter')
                ->whereIn('v.plan', $plans)->where('m.name', 'like', $other.'%')->count());
        }

        $this->assertNotEquals($events[FirstProgram::CHALLENGE->value], $events[FirstProgram::FUTURE_8->value]);
    }
}

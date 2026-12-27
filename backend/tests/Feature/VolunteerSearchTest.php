<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Models\MMatch;
use App\Services\MatchPlanOptimizer;
use App\Services\VolunteerSearchFinder;
use App\Support\VolunteerSearch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

/** 15 Challenge teams, 5 jury groups, 4 tables, 3 game rounds; times from a generated plan. */
class VolunteerSearchTest extends TestCase
{
    private const COMBINATION = [15, 5, 4, 3];

    protected function setUp(): void
    {
        parent::setUp();
        GeneratorSchema::create();
        Schema::create('q_run', function ($table) {
            $table->id();
            $table->integer('qplans_total');
        });
        Schema::create('q_plan', function ($table) {
            $table->id();
            foreach (['plan', 'q_run', 'first_program', 'c_teams', 'j_lanes', 'r_tables'] as $column) {
                $table->integer($column);
            }
        });
    }

    public function test_the_search_and_the_generated_plan_agree(): void
    {
        $plan = $this->generate(robotCheck: 0);
        $this->massTest([$plan]);
        $matches = DB::table('match')->where('plan', $plan)->get()->map(fn ($row) => (array) $row)->all();

        // Cost per place: 20 no team fits, +4 not even with little time, +2 nobody at all.
        $cost = ['ok' => 0, 'tight' => 20, 'later' => 24, 'none' => 26];
        $expected = DB::table('match')->where('plan', $plan)->whereNotNull('volunteer_fit')->pluck('volunteer_fit')
            ->sum(fn ($fit) => $cost[$fit]);

        $this->assertGreaterThan(0, $expected);
        $this->assertSame($expected, $this->find()->rate($matches));
    }

    public function test_only_pauses_may_get_worse(): void
    {
        $this->massTest([$this->generate(robotCheck: 0), $this->generate(robotCheck: 1)]);
        $search = $this->find();
        [$teams, $lanes, $tables, $rounds] = self::COMBINATION;
        $stored = MMatch::storedPlan(3, $teams, $lanes, $tables, $rounds, false)->toArray();
        $optimizer = app(MatchPlanOptimizer::class);

        $matches = $optimizer->optimize(FirstProgram::CHALLENGE, $teams, $lanes, $tables, 3.0, 1, $rounds, $search, $stored);

        $rank = fn ($plan) => $optimizer->rank(FirstProgram::CHALLENGE, $plan, $teams, $lanes, $tables, $rounds, $search);
        for ($goal = 0; $goal < 4; $goal++) {
            $this->assertLessThanOrEqual($rank($stored)[$goal], $rank($matches)[$goal]);
        }
        $this->assertLessThan($rank($stored)[4], $rank($matches)[4]);
        $better = fn ($new, $old) => $optimizer->isBetter(FirstProgram::CHALLENGE, $new, $old, $teams, $lanes, $tables, $rounds, $search);
        $this->assertTrue($better($matches, $stored));
        $this->assertFalse($better($stored, $matches));
        $this->assertFalse($better($matches, $matches));
    }

    public function test_times_come_from_the_last_mass_test_and_only_for_odd_team_counts(): void
    {
        $this->assertNull($this->find());

        $plan = $this->generate(robotCheck: 0);
        $this->massTest([$plan], total: 1); // the check of a single plan
        $this->assertNull($this->find());

        $this->massTest([$plan]);
        $this->assertNotNull($this->find());
        $this->assertNull(app(VolunteerSearchFinder::class)->find(FirstProgram::CHALLENGE, 15, 5, 4, 4));
        $this->assertNull(app(VolunteerSearchFinder::class)->find(FirstProgram::CHALLENGE, 16, 5, 4, 3));
        $this->assertNull(app(VolunteerSearchFinder::class)->find(FirstProgram::CHALLENGE, 3, 1, 2, 3));
    }

    private function find(): ?VolunteerSearch
    {
        return app(VolunteerSearchFinder::class)->find(FirstProgram::CHALLENGE, ...self::COMBINATION);
    }

    private function generate(int $robotCheck): int
    {
        [$teams, $lanes, $tables] = self::COMBINATION;
        $plan = GeneratorSchema::plan([3], [
            'c_mode' => 1, 'c_teams' => $teams, 'j_lanes' => $lanes, 'r_tables' => $tables, 'r_robot_check' => $robotCheck,
        ]);
        PlanGeneratorCore::generate($plan);

        return $plan;
    }

    /** @param  list<int>  $plans */
    private function massTest(array $plans, int $total = 200): void
    {
        [$teams, $lanes, $tables] = self::COMBINATION;
        $run = DB::table('q_run')->insertGetId(['qplans_total' => $total]);
        foreach ($plans as $plan) {
            DB::table('q_plan')->insert([
                'plan' => $plan, 'q_run' => $run, 'first_program' => 3, 'c_teams' => $teams, 'j_lanes' => $lanes, 'r_tables' => $tables,
            ]);
        }
    }
}

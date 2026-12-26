<?php

namespace Tests\Feature;

use App\Core\PlanGeneratorCore;
use App\Enums\FirstProgram;
use App\Services\BriefingParameterConversion;
use Illuminate\Support\Facades\DB;
use Tests\Support\GeneratorSchema;
use Tests\TestCase;

class BriefingParameterConversionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        GeneratorSchema::create();
        foreach (glob(database_path('migrations/2026_12_19_*.php')) as $migration) {
            (require $migration)->up();
        }
    }

    public function test_changed_settings_become_signed_distances_and_the_old_values_go(): void
    {
        $plan = $this->plan([
            'c_ready_opening_c' => 5, 'j_briefing_after_opening' => 1, 'r_ready_briefing' => 20,
            'f8_r_briefing_after_opening' => 1, 'f8_r_ready_briefing' => 15,
        ]);

        app(BriefingParameterConversion::class)->convert($plan);

        $this->assertSame([
            'c_briefing_gap_c' => -5,
            'c_briefing_gap_j' => 10,  // flipped, with the untouched distance after the opening
            'f8_briefing_gap_r' => 15,
        ], $this->distances($plan)); // r_ready_briefing has no effect while the referee briefing is before
        $this->assertSame(0, $this->oldValues($plan));
    }

    public function test_the_generator_converts_the_plan_it_generates_only(): void
    {
        $plan = $this->plan(['c_teams' => 12, 'j_lanes' => 3, 'r_tables' => 4, 'j_briefing_after_opening' => 1]);
        $other = $this->plan(['j_briefing_after_opening' => 1]);

        PlanGeneratorCore::generate($plan);

        $this->assertSame(['c_briefing_gap_j' => 10], $this->distances($plan));
        $this->assertSame(0, $this->oldValues($plan));
        $this->assertSame(1, $this->oldValues($other));
    }

    public function test_values_set_with_the_new_parameters_win(): void
    {
        $plan = $this->plan(['c_ready_opening_j' => 20, 'c_briefing_gap_j' => -10]);

        app(BriefingParameterConversion::class)->convert($plan);
        app(BriefingParameterConversion::class)->convert($plan);

        $this->assertSame(['c_briefing_gap_j' => -10], $this->distances($plan));
        $this->assertSame(0, $this->oldValues($plan));
    }

    private function oldValues(int $plan): int
    {
        return DB::table('plan_param_value as v')
            ->join('m_parameter as p', 'p.id', '=', 'v.parameter')
            ->where('v.plan', $plan)
            ->where(fn ($query) => $query
                ->where('p.name', 'like', '%ready_opening%')
                ->orWhere('p.name', 'like', '%ready_briefing%')
                ->orWhere('p.name', 'like', '%briefing_after_opening%'))
            ->count();
    }

    private function plan(array $params): int
    {
        return GeneratorSchema::plan([FirstProgram::CHALLENGE->value], $params);
    }

    /** @return array<string, int> */
    private function distances(int $plan): array
    {
        return DB::table('plan_param_value as v')
            ->join('m_parameter as p', 'p.id', '=', 'v.parameter')
            ->where('v.plan', $plan)
            ->where('p.name', 'like', '%briefing_gap%')
            ->orderBy('p.name')
            ->pluck('v.set_value', 'p.name')
            ->map(fn ($value) => (int) $value)
            ->all();
    }
}

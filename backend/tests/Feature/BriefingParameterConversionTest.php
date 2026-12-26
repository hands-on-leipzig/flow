<?php

namespace Tests\Feature;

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
    }

    public function test_changed_settings_become_signed_distances(): void
    {
        $plan = $this->plan([
            'c_ready_opening_c' => 5, 'j_briefing_after_opening' => 1, 'r_ready_briefing' => 20,
            'f8_r_briefing_after_opening' => 1, 'f8_r_ready_briefing' => 15,
        ]);

        app(BriefingParameterConversion::class)->convert();

        $this->assertSame([
            'c_briefing_gap_c' => -5,
            'c_briefing_gap_j' => 10,  // flipped, with the untouched distance after the opening
            'f8_briefing_gap_r' => 15,
        ], $this->distances($plan)); // r_ready_briefing has no effect while the referee briefing is before
    }

    public function test_untouched_plans_and_existing_values_stay(): void
    {
        $untouched = $this->plan([]);
        $plan = $this->plan(['c_ready_opening_j' => 20, 'c_briefing_gap_j' => -10]);
        $conversion = app(BriefingParameterConversion::class);

        $this->assertSame(0, $conversion->convert());
        $this->assertSame(0, $conversion->convert());
        $this->assertSame([], $this->distances($untouched));
        $this->assertSame(['c_briefing_gap_j' => -10], $this->distances($plan));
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

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Carries the briefing settings a plan has changed (distance before/after the opening, flip) over to the
 * signed distance parameters. Existing values of the new parameters are never overwritten, so it can run again.
 */
final class BriefingParameterConversion
{
    /** New parameter => [old distance before, old flip flag, old distance after]; coaches cannot flip. */
    private const MAP = [
        'e1_briefing_gap_t' => ['e_ready_opening', null, null],
        'e2_briefing_gap_t' => ['e_ready_opening', null, null],
        'e1_briefing_gap_j' => ['e_ready_opening', 'e_briefing_after_opening_j', 'e_ready_briefing'],
        'e2_briefing_gap_j' => ['e_ready_opening', 'e_briefing_after_opening_j', 'e_ready_briefing'],
        'c_briefing_gap_c' => ['c_ready_opening_c', null, null],
        'c_briefing_gap_j' => ['c_ready_opening_j', 'j_briefing_after_opening', 'j_ready_briefing'],
        'c_briefing_gap_r' => ['c_ready_opening_r', 'r_briefing_after_opening', 'r_ready_briefing'],
        'f8_briefing_gap_c' => ['f8_ready_opening_c', null, null],
        'f8_briefing_gap_j' => ['f8_ready_opening_j', 'f8_j_briefing_after_opening', 'f8_j_ready_briefing'],
        'f8_briefing_gap_r' => ['f8_ready_opening_r', 'f8_r_briefing_after_opening', 'f8_r_ready_briefing'],
    ];

    /**
     * @return int Number of values written.
     */
    public function convert(?int $planId = null): int
    {
        $oldNames = array_values(array_unique(array_filter(array_merge(...array_values(self::MAP)))));
        $old = DB::table('m_parameter')->whereIn('name', $oldNames)->get(['id', 'name', 'value'])->keyBy('id');
        $new = DB::table('m_parameter')->whereIn('name', array_keys(self::MAP))->get(['id', 'name', 'value'])->keyBy('name');

        if ($new->count() !== count(self::MAP)) {
            throw new \RuntimeException('Briefing parameters are missing in m_parameter.');
        }

        $defaults = $old->pluck('value', 'name')->all();

        $changed = DB::table('plan_param_value')
            ->whereIn('parameter', $old->keys()->all())
            ->whereNotNull('set_value')
            ->when($planId !== null, fn ($query) => $query->where('plan', $planId))
            ->get(['plan', 'parameter', 'set_value'])
            ->groupBy('plan');

        $written = 0;
        foreach ($changed as $plan => $rows) {
            $values = $defaults;
            foreach ($rows as $row) {
                $values[$old[$row->parameter]->name] = $row->set_value;
            }

            foreach (self::MAP as $name => [$before, $flag, $after]) {
                $distance = $flag !== null && (int) $values[$flag]
                    ? (int) $values[$after]
                    : -(int) $values[$before];

                if ($distance === (int) $new[$name]->value) {
                    continue;
                }

                $key = ['plan' => $plan, 'parameter' => $new[$name]->id];
                $existing = DB::table('plan_param_value')->where($key)->first();
                if ($existing !== null && $existing->set_value !== null) {
                    continue;
                }

                DB::table('plan_param_value')->updateOrInsert($key, ['set_value' => (string) $distance]);
                $written++;
            }
        }

        return $written;
    }
}

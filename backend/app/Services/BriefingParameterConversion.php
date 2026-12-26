<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Moves the old briefing settings of a plan (distance before/after the opening, flip) to the signed
 * distance parameters and removes the old values. Runs with every generator run; only the first one finds any.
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

    public function convert(int $planId): void
    {
        $oldNames = array_values(array_unique(array_filter(array_merge(...array_values(self::MAP)))));
        $old = DB::table('m_parameter')->whereIn('name', $oldNames)->get(['id', 'name', 'value'])->keyBy('id');

        $rows = DB::table('plan_param_value')
            ->where('plan', $planId)
            ->whereIn('parameter', $old->keys()->all())
            ->get(['parameter', 'set_value']);
        if ($rows->isEmpty()) {
            return;
        }

        $new = DB::table('m_parameter')->whereIn('name', array_keys(self::MAP))->get(['id', 'name', 'value'])->keyBy('name');
        if ($new->count() !== count(self::MAP)) {
            throw new \RuntimeException('Briefing parameters are missing in m_parameter.');
        }

        $values = $old->pluck('value', 'name')->all();
        foreach ($rows as $row) {
            if ($row->set_value !== null) {
                $values[$old[$row->parameter]->name] = $row->set_value;
            }
        }

        DB::transaction(function () use ($planId, $old, $new, $values) {
            foreach (self::MAP as $name => [$before, $flag, $after]) {
                $distance = $flag !== null && (int) $values[$flag]
                    ? (int) $values[$after]
                    : -(int) $values[$before];

                if ($distance === (int) $new[$name]->value) {
                    continue;
                }

                // A value set with the new parameters wins over the old one.
                $key = ['plan' => $planId, 'parameter' => $new[$name]->id];
                if (DB::table('plan_param_value')->where($key)->whereNotNull('set_value')->exists()) {
                    continue;
                }

                DB::table('plan_param_value')->updateOrInsert($key, ['set_value' => (string) $distance]);
            }

            DB::table('plan_param_value')->where('plan', $planId)->whereIn('parameter', $old->keys()->all())->delete();
        });
    }
}

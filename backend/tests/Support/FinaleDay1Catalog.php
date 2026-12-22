<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Activity types and parameters of the "Future-Aktivität Tag 1" (finale, level 3). It runs like the Live
 * Challenge, with its own durations; seen by the same roles as the Future jury. Written once into the dev
 * database; tests add them for as long as the export in the repo lacks them.
 */
final class FinaleDay1Catalog
{
    /** code => [name, name_preview, sequence, Future jury type whose roles see it, role, description] */
    public const TYPES = [
        'f8_d1_package' => ['Future-Aktivität Tag 1', 'Runde', 91, 'f8_j_package', null, 'Die Future-Aktivität Tag 1 gibt es nur beim Finale.'],
        'f8_d1_with_team' => ['Future-Aktivität Tag 1: Aktion', 'Aktion', 92, 'f8_j_with_team', 22, 'Das Team ist bei der Future-Aktivität Tag 1.'],
        'f8_d1_scoring' => ['Future-Aktivität Tag 1: Notizen', 'Ohne Team', 93, 'f8_j_scoring', 22, 'Nachdem das Team den Raum verlassen hat, notieren die Juror:innen das Ergebnis.'],
        'f8_d1_deliberations' => ['Future-Aktivität Tag 1: Auswertung', 'Auswertung', 95, 'f8_j_deliberations', 29, 'Alle Juror:innen bringen die Ergebnisse der Future-Aktivität Tag 1 zusammen.'],
    ];

    /** name => [context, value, min, max, sequence, ui_label, ui_description]; same values as the Live Challenge. */
    public const PARAMETERS = [
        'f8_d1_duration_with_team' => ['protected', 35, 5, 60, 27, 'Future-Aktivität Tag 1 Dauer mit Team', 'Dauer pro Team'],
        'f8_d1_duration_scoring' => ['protected', 5, 5, 60, 28, 'Future-Aktivität Tag 1 Dauer ohne Team', 'Dauer Besprechung nachdem das Team den Raum verlassen hat'],
        'f8_d1_duration_break_short' => ['protected', 10, 5, 60, 29, 'Future-Aktivität Tag 1 Dauer kleine Pause', 'Dauer Pause zwischen zwei Teams'],
        'f8_d1_duration_break_long' => ['expert', 20, 10, 30, 68, 'Future-Aktivität Tag 1 Dauer große Pause', 'Dauer Pause nach der Hälfte der Runden'],
        'f8_d1_ready_deliberations' => ['expert', 20, 5, 20, 69, 'Future-Aktivität Tag 1 Wechsel zur Auswertung', 'Dauer des Wechsels vom letzten Team zur Auswertung'],
        'f8_d1_duration_deliberations' => ['expert', 30, 30, 45, 70, 'Future-Aktivität Tag 1 Dauer Auswertung', 'Dauer der Auswertung'],
    ];

    /** Adds what is missing; returns the codes and names it added. */
    public static function ensure(): array
    {
        $added = [];
        $activityType = DB::table('m_activity_type_detail')->where('code', 'f8_j_with_team')->value('activity_type');

        foreach (self::TYPES as $code => [$name, $preview, $sequence, $like, $role, $description]) {
            if (DB::table('m_activity_type_detail')->where('code', $code)->exists()) {
                continue;
            }
            $id = (int) DB::table('m_activity_type_detail')->max('id') + 1;
            DB::table('m_activity_type_detail')->insert([
                'id' => $id, 'name' => $name, 'code' => $code, 'presence' => 'punctual', 'public_time' => 0,
                'name_preview' => $preview, 'sequence' => $sequence, 'first_program' => 8, 'description' => $description,
                'link' => '', 'activity_type' => $activityType, 'role' => $role,
            ]);
            $likeId = DB::table('m_activity_type_detail')->where('code', $like)->value('id');
            foreach (DB::table('m_visibility')->where('activity_type_detail', $likeId)->pluck('role') as $seenBy) {
                DB::table('m_visibility')->insert(['activity_type_detail' => $id, 'role' => $seenBy]);
            }
            $added[] = $code;
        }

        foreach (self::PARAMETERS as $name => [$context, $value, $min, $max, $sequence, $label, $description]) {
            if (DB::table('m_parameter')->where('name', $name)->exists()) {
                continue;
            }
            DB::table('m_parameter')->insert([
                'name' => $name, 'context' => $context, 'level' => 3, 'type' => 'integer', 'value' => (string) $value,
                'min' => (string) $min, 'max' => (string) $max, 'step' => '5', 'first_program' => 8,
                'sequence' => $sequence, 'ui_label' => $label, 'ui_description' => $description,
            ]);
            $added[] = $name;
        }

        return $added;
    }
}

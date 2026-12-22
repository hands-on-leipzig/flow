<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Finale day 1 for Future as for Challenge (level 3): the "Future-Aktivität Tag 1" runs like the Live
 * Challenge, with its own durations and its own people; Future referees get briefing and debriefing, the
 * Future jury its briefing on day 1; the opening on day 1 is joint. Written once into the dev database;
 * tests add it for as long as the export in the repo lacks it.
 */
final class FinaleDay1Catalog
{
    /** Future roles: team, audience; and everyone's audience. */
    private const TEAM = 21;

    private const AUDIENCE = 24;

    private const EVERYONE = 14;

    /** Own roles, like LC Juror:in and LC Verantwortliche:r. */
    public const ROLES = [
        'jury' => ['name' => 'FA Juror:in', 'name_short' => 'FA', 'sequence' => 31, 'description' => 'Leitet die Future-Aktivität Tag 1',
            'differentiation_parameter' => 'lane', 'preview_matrix' => 1, 'pdf_export' => 1, 'public_plan' => 1, 'staffable' => 1, 'group_label' => 'FA Jury-Gruppe'],
        'lead' => ['name' => 'FA Verantwortliche:r', 'name_short' => null, 'sequence' => 30, 'description' => 'Verantwortlich für die Future-Aktivität Tag 1',
            'differentiation_parameter' => null, 'preview_matrix' => 0, 'pdf_export' => 0, 'public_plan' => 0, 'staffable' => 1, 'group_label' => null],
    ];

    /**
     * code => [name, name_preview, sequence, activity type as of code, own role, roles that see it, description].
     * A role is an id, a key of ROLES, or 'like:<code>' for every role that sees that code.
     */
    public const TYPES = [
        'f8_d1_briefing' => ['Future-Aktivität Tag 1 Jury-Briefing', 'Briefing', 90, 'f8_j_with_team', 'lead', ['jury'], 'Im Briefing lernen die Juror:innen die Aufgabe und den Zeitplan der Future-Aktivität Tag 1 kennen.'],
        'f8_d1_package' => ['Future-Aktivität Tag 1', 'Runde', 91, 'f8_j_with_team', null, [self::TEAM, self::AUDIENCE, self::EVERYONE, 'jury'], 'Die Future-Aktivität Tag 1 gibt es nur beim Finale.'],
        'f8_d1_with_team' => ['Future-Aktivität Tag 1: Aktion', 'Aktion', 92, 'f8_j_with_team', 'jury', [self::TEAM, self::AUDIENCE, self::EVERYONE, 'jury'], 'Das Team ist bei der Future-Aktivität Tag 1.'],
        'f8_d1_scoring' => ['Future-Aktivität Tag 1: Notizen', 'Ohne Team', 93, 'f8_j_with_team', 'jury', ['jury'], 'Nachdem das Team den Raum verlassen hat, notieren die Juror:innen das Ergebnis.'],
        'f8_d1_deliberations' => ['Future-Aktivität Tag 1: Auswertung', 'Auswertung', 95, 'f8_j_with_team', 'lead', ['jury', 'lead'], 'Alle Juror:innen bringen die Ergebnisse der Future-Aktivität Tag 1 zusammen.'],
        'f8_r_debriefing' => ['Schiedsrichter:innen-Debriefing', 'Debrief', 49, 'f8_r_briefing', 30, ['like:f8_r_briefing'], 'Im Schiedsrichter:innen-Debriefing besprechen die Schiedsrichter:innen besondere Erlebnisse des Tages und mögliche Anpassungen für den nächsten Tag.'],
        'f8_j_briefing_day_1' => ['Jury Briefing (Tag 1)', 'Briefing', 98, 'f8_j_with_team', 29, [22], 'Das Jury-Briefing (an Tag 1) sorgt dafür, dass alle nach den selben Kriterien bewerten.'],
    ];

    /** Own activity type, like "Live Challenge": own column and colour in the Überblick. */
    public const ACTIVITY_TYPE = ['name' => 'Future-Aktivität', 'sequence' => 780, 'first_program' => 8, 'overview_plan_column' => 'Future-Aktivität'];

    /** The opening on day 1 becomes joint: column "Allgemein", seen by everyone the joint C+F8 opening reaches. */
    public const JOINT_OPENING = 'c_opening_day_1';

    /** name => [context, value, min, max, sequence, ui_label, ui_description, program (default Future; null = joint)]. */
    public const PARAMETERS = [
        'f8_d1_duration_with_team' => ['protected', 35, 5, 60, 27, 'Future-Aktivität Tag 1 Dauer mit Team', 'Dauer pro Team'],
        'f8_d1_duration_scoring' => ['protected', 5, 5, 60, 28, 'Future-Aktivität Tag 1 Dauer ohne Team', 'Dauer Besprechung nachdem das Team den Raum verlassen hat'],
        'f8_d1_duration_break_short' => ['protected', 10, 5, 60, 29, 'Future-Aktivität Tag 1 Dauer kleine Pause', 'Dauer Pause zwischen zwei Teams'],
        'f8_d1_duration_break_long' => ['expert', 20, 10, 30, 68, 'Future-Aktivität Tag 1 Dauer große Pause', 'Dauer Pause nach der Hälfte der Runden'],
        'f8_d1_ready_deliberations' => ['expert', 20, 5, 20, 69, 'Future-Aktivität Tag 1 Wechsel zur Auswertung', 'Dauer des Wechsels vom letzten Team zur Auswertung'],
        'f8_d1_duration_deliberations' => ['expert', 30, 30, 45, 70, 'Future-Aktivität Tag 1 Dauer Auswertung', 'Dauer der Auswertung'],
        'f8_d1_duration_briefing' => ['expert', 45, 15, 60, 66, 'Future-Aktivität Tag 1 Dauer Juror:innen-Briefing', 'Dauer des Briefings der Future-Aktivität Tag 1'],
        'f8_r_duration_debriefing' => ['expert', 15, 5, 60, 72, 'Future 8+ Dauer Schiedsrichter:innen-Debriefing Tag 1', 'Dauer des Debriefings nach der zweiten Testrunde'],
        'f8_j_duration_briefing_day_1' => ['expert', 60, 15, 90, 73, 'Future 8+ Dauer Jury-Briefing Tag 1', 'Dauer des Jury-Briefings am Ende von Tag 1'],
        'f_duration_flip' => ['expert', 5, 0, 30, 75, 'Pause zwischen Spielrunde und Robot-Game-Runde', 'Am Finale-Tag 2 wechseln sich Spielrunden und Robot-Game-Runden ab, mit dieser Pause dazwischen', null],
        'f8_j_ready_briefing_day_1' => ['expert', 15, 5, 30, 74, 'Future 8+ Wechsel zum Jury-Briefing Tag 1', 'Zeit vom Ende des Programms bis zum Jury-Briefing an Tag 1'],
    ];

    /** Adds what is missing; returns the roles, codes and names it added. */
    public static function ensure(): array
    {
        $added = [];

        $roles = [];
        foreach (self::ROLES as $key => $role) {
            $roles[$key] = DB::table('m_role')->where('name', $role['name'])->where('first_program', 8)->value('id');
            if ($roles[$key] === null) {
                $roles[$key] = (int) DB::table('m_role')->max('id') + 1;
                DB::table('m_role')->insert(['id' => $roles[$key], 'first_program' => 8] + $role);
                $added[] = $role['name'];
            }
        }
        $role = fn (int|string|null $key) => is_string($key) ? $roles[$key] : $key;
        $atd = fn (string $code) => DB::table('m_activity_type_detail')->where('code', $code)->first();

        foreach (self::TYPES as $code => [$name, $preview, $sequence, $typeOf, $own, $seenBy, $description]) {
            if (DB::table('m_activity_type_detail')->where('code', $code)->exists()) {
                continue;
            }
            $id = (int) DB::table('m_activity_type_detail')->max('id') + 1;
            DB::table('m_activity_type_detail')->insert([
                'id' => $id, 'name' => $name, 'code' => $code, 'presence' => 'punctual', 'public_time' => 0,
                'name_preview' => $preview, 'sequence' => $sequence, 'first_program' => 8, 'description' => $description,
                'link' => '', 'activity_type' => $atd($typeOf)->activity_type, 'role' => $role($own),
            ]);
            $visible = [];
            foreach ($seenBy as $key) {
                $visible = [...$visible, ...(is_string($key) && str_starts_with($key, 'like:')
                    ? DB::table('m_visibility')->where('activity_type_detail', $atd(substr($key, 5))->id)->pluck('role')->all()
                    : [$role($key)])];
            }
            foreach (array_unique($visible) as $seen) {
                DB::table('m_visibility')->insert(['activity_type_detail' => $id, 'role' => $seen]);
            }
            $added[] = $code;
        }

        $type = DB::table('m_activity_type')->where('name', self::ACTIVITY_TYPE['name'])->value('id');
        if ($type === null) {
            $type = (int) DB::table('m_activity_type')->max('id') + 1;
            DB::table('m_activity_type')->insert(['id' => $type] + self::ACTIVITY_TYPE);
            $added[] = self::ACTIVITY_TYPE['name'];
        }
        $moved = DB::table('m_activity_type_detail')->where('code', 'like', 'f8\_d1\_%')->where('activity_type', '!=', $type)->update(['activity_type' => $type]);
        if ($moved > 0) {
            $added[] = "{$moved} Typen in Spalte ".self::ACTIVITY_TYPE['overview_plan_column'];
        }

        $opening = $atd(self::JOINT_OPENING);
        $joint = $atd('c+f8_opening');
        if ($opening && $joint && $opening->first_program !== null) {
            DB::table('m_activity_type_detail')->where('id', $opening->id)->update([
                'activity_type' => $joint->activity_type, 'first_program' => null, 'role' => $joint->role,
                'description' => 'Gemeinsame Eröffnung vor Live Challenge, Future-Aktivität Tag 1 und Testrunden',
            ]);
            $seen = DB::table('m_visibility')->where('activity_type_detail', $opening->id)->pluck('role')->all();
            $wanted = [...DB::table('m_visibility')->where('activity_type_detail', $joint->id)->pluck('role')->all(), $roles['jury'], $roles['lead']];
            foreach (array_diff(array_unique($wanted), $seen) as $missing) {
                DB::table('m_visibility')->insert(['activity_type_detail' => $opening->id, 'role' => $missing]);
            }
            $added[] = self::JOINT_OPENING.' (gemeinsam)';
        }

        foreach (self::PARAMETERS as $name => $parameter) {
            [$context, $value, $min, $max, $sequence, $label, $description] = $parameter;
            $program = array_key_exists(7, $parameter) ? $parameter[7] : 8;
            if (DB::table('m_parameter')->where('name', $name)->exists()) {
                continue;
            }
            DB::table('m_parameter')->insert([
                'name' => $name, 'context' => $context, 'level' => 3, 'type' => 'integer', 'value' => (string) $value,
                'min' => (string) $min, 'max' => (string) $max, 'step' => '5', 'first_program' => $program,
                'sequence' => $sequence, 'ui_label' => $label, 'ui_description' => $description,
            ]);
            $added[] = $name;
        }

        return $added;
    }
}

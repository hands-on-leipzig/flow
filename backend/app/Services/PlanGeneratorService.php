<?php

namespace App\Services;

use App\Models\MSupportedPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Support\Finale;
use App\Support\FutureRounds;
use App\Support\PlanParameter;
use App\Support\ProgramPresence;
use App\Support\Helpers;
use App\Jobs\GeneratePlanJob;
use App\Enums\FirstProgram;
use App\Enums\GeneratorStatus;
use App\Support\ExtraBlockActivityTypeCode;
use App\Support\TableFieldLabels;

class PlanGeneratorService
{
    public function isSupported(int $planId): array
    {
        // Parameter laden
        $params = PlanParameter::load($planId);
        $presence = ProgramPresence::forPlan($planId, $params);

        // --- Finale prüfen ---
        // The finale (level 3) plans exactly one combination for both programs, see Finale.
        if ($params->get('g_finale')) {
            $problem = $this->finaleProblem($params, $presence);
            if ($problem !== null) {
                Log::warning('Unsupported finale plan', ['plan_id' => $planId, 'problem' => $problem]);

                return [
                    'supported' => false,
                    'error' => 'Das Finale braucht 16 Challenge- und 16 Future-Teams',
                    'details' => $problem,
                ];
            }
        } else {
            // --- Challenge prüfen (non-finale events) ---
            if ($presence->challengeShapedOn(FirstProgram::CHALLENGE->value)) {
                $cTeams = (int) ($params->get('c_teams') ?? 0);
                $jLanes = $params->get("j_lanes");
                $rTables = $params->get("r_tables");

                if ($jLanes === null || $jLanes === '') {
                    return [
                        'supported' => false,
                        'error' => 'Challenge-Konfiguration unvollständig',
                        'details' => 'Jury-Spuren (j_lanes) sind nicht gesetzt. Bitte wähle eine gültige Spuranzahl.',
                    ];
                }

                $jLanes = (int) $jLanes;
                $rTables = $rTables === null || $rTables === '' ? null : (int) $rTables;

                $ok = $this->checkSupportedPlan(
                    FirstProgram::CHALLENGE->value,
                    $cTeams,
                    $jLanes,
                    $rTables
                );

                if (!$ok) {
                    Log::warning('Unsupported Challenge plan', [
                        'plan_id' => $planId,
                        'teams' => $cTeams,
                        'lanes' => $jLanes,
                        'tables' => $rTables,
                    ]);
                    return [
                        'supported' => false,
                        'error' => 'Challenge-Konfiguration wird nicht unterstützt',
                        'details' => "Die Kombination aus Challenge-Teams ({$cTeams}), Spuren ({$jLanes}) und ".TableFieldLabels::plural(FirstProgram::CHALLENGE->value).' ('.($rTables ?? '–').") wird nicht unterstützt. Bitte überprüfe diese Parameter."
                    ];
                }
            }
        }

        // --- Explore prüfen ---
        if ($presence->exploreOn()) {
            if ((int) ($params->get('e1_teams') ?? 0) > 0) {
                $e1Teams = (int) ($params->get('e1_teams') ?? 0);
                $e1Lanes = $params->get('e1_lanes');

                if ($e1Lanes === null || $e1Lanes === '') {
                    return [
                        'supported' => false,
                        'error' => 'Explore Vormittag-Konfiguration unvollständig',
                        'details' => 'Explore-Spuren am Vormittag (e1_lanes) sind nicht gesetzt. Bitte wähle eine gültige Spuranzahl.',
                    ];
                }

                $e1Lanes = (int) $e1Lanes;

                $ok = $this->checkSupportedPlan(
                    FirstProgram::EXPLORE->value,
                    $e1Teams,
                    $e1Lanes
                );

                if (! $ok) {
                    Log::warning('Unsupported Explore plan', [
                        'plan_id' => $planId,
                        'teams' => $e1Teams,
                        'lanes' => $e1Lanes,
                    ]);

                    return [
                        'supported' => false,
                        'error' => 'Explore Vormittag-Konfiguration wird nicht unterstützt',
                        'details' => "Die Kombination aus Explore Vormittag-Teams ({$e1Teams}) und Spuren ({$e1Lanes}) wird nicht unterstützt. Bitte überprüfe diese Parameter.",
                    ];
                }
            }

            if ((int) ($params->get('e2_teams') ?? 0) > 0) {
                $e2Teams = (int) ($params->get('e2_teams') ?? 0);
                $e2Lanes = $params->get('e2_lanes');

                if ($e2Lanes === null || $e2Lanes === '') {
                    return [
                        'supported' => false,
                        'error' => 'Explore Nachmittag-Konfiguration unvollständig',
                        'details' => 'Explore-Spuren am Nachmittag (e2_lanes) sind nicht gesetzt. Bitte wähle eine gültige Spuranzahl.',
                    ];
                }

                $e2Lanes = (int) $e2Lanes;

                $ok = $this->checkSupportedPlan(
                    FirstProgram::EXPLORE->value,
                    $e2Teams,
                    $e2Lanes
                );

                if (! $ok) {
                    Log::warning('Unsupported Explore plan', [
                        'plan_id' => $planId,
                        'teams' => $e2Teams,
                        'lanes' => $e2Lanes,
                    ]);

                    return [
                        'supported' => false,
                        'error' => 'Explore Nachmittag-Konfiguration wird nicht unterstützt',
                        'details' => "Die Kombination aus Explore Nachmittag-Teams ({$e2Teams}) und Spuren ({$e2Lanes}) wird nicht unterstützt. Bitte überprüfe diese Parameter.",
                    ];
                }
            }
        }

        // --- Future 8+ prüfen (the finale was checked above) ---
        if (! $params->get('g_finale') && $presence->challengeShapedOn(FirstProgram::FUTURE_8->value)) {
            $f8Teams = (int) ($params->get('f8_teams') ?? 0);
            $f8Lanes = $params->get('f8_lanes');
            $f8Fields = $params->get('f8_fields');

            if ($f8Lanes === null || $f8Lanes === '') {
                return [
                    'supported' => false,
                    'error' => 'Future 8+-Konfiguration unvollständig',
                    'details' => 'Jury-Spuren (f8_lanes) sind nicht gesetzt. Bitte wähle eine gültige Spuranzahl.',
                ];
            }

            $f8Lanes = (int) $f8Lanes;
            $f8Fields = $f8Fields === null || $f8Fields === '' ? null : (int) $f8Fields;

            $f8Rounds = FutureRounds::fromParams($params);

            $ok = $this->checkSupportedPlan(
                FirstProgram::FUTURE_8->value,
                $f8Teams,
                $f8Lanes,
                $f8Fields,
                $f8Rounds
            );

            if (! $ok) {
                Log::warning('Unsupported Future 8+ plan', [
                    'plan_id' => $planId,
                    'teams' => $f8Teams,
                    'lanes' => $f8Lanes,
                    'fields' => $f8Fields,
                    'game_rounds' => $f8Rounds,
                ]);

                return [
                    'supported' => false,
                    'error' => 'Future 8+-Konfiguration wird nicht unterstützt',
                    'details' => 'Die Kombination aus Future 8+-Teams ('.$f8Teams.'), Spuren ('.$f8Lanes.'), '.TableFieldLabels::plural(FirstProgram::FUTURE_8->value).' ('.($f8Fields ?? '–').') und Spielrunden ('.$f8Rounds.') wird nicht unterstützt. Bitte überprüfe diese Parameter.',
                ];
            }
        }

        // --- Challenge + Future: Policy A / B / C all supported ---

        return ['supported' => true];
    }

    /** Why this plan does not fit the finale, in plain German, or null. */
    private function finaleProblem(PlanParameter $params, ProgramPresence $presence): ?string
    {
        $expected = Finale::TEAMS.' Teams, '.Finale::LANES.' Jurygruppen und '.Finale::TABLES.' Tische';
        foreach ([
            FirstProgram::CHALLENGE->value => ['Challenge', 'c_teams', 'j_lanes', 'r_tables'],
            FirstProgram::FUTURE_8->value => ['Future 8+', 'f8_teams', 'f8_lanes', 'f8_fields'],
        ] as $program => [$name, $teams, $lanes, $tables]) {
            if (! $presence->challengeShapedOn($program)) {
                return "{$name} ist aus. Im Finale spielen Challenge und Future 8+.";
            }
            $actual = [(int) $params->get($teams), (int) $params->get($lanes), (int) $params->get($tables)];
            if ($actual !== [Finale::TEAMS, Finale::LANES, Finale::TABLES]) {
                return "{$name}: {$actual[0]} Teams, {$actual[1]} Jurygruppen und {$actual[2]} Tische. Im Finale sind es {$expected}.";
            }
        }

        $catalog = MSupportedPlan::query()
            ->withoutGlobalScope(MSupportedPlan::FINALE_SCOPE)
            ->where('finale', true)
            ->where('first_program', Finale::FIRST_PROGRAM->value)
            ->where('teams', Finale::TEAMS)
            ->where('lanes', Finale::LANES)
            ->where('tables', Finale::TABLES)
            ->exists();

        return $catalog ? null : 'Im Katalog fehlt der Finale-Matchplan (Admin „Matchpläne“ → „Finale“).';
    }

    private function checkSupportedPlan(int $firstProgram, int $teams, int $lanes, ?int $tables = null, ?int $gameRounds = null): bool
    {
        $q = MSupportedPlan::query()
            ->where('first_program', $firstProgram)
            ->where('teams', $teams)
            ->where('lanes', $lanes);

        if (is_null($tables)) {
            $q->whereNull('tables');
        } else {
            $q->where('tables', $tables);
        }

        if ($gameRounds !== null) {
            $q->where(fn ($query) => $query->where('game_rounds', $gameRounds)->orWhereNull('game_rounds'));
        }

        return $q->exists();
    }

    public function prepare(int $planId, string $mode = 'job', ?int $userId = null): void
    {
        // Alte Activities löschen
        DB::table('activity_group')->where('plan', $planId)->delete();

        // Generator-Lauf in s_generator eintragen
        DB::table('s_generator')->insert([
            'plan'  => $planId,
            'user'  => $userId,
            'start' => Carbon::now(),
            'mode'  => $mode,
        ]);

        // Plan-Status aktualisieren
        DB::table('plan')->where('id', $planId)->update([
            'generator_status' => GeneratorStatus::RUNNING->value,
        ]);
    }

    public function dispatchJob(int $planId, bool $withQualityEvaluation = false, ?int $userId = null): void
    {
        GeneratePlanJob::dispatch($planId, $withQualityEvaluation, $userId);
    }

    public function run(int $planId, bool $withQualityEvaluation = false): void
    {
        try {
            \App\Core\PlanGeneratorCore::generate($planId);

            if ($withQualityEvaluation) {
                $evaluator = new QualityEvaluatorService();
                $evaluator->evaluatePlanId($planId);
            }

            $this->finalize($planId, GeneratorStatus::DONE);
        } catch (\Throwable $e) {
            Log::error('Fehler beim Generieren des Plans', [
                'plan_id' => $planId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->finalize($planId, GeneratorStatus::FAILED);
            // Re-throw to allow controller to handle error message formatting
            throw $e;
        }
    }

    public function finalize(int $planId, GeneratorStatus $status): void
    {
        DB::table('s_generator')
            ->where('plan', $planId)
            ->latest('id')
            ->limit(1)
            ->update(['end' => Carbon::now()]);

        DB::table('plan')
            ->where('id', $planId)
            ->update([
                'generator_status' => $status->value,
                'last_change'      => Carbon::now(),
            ]);
    }

    public function status(int $planId): GeneratorStatus
    {
        $value = DB::table('plan')
            ->where('id', $planId)
            ->value('generator_status');
        
        return GeneratorStatus::tryFrom($value) ?? GeneratorStatus::UNKNOWN;
    }

    public function generateLite(int $planId): void
    {
        try {
            // Set generator status to RUNNING (so frontend can track state)
            DB::table('plan')->where('id', $planId)->update([
                'generator_status' => GeneratorStatus::RUNNING->value,
            ]);

            // Schritt 1: Alle activity_groups finden mit passenden activity_type_detail-Codes
            $groupIds = DB::table('activity_group AS ag')
                ->join('m_activity_type_detail AS atd', 'ag.activity_type_detail', '=', 'atd.id')
                ->where('ag.plan', $planId)
                ->whereIn('atd.code', ExtraBlockActivityTypeCode::allFreeCodes())
                ->pluck('ag.id');

            // Schritt 2: Löschen – Activities hängen per FK dran und gehen mit weg
            if ($groupIds->isNotEmpty()) {
                DB::table('activity_group')
                    ->whereIn('id', $groupIds)
                    ->delete();
            }

            // Schritt 3: Neue FreeActivities einsetzen
            $params = \App\Support\PlanParameter::load($planId);
            $writer = new \App\Core\ActivityWriter($planId, $params);
            (new \App\Core\FreeBlockGenerator($writer, $params))->insertFreeActivities();

            // Schritt 4: Slot-Blöcke materialisieren
            app(SlotBlockPlanSyncService::class)->applyToPlan($planId);

            // Set generator status to DONE
            // Note: finalize() also updates s_generator table, but lite generation doesn't create an entry
            // So we only update the plan table status
            DB::table('plan')->where('id', $planId)->update([
                'generator_status' => GeneratorStatus::DONE->value,
                'last_change'      => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Fehler bei der Lite-Generierung des Plans', [
                'plan_id' => $planId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            // Set generator status to FAILED
            DB::table('plan')->where('id', $planId)->update([
                'generator_status' => GeneratorStatus::FAILED->value,
                'last_change'      => Carbon::now(),
            ]);
            throw $e;
        }
}
}
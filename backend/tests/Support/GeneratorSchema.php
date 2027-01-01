<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** In-memory database with the exported m_ tables, enough to run PlanGeneratorCore::generate. */
final class GeneratorSchema
{
    public static function create(): void
    {
        Schema::dropAllTables();

        $export = json_decode(file_get_contents(database_path('exports/main-tables-latest.json')), true);
        foreach ($export as $name => $rows) {
            if (! str_starts_with($name, 'm_') || $rows === []) {
                continue;
            }
            Schema::create($name, function (Blueprint $table) use ($rows) {
                foreach (array_keys($rows[0]) as $column) {
                    match ($column) {
                        'id' => $table->id(),
                        'finale' => $table->string($column)->default('0'), // as in the migration
                        default => $table->string($column)->nullable(),
                    };
                }
            });
            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table($name)->insert($chunk);
            }
        }

        // For as long as the export in the repo lacks the column.
        foreach (['m_match', 'm_supported_plan'] as $name) {
            if (! Schema::hasColumn($name, 'game_rounds')) {
                Schema::table($name, fn (Blueprint $table) => $table->string('game_rounds')->nullable());
            }
        }
        self::addOwnAfternoonRows();
        self::addDeliberationsLead();
        self::addProgramEndRows();
        self::addBriefingDistances();
        self::addExploreGroupBriefingRows();
        self::addReducedTransfer();

        self::table('event', ['name', 'date', 'level', 'days', 'needs_attention', 'needs_attention_checked_at']);
        self::table('event_program', ['event', 'first_program']);
        self::table('plan', ['event', 'name', 'generator_status', 'last_change']);
        self::table('plan_param_value', ['plan', 'parameter', 'set_value']);
        self::table('match', ['plan', 'first_program', 'round', 'match_no', 'table_1', 'table_2', 'table_1_team', 'table_2_team', 'volunteer_team', 'volunteer_fit']);
        self::table('team', ['event', 'first_program', 'name', 'team_number_hot']);
        self::table('team_plan', ['plan', 'team', 'team_number_plan', 'noshow']);
        self::table('publication', ['event', 'level', 'last_change', 'volunteer_public']);
        self::table('extra_block', [
            'plan', 'first_program', 'name', 'description', 'link', 'duration', 'start', 'end', 'room', 'active', 'type', 'public_time',
        ]);
        self::table('slot_block_team', ['extra_block', 'first_program', 'team_number_plan', 'start']);
        self::table('afternoon_block_order', ['plan', 'activity_type_detail', 'sequence']);
        self::table('activity_group', ['plan', 'activity_type_detail', 'explore_group']);
        self::table('activity', [
            'activity_group', 'activity_type_detail', 'start', 'end', 'room_type', 'jury_lane', 'jury_team',
            'table_1', 'table_1_team', 'table_2', 'table_2_team', 'extra_block', 'explore_group', 'slot_team', 'public_time', 'volunteer_team',
        ]);
    }

    /**
     * @param  list<int>  $programs
     * @param  array<string, int|string>  $params
     */
    public static function plan(array $programs, array $params, int $level = 1): int
    {
        $event = DB::table('event')->insertGetId(['date' => '2027-01-16', 'level' => $level, 'days' => $level === 3 ? 2 : 1]);
        foreach ($programs as $program) {
            DB::table('event_program')->insert(['event' => $event, 'first_program' => $program]);
        }
        $plan = DB::table('plan')->insertGetId(['event' => $event]);
        foreach ($params as $name => $value) {
            DB::table('plan_param_value')->insert([
                'plan' => $plan,
                'parameter' => DB::table('m_parameter')->where('name', $name)->value('id'),
                'set_value' => $value,
            ]);
        }

        return $plan;
    }

    /** For as long as the export in the repo lacks the parameters. */
    private static function addDeliberationsLead(): void
    {
        foreach ([
            'j_deliberations_lead' => [3, 0, 30],
            'f8_j_deliberations_lead' => [8, 0, 30],
            'j_ready_awards' => [3, 10, 25],
            'f8_j_ready_awards' => [8, 10, 25],
        ] as $name => [$program, $min, $max]) {
            if (! DB::table('m_parameter')->where('name', $name)->exists()) {
                DB::table('m_parameter')->insert([
                    'name' => $name, 'context' => 'expert', 'level' => 1, 'type' => 'integer',
                    'value' => '15', 'min' => (string) $min, 'max' => (string) $max, 'step' => '5', 'first_program' => $program,
                ]);
            }
        }
    }

    /** The end markers per program, for as long as the export in the repo lacks them. */
    private static function addProgramEndRows(): void
    {
        foreach (['e_end' => 2, 'c_end' => 3, 'f8_end' => 8] as $code => $program) {
            if (DB::table('m_activity_type_detail')->where('code', $code)->exists()) {
                continue;
            }
            $row = (array) DB::table('m_activity_type_detail')->where('code', 'g_end')->first();
            unset($row['id']);
            DB::table('m_activity_type_detail')->insert([...$row, 'code' => $code, 'first_program' => $program]);
        }
    }

    /** The briefing distances, for as long as the export in the repo lacks them. */
    private static function addBriefingDistances(): void
    {
        $rows = [
            'e1_briefing_gap_t' => [2, -5], 'e1_briefing_gap_j' => [2, 20], 'e2_briefing_gap_t' => [2, -5], 'e2_briefing_gap_j' => [2, 20],
            'c_briefing_gap_c' => [3, -5], 'c_briefing_gap_j' => [3, 20], 'c_briefing_gap_r' => [3, 20],
            'f8_briefing_gap_c' => [8, -5], 'f8_briefing_gap_j' => [8, 20], 'f8_briefing_gap_r' => [8, 20],
        ];
        foreach ($rows as $name => [$program, $max]) {
            if (! DB::table('m_parameter')->where('name', $name)->exists()) {
                DB::table('m_parameter')->insert([
                    'name' => $name, 'context' => 'briefing', 'level' => 1, 'type' => 'integer',
                    'value' => '-15', 'min' => '-20', 'max' => (string) $max, 'step' => '5', 'first_program' => $program,
                ]);
            }
        }
        if (! DB::table('m_parameter')->where('name', 'f8_r_duration_briefing_2')->exists()) {
            DB::table('m_parameter')->insert([
                'name' => 'f8_r_duration_briefing_2', 'context' => 'briefing', 'level' => 3, 'type' => 'integer',
                'value' => '15', 'min' => '15', 'max' => '30', 'step' => '5', 'first_program' => 8,
            ]);
        }
    }

    /** The transfer time around a match without scoring, for as long as the export in the repo lacks it. */
    private static function addReducedTransfer(): void
    {
        foreach (['c' => 3, 'f8' => 8] as $prefix => $program) {
            $name = "{$prefix}_duration_transfer_reduced";
            if (! DB::table('m_parameter')->where('name', $name)->exists()) {
                $row = (array) DB::table('m_parameter')->where('name', "{$prefix}_duration_transfer")->first();
                unset($row['id']);
                DB::table('m_parameter')->insert([...$row, 'name' => $name, 'value' => '10']);
            }
        }
    }

    /** @return list<string> "code start-end ..." for every activity, in time order. */
    public static function dump(int $plan): array
    {
        return DB::table('activity as a')
            ->join('activity_group as g', 'g.id', '=', 'a.activity_group')
            ->join('m_activity_type_detail as d', 'd.id', '=', 'a.activity_type_detail')
            ->where('g.plan', $plan)
            ->orderBy('a.start')->orderBy('a.id')
            ->get(['d.code', 'a.start', 'a.end', 'a.jury_lane', 'a.jury_team', 'a.table_1', 'a.table_1_team', 'a.table_2', 'a.table_2_team'])
            ->map(fn ($row) => implode(' ', (array) $row))
            ->all();
    }

    /** One briefing entry per Explore group, for as long as the export in the repo lacks them. */
    private static function addExploreGroupBriefingRows(): void
    {
        foreach (['coach', 'judge'] as $kind) {
            $source = (array) DB::table('m_activity_type_detail')->where('code', "e_briefing_{$kind}")->first();
            unset($source['id']);
            foreach ([1, 2] as $group) {
                $code = "e{$group}_briefing_{$kind}";
                if (DB::table('m_activity_type_detail')->where('code', $code)->exists()) {
                    continue;
                }
                DB::table('m_activity_type_detail')->insert([
                    ...$source,
                    'code' => $code,
                    'name' => $source['name'].($group === 2 ? ' (Nachmittag)' : ''),
                ]);
            }
        }
    }

    /** The rows of the planner's own block, for as long as the export in the repo lacks them. */
    private static function addOwnAfternoonRows(): void
    {
        foreach (['g', 'c', 'f8'] as $prefix) {
            $code = "{$prefix}_afternoon_block";
            if (DB::table('m_activity_type_detail')->where('code', $code)->exists()) {
                continue;
            }
            $row = (array) DB::table('m_activity_type_detail')->where('code', "{$prefix}_free_block")->first();
            unset($row['id']);
            DB::table('m_activity_type_detail')->insert([
                ...$row,
                'code' => $code,
                'name' => 'Eigener Block',
                'presence' => 'punctual',
                'afternoon_chain' => $prefix === 'g' ? 0 : null,
                'afternoon_default' => $prefix === 'g' ? 10 : null,
            ]);
        }
    }

    /** @param  list<string>  $columns */
    private static function table(string $name, array $columns): void
    {
        Schema::create($name, function (Blueprint $table) use ($columns) {
            $table->id();
            foreach ($columns as $column) {
                $table->string($column)->nullable();
            }
        });
    }
}

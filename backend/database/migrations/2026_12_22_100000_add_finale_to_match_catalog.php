<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The finale (level 3) has its own match plan in the catalog, separate from the plans of regular events.
 * Structure only: the finale row is edited in the Dev tables and travels with the export.
 */
return new class extends Migration
{
    /** table => [old unique, new unique, further key columns] */
    private const TABLES = [
        'm_supported_plan' => [
            'm_supported_plan_combination_unique',
            'm_supported_plan_combination_finale_unique',
            [],
        ],
        'm_match' => [
            'm_match_combination_round_match_unique',
            'm_match_combination_finale_round_match_unique',
            ['round', 'match_no'],
        ],
    ];

    private const COMBINATION = ['first_program', 'teams', 'lanes', 'tables', 'game_rounds'];

    public function up(): void
    {
        foreach (self::TABLES as $name => [$old, $new, $rest]) {
            if (! Schema::hasColumn($name, 'finale')) {
                Schema::table($name, fn (Blueprint $table) => $table->boolean('finale')->default(false)->after('game_rounds'));
            }
            $this->swapUnique($name, $old, $new, [...self::COMBINATION, 'finale', ...$rest]);
        }
    }

    /** Fails on the old unique key while a finale plan has the same combination as a regular one. */
    public function down(): void
    {
        foreach (self::TABLES as $name => [$old, $new, $rest]) {
            $this->swapUnique($name, $new, $old, [...self::COMBINATION, ...$rest]);
            if (Schema::hasColumn($name, 'finale')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('finale'));
            }
        }
    }

    /**
     * Create first, then drop: the foreign key on first_program needs an index at all times.
     *
     * @param  list<string>  $columns
     */
    private function swapUnique(string $name, string $from, string $to, array $columns): void
    {
        if (! Schema::hasIndex($name, $to)) {
            Schema::table($name, fn (Blueprint $table) => $table->unique($columns, $to));
        }
        if (Schema::hasIndex($name, $from)) {
            Schema::table($name, fn (Blueprint $table) => $table->dropUnique($from));
        }
    }
};

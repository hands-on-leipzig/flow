<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One combination of teams, lanes and tables may have several match plans, one per number of game rounds
 * (without the test round). Structure only: the values are edited in the Dev tables and travel with the export.
 * NULL = not filled yet, the only plan of its combination (Explore stays NULL).
 */
return new class extends Migration
{
    /** table => [old unique, new unique, further key columns] */
    private const TABLES = [
        'm_supported_plan' => [
            'm_supported_plan_program_teams_lanes_tables_unique',
            'm_supported_plan_combination_unique',
            [],
        ],
        'm_match' => [
            'm_match_program_teams_lanes_tables_round_match_unique',
            'm_match_combination_round_match_unique',
            ['round', 'match_no'],
        ],
    ];

    private const COMBINATION = ['first_program', 'teams', 'lanes', 'tables'];

    public function up(): void
    {
        foreach (self::TABLES as $name => [$old, $new, $rest]) {
            if (! Schema::hasColumn($name, 'game_rounds')) {
                Schema::table($name, fn (Blueprint $table) => $table->unsignedSmallInteger('game_rounds')->nullable()->after('tables'));
            }
            $this->swapUnique($name, $old, $new, [...self::COMBINATION, 'game_rounds', ...$rest]);
        }
    }

    /** Fails on the old unique key while a combination still has more than one number of game rounds. */
    public function down(): void
    {
        foreach (self::TABLES as $name => [$old, $new, $rest]) {
            $this->swapUnique($name, $new, $old, [...self::COMBINATION, ...$rest]);
            if (Schema::hasColumn($name, 'game_rounds')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('game_rounds'));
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

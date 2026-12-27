<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The team that fills the empty place of a match without being scored (odd team count).
 * table_1_team / table_2_team keep 0 there, so nothing scores the match by accident.
 * publication.volunteer_public: whether outputs name that team.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('match') && ! Schema::hasColumn('match', 'volunteer_team')) {
            Schema::table('match', function (Blueprint $table) {
                $table->unsignedInteger('volunteer_team')->nullable();
                $table->string('volunteer_fit', 10)->nullable();
            });
        }

        if (Schema::hasTable('activity') && ! Schema::hasColumn('activity', 'volunteer_team')) {
            Schema::table('activity', function (Blueprint $table) {
                $table->unsignedInteger('volunteer_team')->nullable();
            });
        }

        if (Schema::hasTable('publication') && ! Schema::hasColumn('publication', 'volunteer_public')) {
            Schema::table('publication', function (Blueprint $table) {
                $table->boolean('volunteer_public')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach (['match' => ['volunteer_team', 'volunteer_fit'], 'activity' => ['volunteer_team'], 'publication' => ['volunteer_public']] as $name => $columns) {
            $present = Schema::hasTable($name) ? array_filter($columns, fn ($column) => Schema::hasColumn($name, $column)) : [];
            if ($present !== []) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn(array_values($present)));
            }
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The question a custom column asks in the public form. Empty means the form shows the label.
 */
return new class extends Migration
{
    private const TABLES = ['event_team_field', 'event_volunteer_field'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasTable($name) || Schema::hasColumn($name, 'question')) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) {
                $table->string('question', 255)->nullable()->after('label');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasTable($name) || ! Schema::hasColumn($name, 'question')) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('question');
            });
        }
    }
};

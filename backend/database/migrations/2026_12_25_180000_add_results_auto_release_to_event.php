<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per event: results of a finished round go public by themselves once the next round has started.
 * On by default, as Challenge has done so far.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('event') || Schema::hasColumn('event', 'results_auto_release')) {
            return;
        }

        Schema::table('event', function (Blueprint $table) {
            $table->boolean('results_auto_release')->default(true);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('event') || ! Schema::hasColumn('event', 'results_auto_release')) {
            return;
        }

        Schema::table('event', function (Blueprint $table) {
            $table->dropColumn('results_auto_release');
        });
    }
};

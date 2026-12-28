<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Country of the event as a two-letter code (de, at, ch …), copied from DRAHT. Empty means unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('event') || Schema::hasColumn('event', 'country')) {
            return;
        }

        Schema::table('event', function (Blueprint $table) {
            $table->string('country', 2)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('event') || ! Schema::hasColumn('event', 'country')) {
            return;
        }

        Schema::table('event', function (Blueprint $table) {
            $table->dropColumn('country');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per event: local SCORE accounts come centrally from the FLOW admin instead of the regional partner.
 * Off by default, so regional partners keep creating them as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('scor_event') || Schema::hasColumn('scor_event', 'local_accounts_central')) {
            return;
        }

        Schema::table('scor_event', function (Blueprint $table) {
            $table->boolean('local_accounts_central')->default(false);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('scor_event') || !Schema::hasColumn('scor_event', 'local_accounts_central')) {
            return;
        }

        Schema::table('scor_event', function (Blueprint $table) {
            $table->dropColumn('local_accounts_central');
        });
    }
};

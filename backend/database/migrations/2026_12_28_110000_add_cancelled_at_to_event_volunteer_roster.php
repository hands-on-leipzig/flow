<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a person called off for this event. Empty means they are coming.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('event_volunteer_roster') || Schema::hasColumn('event_volunteer_roster', 'cancelled_at')) {
            return;
        }

        Schema::table('event_volunteer_roster', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('event_volunteer_roster') || ! Schema::hasColumn('event_volunteer_roster', 'cancelled_at')) {
            return;
        }

        Schema::table('event_volunteer_roster', function (Blueprint $table) {
            $table->dropColumn('cancelled_at');
        });
    }
};

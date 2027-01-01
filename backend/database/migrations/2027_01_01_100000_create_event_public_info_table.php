<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What DRAHT last said about an event (venue, contact names, teams, qualification), so the calendar
 * feed never has to ask DRAHT. The ics_ columns count content changes of the calendar entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('event_public_info')) {
            Schema::create('event_public_info', function (Blueprint $table) {
                $table->unsignedInteger('event')->primary();
                $table->longText('data')->nullable();
                $table->timestamp('fetched_at')->nullable();
                $table->char('ics_hash', 40)->nullable();
                $table->unsignedInteger('ics_sequence')->default(0);
                $table->timestamp('ics_changed_at')->nullable();
                $table->foreign('event')->references('id')->on('event')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('event_calendar')) {
            return;
        }

        // Subscribers must never see a lower SEQUENCE than before.
        DB::table('event_public_info')->insertOrIgnoreUsing(
            ['event', 'ics_sequence'],
            DB::table('event')
                ->leftJoin('event_calendar', 'event_calendar.event', '=', 'event.id')
                ->selectRaw('event.id, COALESCE(event_calendar.sequence + 1, 0)')
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('event_public_info');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks the slideshow FLOW creates for the day of the event, so it is recognised after renaming.
 *
 * True or null, never false: the unique key then allows one per event and any number of others.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('slideshow', 'standard')) {
            return;
        }

        Schema::table('slideshow', function (Blueprint $table) {
            $table->boolean('standard')->nullable();
            $table->unique(['event', 'standard'], 'slideshow_event_standard_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('slideshow', 'standard')) {
            return;
        }

        // The foreign key of event needs an index of its own before the shared one goes.
        if (! Schema::hasIndex('slideshow', ['event'])) {
            Schema::table('slideshow', fn (Blueprint $table) => $table->index('event', 'slideshow_event_index'));
        }

        Schema::table('slideshow', function (Blueprint $table) {
            $table->dropUnique('slideshow_event_standard_unique');
            $table->dropColumn('standard');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Slideshows and screens in the order of the organiser, and logos and QR code for a whole slideshow.
 *
 * Without a position an entry is new and comes before the sorted ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['slideshow', 'event_screen'] as $name) {
            if (! Schema::hasColumn($name, 'position')) {
                Schema::table($name, fn (Blueprint $table) => $table->unsignedSmallInteger('position')->nullable());
            }
        }

        if (! Schema::hasColumn('slideshow', 'show_qr_code')) {
            Schema::table('slideshow', function (Blueprint $table) {
                $table->boolean('show_season_logo')->default(true);
                $table->boolean('show_event_logos')->default(true);
                $table->boolean('show_qr_code')->default(false);
            });
        }

        // So far screen 1 existed without a row. Now that only means something for events without any other screen.
        $missing = DB::table('event_screen')->distinct()->pluck('event')
            ->diff(DB::table('event_screen')->where('number', 1)->pluck('event'));
        foreach ($missing as $event) {
            DB::table('event_screen')->insert(['event' => $event, 'number' => 1, 'name' => 'Bildschirm 1']);
        }
    }

    public function down(): void
    {
        Schema::table('slideshow', fn (Blueprint $table) => $table->dropColumn(['position', 'show_season_logo', 'show_event_logos', 'show_qr_code']));
        Schema::table('event_screen', fn (Blueprint $table) => $table->dropColumn('position'));
    }
};

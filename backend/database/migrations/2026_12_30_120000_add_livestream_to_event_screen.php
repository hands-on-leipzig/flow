<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A screen for a live stream shows the slides without background, so that OBS can put a camera picture behind them. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('event_screen', 'livestream')) {
            return;
        }

        Schema::table('event_screen', function (Blueprint $table) {
            $table->boolean('livestream')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('event_screen', function (Blueprint $table) {
            $table->dropColumn('livestream');
        });
    }
};

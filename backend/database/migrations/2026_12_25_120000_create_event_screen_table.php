<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Screens of an event and the slideshow each one shows.
 *
 * Screen 1 exists for every event even without a row (see App\Services\EventScreenService).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_screen')) {
            return;
        }

        Schema::create('event_screen', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->unsignedInteger('event');
            $table->unsignedSmallInteger('number');
            $table->string('name', 60);
            $table->unsignedInteger('slideshow')->nullable();

            $table->unique(['event', 'number'], 'event_screen_event_number_unique');
            $table->foreign('event')->references('id')->on('event')->onDelete('cascade');
            $table->foreign('slideshow')->references('id')->on('slideshow')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_screen');
    }
};

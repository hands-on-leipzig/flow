<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People who called off for an event without being on its roster.
 * For people on the roster, event_volunteer_roster.cancelled_at says so.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_volunteer_cancellation')) {
            return;
        }

        Schema::create('event_volunteer_cancellation', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->unsignedInteger('event');
            $table->unsignedInteger('volunteer_person');
            $table->timestamp('cancelled_at')->useCurrent();

            $table->unique(['event', 'volunteer_person'], 'event_volunteer_cancellation_unique');
            $table->foreign('event')->references('id')->on('event')->onDelete('cascade');
            $table->foreign('volunteer_person')->references('id')->on('volunteer_person')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_volunteer_cancellation');
    }
};

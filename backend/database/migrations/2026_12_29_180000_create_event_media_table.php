<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Photos the organiser uploads for the slides of an event. Logos stay in their own table. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_media')) {
            return;
        }

        Schema::create('event_media', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->unsignedInteger('event');
            $table->string('title', 120);
            $table->string('path');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('event')->references('id')->on('event')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_media');
    }
};

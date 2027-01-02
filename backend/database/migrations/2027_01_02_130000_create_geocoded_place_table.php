<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the towns of the teams are. The map service allows very few requests,
 * so an answer is kept for good and not in the cache, which may be emptied.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('geocoded_place')) {
            return;
        }

        Schema::create('geocoded_place', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            // Hash of countries and name, because a collation takes "Aßlar" and "Asslar" for the same.
            $table->char('search_key', 40)->unique();
            $table->string('name');
            // Everything with this name, because the event decides which one counts. Empty if there is none.
            $table->json('hits');
            $table->timestamp('searched_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('geocoded_place');
    }
};

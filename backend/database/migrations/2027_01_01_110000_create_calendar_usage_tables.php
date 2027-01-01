<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Usage of the calendar feeds: requests per day, and one row per subscription link. No personal data. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('s_calendar_access')) {
            Schema::create('s_calendar_access', function (Blueprint $table) {
                $table->increments('id');
                $table->date('access_date');
                $table->string('feed', 50);
                $table->string('app', 20);
                $table->boolean('with_token');
                $table->unsignedInteger('count')->default(0);
                $table->unique(['access_date', 'feed', 'app', 'with_token'], 's_calendar_access_unique');
            });
        }

        if (! Schema::hasTable('s_calendar_subscription')) {
            Schema::create('s_calendar_subscription', function (Blueprint $table) {
                $table->increments('id');
                $table->char('token', 24)->unique();
                $table->string('feed', 50);
                $table->string('app', 20)->nullable();
                $table->date('created_on');
                $table->date('last_seen_on')->nullable();
                $table->unsignedInteger('days_seen')->default(0);
                $table->index(['feed', 'last_seen_on']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('s_calendar_subscription');
        Schema::dropIfExists('s_calendar_access');
    }
};

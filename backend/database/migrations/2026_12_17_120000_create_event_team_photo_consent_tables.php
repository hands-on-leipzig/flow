<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fotoerlaubnis per person (team members and coaches), kept in FLOW.
 *
 * People live in DRAHT without ids, so a consent is keyed by the person's name (and birthday for
 * team members). The roster snapshot remembers the last list FLOW saw, so a renamed person keeps
 * the consent (see App\Support\TeamPhotoConsents::reconcile).
 *
 * `document` is reserved for an uploaded consent form; nothing writes it yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('event_team_photo_consent')) {
            Schema::create('event_team_photo_consent', function (Blueprint $table) {
                $table->unsignedInteger('id')->autoIncrement();
                $table->unsignedInteger('team');
                $table->string('person_kind', 8);
                $table->string('person_key', 255);
                $table->string('person_label', 255)->default('');
                $table->string('status', 16);
                $table->string('source', 16);
                $table->unsignedInteger('document')->nullable();
                $table->string('updated_by', 255)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();

                $table->unique(['team', 'person_key'], 'event_team_photo_consent_team_person_unique');
                $table->foreign('team')->references('id')->on('team')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('event_team_roster_snapshot')) {
            Schema::create('event_team_roster_snapshot', function (Blueprint $table) {
                $table->unsignedInteger('team')->primary();
                $table->text('persons');
                $table->timestamp('updated_at')->nullable();

                $table->foreign('team')->references('id')->on('team')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('event_team_roster_snapshot');
        Schema::dropIfExists('event_team_photo_consent');
    }
};

<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tables of the per-person Fotoerlaubnis, for tests that build their own sqlite schema. */
trait TeamPhotoConsentSchema
{
    protected function createPhotoConsentTables(): void
    {
        if (! Schema::hasTable('event_team_photo_consent')) {
            Schema::create('event_team_photo_consent', function (Blueprint $table) {
                $table->increments('id');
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
                $table->unique(['team', 'person_key']);
            });
        }

        if (! Schema::hasTable('event_team_roster_snapshot')) {
            Schema::create('event_team_roster_snapshot', function (Blueprint $table) {
                $table->unsignedInteger('team')->primary();
                $table->text('persons');
                $table->timestamp('updated_at')->nullable();
            });
        }
    }
}

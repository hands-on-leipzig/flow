<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SlideFrameTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Requires sqlite.');
        }

        $this->createSchema();
        DB::table('m_season')->insert([
            ['id' => 2, 'name' => 'UNEARTHED', 'year' => 2025],
            ['id' => 3, 'name' => 'BIOGLOW', 'year' => 2026],
            ['id' => 9, 'name' => 'NOCH OHNE BILDER', 'year' => 2030],
        ]);
        DB::table('event')->insert([
            ['id' => 1, 'name' => 'A', 'season' => 3],
            ['id' => 2, 'name' => 'B', 'season' => 2],
            ['id' => 3, 'name' => 'C', 'season' => 9],
        ]);
    }

    public function test_images_follow_the_season_of_the_event(): void
    {
        $this->frame(1)
            ->assertJsonPath('background', '/flow/season_bioglow_slide_background.png')
            ->assertJsonPath('season_logo', '/flow/season_bioglow_slide_logo.png');
        $this->frame(2)->assertJsonPath('season_logo', '/flow/season_unearthed_v.png');
    }

    public function test_a_season_without_images_has_none(): void
    {
        $this->frame(3)->assertJsonPath('background', null)->assertJsonPath('season_logo', null);
    }

    public function test_logos_of_the_event_in_their_order(): void
    {
        DB::table('logo')->insert([
            ['id' => 1, 'path' => 'logos/a.png'],
            ['id' => 2, 'path' => 'logos/b.png'],
            ['id' => 3, 'path' => 'logos/fremd.png'],
        ]);
        DB::table('event_logo')->insert([
            ['event' => 1, 'logo' => 1, 'sort_order' => 2],
            ['event' => 1, 'logo' => 2, 'sort_order' => 1],
            ['event' => 2, 'logo' => 3, 'sort_order' => 1],
        ]);

        $this->frame(1)->assertJsonPath('logos', ['/storage/logos/b.png', '/storage/logos/a.png']);
        $this->frame(3)->assertJsonPath('logos', []);
    }

    public function test_unknown_event(): void
    {
        $this->getJson('/api/carousel/99/frame')->assertNotFound();
    }

    private function frame(int $event)
    {
        return $this->getJson("/api/carousel/$event/frame")->assertOk();
    }

    private function createSchema(): void
    {
        foreach (['event_logo', 'logo', 'event_program', 'm_first_program', 'event', 'm_season'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('m_season', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->unsignedSmallInteger('year');
        });
        Schema::create('event', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->unsignedInteger('season')->nullable();
        });
        Schema::create('event_program', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program')->nullable();
        });
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->integer('sequence')->default(0);
        });
        Schema::create('logo', function (Blueprint $table) {
            $table->increments('id');
            $table->string('path');
            $table->string('title')->nullable();
            $table->string('link')->nullable();
            $table->unsignedInteger('regional_partner')->nullable();
        });
        Schema::create('event_logo', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event');
            $table->unsignedInteger('logo');
            $table->unsignedSmallInteger('sort_order')->default(0);
        });
    }
}

<?php

namespace Tests\Unit;

use App\Services\SeasonService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SeasonServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('SeasonService tests require sqlite.');
        }

        Schema::dropIfExists('m_season');
        Schema::create('m_season', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->integer('year')->nullable();
        });
    }

    public function test_future_season_with_higher_id_is_not_current(): void
    {
        $year = SeasonService::currentSeasonYear();
        DB::table('m_season')->insert([
            ['id' => 1, 'name' => 'Old', 'year' => $year - 1],
            ['id' => 2, 'name' => 'Now', 'year' => $year],
            ['id' => 3, 'name' => 'Next', 'year' => $year + 1],
        ]);

        $this->assertSame(2, SeasonService::currentSeasonId());
    }

    public function test_falls_back_to_newest_started_season_when_row_is_missing(): void
    {
        $year = SeasonService::currentSeasonYear();
        DB::table('m_season')->insert([
            ['id' => 1, 'name' => 'Old', 'year' => $year - 1],
            ['id' => 2, 'name' => 'Next', 'year' => $year + 1],
        ]);

        $this->assertSame(1, SeasonService::currentSeasonId());
    }

    public function test_throws_when_only_future_seasons_exist(): void
    {
        DB::table('m_season')->insert(['id' => 1, 'name' => 'Next', 'year' => SeasonService::currentSeasonYear() + 1]);

        $this->expectException(RuntimeException::class);
        SeasonService::currentSeasonId();
    }
}

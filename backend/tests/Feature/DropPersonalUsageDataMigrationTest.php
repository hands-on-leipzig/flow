<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DropPersonalUsageDataMigrationTest extends TestCase
{
    private const KEPT = [
        's_one_link_access' => ['id', 'event', 'access_date', 'access_time'],
        's_surface_access' => ['id', 'event', 'kind', 'access_date', 'access_time'],
        's_pdf_download' => ['id', 'event', 'kind', 'created'],
        's_display_session' => ['id', 'event', 'device_id', 'kind', 'start', 'last_seen'],
        's_generator' => ['id', 'plan', 'start', 'end', 'mode'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Migration test requires sqlite.');
        }

        foreach (['event', 'plan', 'user'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->increments('id'));
            DB::table($table)->insert(['id' => 1]);
        }
        $this->migration('2025_11_19_112914_create_s_one_link_access_table')->up();
        $this->migration('2026_09_22_120000_create_usage_capture_tables')->up();
        Schema::create('s_generator', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('plan');
            $table->unsignedInteger('user')->nullable()->index();
            $table->timestamp('start')->nullable();
            $table->timestamp('end')->nullable();
            $table->string('mode')->nullable();
            $table->foreign('plan')->references('id')->on('plan')->onDelete('cascade');
            $table->foreign('user')->references('id')->on('user')->onDelete('set null');
        });
    }

    public function test_rows_and_times_stay_while_personal_data_is_removed(): void
    {
        $visit = [
            'event' => 1, 'access_date' => '2026-09-22', 'access_time' => '2026-09-22 10:00:00',
            'ip_hash' => 'hash', 'user_agent' => 'Browser', 'source' => 'qr',
        ];
        DB::table('s_one_link_access')->insert([$visit, $visit, $visit]);
        DB::table('s_surface_access')->insert($visit + ['kind' => 'checkin']);
        DB::table('s_pdf_download')->insert(['event' => 1, 'user' => 1, 'kind' => 'rooms', 'created' => '2026-09-22 10:00:00']);
        DB::table('s_display_session')->insert([
            'event' => 1, 'device_id' => 'device', 'kind' => 'carousel', 'start' => '2026-09-22 10:00:00',
            'last_seen' => '2026-09-22 11:00:00', 'user_agent' => 'Browser', 'ip_hash' => 'hash',
        ]);
        DB::table('s_generator')->insert(['plan' => 1, 'user' => 1, 'start' => '2026-09-22 10:00:00', 'mode' => 'job']);

        $before = $this->keptRows();
        $migration = $this->migration('2026_12_31_100000_drop_personal_data_from_usage_tables');
        $migration->up();
        $migration->up(); // A repeated run must be harmless.

        $this->assertSame(3, DB::table('s_one_link_access')->count());
        $this->assertEquals($before, $this->keptRows());
        foreach (self::KEPT as $table => $columns) {
            $this->assertEqualsCanonicalizing($columns, Schema::getColumnListing($table), $table);
            $this->assertCount(1, Schema::getForeignKeys($table), $table);
        }
    }

    /** @return array<string, list<object>> */
    private function keptRows(): array
    {
        return collect(self::KEPT)
            ->map(fn (array $columns, string $table) => DB::table($table)->orderBy('id')->get($columns)->all())
            ->all();
    }

    private function migration(string $name): Migration
    {
        return require database_path("migrations/{$name}.php");
    }
}

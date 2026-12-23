<?php

namespace Tests\Unit;

use App\Print\GesamtplanTcpdfRenderer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * FLOW-1531: program icon per activity when the event has several programs.
 */
class GesamtplanTcpdfRendererTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Gesamtplan renderer tests require sqlite.');
        }

        Schema::dropAllTables();
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
            $table->string('logo_stem')->nullable();
        });
        DB::table('m_first_program')->insert([
            ['id' => 2, 'name' => 'EXPLORE', 'logo_stem' => 'fll_explore'],
            ['id' => 3, 'name' => 'CHALLENGE', 'logo_stem' => 'fll_challenge'],
        ]);
    }

    public function test_program_icons_are_drawn_only_with_several_programs(): void
    {
        $with = $this->render(true);
        $without = $this->render(false);

        $this->assertStringStartsWith('%PDF', $with);
        $this->assertGreaterThan(
            substr_count($without, '/Subtype /Image'),
            substr_count($with, '/Subtype /Image'),
        );
    }

    private function render(bool $showLogos): string
    {
        $row = fn (int $program, string $action): array => [
            'start' => '09:00',
            'end' => '09:30',
            'program_id' => $program,
            'room' => 'Aula',
            'action' => $action,
            'strike' => [],
            'italic' => [],
        ];

        return (new GesamtplanTcpdfRenderer)->render([
            'title_long' => 'Testevent',
            'show_program_logos' => $showLogos,
            'sections' => [[
                'subject' => 'Gesamtplan',
                'ablauf' => [$row(0, 'Eröffnung'), $row(2, 'Begutachtung'), $row(3, 'Robot-Game')],
            ]],
        ]);
    }
}

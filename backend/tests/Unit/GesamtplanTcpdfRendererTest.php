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

    public function test_a_two_day_plan_gets_a_heading_per_day(): void
    {
        $text = self::pdfText($this->renderDays(['2027-04-09', '2027-04-09', '2027-04-10']));

        $this->assertStringContainsString('Freitag, 9. April', $text);
        $this->assertStringContainsString('Samstag, 10. April', $text);
    }

    public function test_a_one_day_plan_gets_no_day_heading(): void
    {
        $text = self::pdfText($this->renderDays(['2027-04-09', '2027-04-09']));
        $this->assertStringNotContainsString('April', $text);

        $text = self::pdfText($this->renderDays(['', '']));
        $this->assertStringNotContainsString('April', $text);
    }

    public function test_a_day_that_runs_on_to_the_next_page_repeats_its_heading(): void
    {
        $days = array_merge(array_fill(0, 70, '2027-04-09'), ['2027-04-10']);
        $text = self::pdfText($this->renderDays($days));

        $this->assertGreaterThan(1, substr_count($text, 'Freitag, 9. April'));
        $this->assertSame(1, substr_count($text, 'Samstag, 10. April'));
    }

    /**
     * @param  list<string>  $days  one row per entry, on that day ('' for no day)
     */
    private function renderDays(array $days): string
    {
        $rows = array_map(fn (string $day): array => [
            'day' => $day,
            'start' => '09:00',
            'end' => '09:30',
            'program_id' => 0,
            'room' => 'Aula',
            'action' => 'Eröffnung',
            'strike' => [],
            'italic' => [],
        ], $days);

        return (new GesamtplanTcpdfRenderer)->render([
            'title_long' => 'Testevent',
            'sections' => [['subject' => 'Gesamtplan', 'ablauf' => $rows]],
        ]);
    }

    private static function pdfText(string $pdf): string
    {
        $chunks = [];
        if (preg_match_all('/stream\r?\n(.*)\r?\nendstream/sU', $pdf, $matches)) {
            foreach ($matches[1] as $chunk) {
                $decoded = str_starts_with($chunk, "\x78") ? @gzuncompress($chunk) : false;
                $chunks[] = is_string($decoded) ? $decoded : $chunk;
            }
        }

        return preg_replace('/[^\x20-\x7E\n]/', '', implode("\n", $chunks)) ?? '';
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

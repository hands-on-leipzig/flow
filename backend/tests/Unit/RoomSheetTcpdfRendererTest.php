<?php

namespace Tests\Unit;

use App\Print\RoomSheetTcpdfRenderer;
use PHPUnit\Framework\TestCase;

class RoomSheetTcpdfRendererTest extends TestCase
{
    public function test_render_returns_pdf_bytes(): void
    {
        $pdf = (new RoomSheetTcpdfRenderer)->render([
            'title_long' => 'FIRST LEGO League Challenge Event Test',
            'created_at' => '18.09.2026 16:20',
            'show_program_logos' => false,
            'sections' => [
                [
                    'subject' => 'Halle',
                    'color_hex' => 'F78B1F',
                    'logo_stem' => null,
                    'noshow' => false,
                    'team_columns' => [
                        [
                            'program_id' => 3,
                            'display_name' => 'Challenge',
                            'logo_stem' => null,
                            'teams' => [
                                ['label' => 'Alpha (0001)', 'noshow' => false],
                            ],
                        ],
                    ],
                    'activities' => [
                        [
                            'start' => '09:00',
                            'end' => '09:15',
                            'program_id' => 3,
                            'action' => 'Eröffnung',
                            'strike' => [],
                            'private' => false,
                        ],
                        [
                            'start' => '09:20',
                            'end' => '09:35',
                            'program_id' => 3,
                            'action' => 'Robot-Match, Alpha (0001) – Beta (0002)',
                            'strike' => [],
                            'private' => true,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertGreaterThan(1000, strlen($pdf));
    }

    public function test_team_column_header_renders_official_html(): void
    {
        $pdf = (new RoomSheetTcpdfRenderer)->render([
            'title_long' => 'Challenge Event Test',
            'created_at' => '18.09.2026 16:20',
            'show_program_logos' => false,
            'sections' => [
                [
                    'subject' => 'Halle',
                    'color_hex' => 'F78B1F',
                    'logo_stem' => null,
                    'noshow' => false,
                    'team_columns' => [
                        [
                            'program_id' => 3,
                            'display_name' => 'Challenge',
                            'official_name' => '<i>FIRST</i> LEGO League Challenge',
                            'logo_stem' => null,
                            'teams' => [
                                ['label' => 'Alpha (0001)', 'noshow' => false],
                            ],
                        ],
                    ],
                    'activities' => [],
                ],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertStringContainsString('Challenge Event Test', self::pdfText($pdf));
        $this->assertStringContainsString('FIRST', self::pdfText($pdf));
        $this->assertStringContainsString('LEGO League Challenge', self::pdfText($pdf));
    }

    public function test_days_get_headings_only_for_several_days_and_repeat_on_the_next_page(): void
    {
        $two = self::pdfText($this->renderDays(['2027-04-09', '2027-04-10']));
        $this->assertStringContainsString('Freitag, 9. April', $two);
        $this->assertStringContainsString('Samstag, 10. April', $two);

        $this->assertStringNotContainsString('April', self::pdfText($this->renderDays(['2027-04-09', '2027-04-09'])));
        $this->assertStringNotContainsString('April', self::pdfText($this->renderDays(['', ''])));

        $long = self::pdfText($this->renderDays(array_merge(array_fill(0, 70, '2027-04-09'), ['2027-04-10'])));
        $this->assertGreaterThan(1, substr_count($long, 'Freitag, 9. April'));
        $this->assertSame(1, substr_count($long, 'Samstag, 10. April'));
    }

    public function test_a_room_used_on_one_day_only_still_names_the_day_when_the_event_has_two(): void
    {
        $row = fn (string $day): array => [
            'day' => $day, 'start' => '09:00', 'end' => '09:15', 'program_id' => 0, 'action' => 'Slot', 'strike' => [], 'private' => false,
        ];
        $text = self::pdfText((new RoomSheetTcpdfRenderer)->render([
            'title_long' => 'Finale',
            'sections' => [
                ['subject' => 'Aula', 'activities' => [$row('2027-04-09')]],
                ['subject' => 'Foyer', 'activities' => [$row('2027-04-10')]],
            ],
        ]));

        $this->assertStringContainsString('Freitag, 9. April', $text);
        $this->assertStringContainsString('Samstag, 10. April', $text);
    }

    /**
     * @param  list<string>  $days
     */
    private function renderDays(array $days): string
    {
        $rows = array_map(fn (string $day): array => [
            'day' => $day, 'start' => '09:00', 'end' => '09:15', 'program_id' => 0, 'action' => 'Slot', 'strike' => [], 'private' => false,
        ], $days);

        return (new RoomSheetTcpdfRenderer)->render([
            'title_long' => 'Finale',
            'sections' => [['subject' => 'Aula', 'activities' => $rows]],
        ]);
    }

    private static function pdfText(string $pdf): string
    {
        $chunks = [];
        if (preg_match_all('/stream\r?\n(.*)\r?\nendstream/sU', $pdf, $matches)) {
            foreach ($matches[1] as $chunk) {
                $decoded = false;
                if (str_starts_with($chunk, "\x78")) {
                    $decoded = @gzuncompress($chunk);
                }
                $chunks[] = is_string($decoded) ? $decoded : $chunk;
            }
        }

        return preg_replace('/[^\x20-\x7E\n]/', '', implode("\n", $chunks)) ?? '';
    }
}

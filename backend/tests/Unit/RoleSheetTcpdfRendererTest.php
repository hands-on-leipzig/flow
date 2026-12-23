<?php

namespace Tests\Unit;

use App\Print\RoleSheetTcpdfRenderer;
use PHPUnit\Framework\TestCase;

class RoleSheetTcpdfRendererTest extends TestCase
{
    public function test_render_returns_pdf_bytes(): void
    {
        $pdf = (new RoleSheetTcpdfRenderer)->render([
            'title_short' => 'Challenge Event Test',
            'title_long' => 'FIRST LEGO League Challenge Event Test',
            'created_at' => '18.09.2026 06:52',
            'sections' => [
                [
                    'subject' => 'Team: Alpha',
                    'noshow' => false,
                    'color_hex' => 'ed1c24',
                    'logo_stem' => null,
                    'vorbereitungsbereich' => 'Hof',
                    'ablauf' => [
                        [
                            'start' => '09:00',
                            'end' => '09:15',
                            'room' => 'Halle',
                            'action' => 'Robot-Match, Beta',
                            'strike' => [],
                            'italic' => ['Beta'],
                        ],
                        [
                            'start' => '09:20',
                            'end' => '09:35',
                            'room' => 'Halle',
                            'action' => 'Robot-Match, Gamma',
                            'strike' => [],
                            'italic' => ['Gamma'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertGreaterThan(1000, strlen($pdf));
    }

    public function test_render_accepts_public_page_qr_url(): void
    {
        $pdf = (new RoleSheetTcpdfRenderer)->render([
            'title_long' => 'Challenge Event Test',
            'created_at' => '18.09.2026 06:52',
            'public_url' => 'https://flow.hands-on-technology.org/test-event',
            'sections' => [
                [
                    'subject' => 'Team: Alpha',
                    'noshow' => false,
                    'color_hex' => 'ed1c24',
                    'logo_stem' => null,
                    'ablauf' => [
                        [
                            'start' => '09:00',
                            'end' => '09:15',
                            'room' => 'Halle',
                            'action' => 'Beta',
                            'strike' => [],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertGreaterThan(1000, strlen($pdf));
    }

    public function test_render_reserves_wifi_qr_slot_when_missing(): void
    {
        $pdf = (new RoleSheetTcpdfRenderer)->render([
            'title_long' => 'Challenge Event Test',
            'created_at' => '18.09.2026 06:52',
            'public_url' => 'https://flow.hands-on-technology.org/test-event',
            'wifi_qr_base64' => null,
            'sections' => [
                [
                    'subject' => 'Team: Alpha',
                    'noshow' => false,
                    'color_hex' => 'ed1c24',
                    'logo_stem' => null,
                    'ablauf' => [
                        [
                            'start' => '09:00',
                            'end' => '09:15',
                            'room' => 'Halle',
                            'action' => 'Beta',
                            'strike' => [],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertGreaterThan(1000, strlen($pdf));
    }

    public function test_days_get_headings_only_for_several_days(): void
    {
        $text = fn (array $days): string => self::pdfText($this->renderDays($days));

        $two = $text(['2027-04-09', '2027-04-10']);
        $this->assertStringContainsString('Freitag, 9. April', $two);
        $this->assertStringContainsString('Samstag, 10. April', $two);

        $this->assertStringNotContainsString('April', $text(['2027-04-09', '2027-04-09']));
        $this->assertStringNotContainsString('April', $text(['', '']));
    }

    public function test_a_day_that_runs_on_to_the_next_page_repeats_its_heading(): void
    {
        $text = self::pdfText($this->renderDays(array_merge(array_fill(0, 70, '2027-04-09'), ['2027-04-10'])));

        $this->assertGreaterThan(1, substr_count($text, 'Freitag, 9. April'));
        $this->assertSame(1, substr_count($text, 'Samstag, 10. April'));
    }

    /**
     * @param  list<string>  $days
     */
    private function renderDays(array $days): string
    {
        $rows = array_map(fn (string $day): array => [
            'day' => $day, 'start' => '09:00', 'end' => '09:15', 'room' => 'Halle', 'action' => 'Slot', 'strike' => [],
        ], $days);

        return (new RoleSheetTcpdfRenderer)->render([
            'title_long' => 'Finale',
            'sections' => [['subject' => 'Juror:in', 'noshow' => false, 'color_hex' => 'ed1c24', 'logo_stem' => null, 'ablauf' => $rows]],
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

    public function test_long_table_continues_below_header_on_next_page(): void
    {
        $rows = [];
        for ($i = 0; $i < 80; $i++) {
            $rows[] = [
                'start' => '09:00',
                'end' => '09:15',
                'room' => 'Halle',
                'action' => 'Slot '.$i,
                'strike' => [],
            ];
        }

        $pdf = (new RoleSheetTcpdfRenderer)->render([
            'title_long' => 'Challenge Event Test',
            'created_at' => '18.09.2026 06:52',
            'sections' => [
                [
                    'subject' => 'Team: Alpha',
                    'noshow' => false,
                    'color_hex' => 'ed1c24',
                    'logo_stem' => null,
                    'ablauf' => $rows,
                ],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertMatchesRegularExpression('/\/Count\s+[2-9]/', $pdf);
    }

    public function test_render_includes_room_hints_table(): void
    {
        $pdf = (new RoleSheetTcpdfRenderer)->render([
            'title_long' => 'Challenge Event Test',
            'created_at' => '18.09.2026 06:52',
            'sections' => [
                [
                    'subject' => 'Team: Alpha',
                    'noshow' => false,
                    'color_hex' => 'ed1c24',
                    'logo_stem' => null,
                    'ablauf' => [
                        [
                            'start' => '09:00',
                            'end' => '09:15',
                            'room' => 'Halle',
                            'action' => 'Beta',
                            'strike' => [],
                        ],
                    ],
                    'hinweise' => [
                        ['room' => 'Halle', 'hint' => 'Eingang über Hof', 'inaccessible' => true],
                    ],
                ],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertGreaterThan(1000, strlen($pdf));
    }
}

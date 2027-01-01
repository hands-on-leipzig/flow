<?php

namespace Tests\Unit;

use App\Print\TeamlisteTcpdfRenderer;
use PHPUnit\Framework\TestCase;

class TeamlisteTcpdfRendererTest extends TestCase
{
    public function test_program_heading_renders_official_html(): void
    {
        $pdf = (new TeamlisteTcpdfRenderer)->render([
            'title_long' => 'Challenge Event Test',
            'created_at' => '18.09.2026 16:20',
            'sections' => [
                [
                    'subject' => 'Teamliste',
                    'color_hex' => 'F78B1F',
                    'display_name' => 'Challenge',
                    'official_name' => '<i>FIRST</i> LEGO League Challenge',
                    'logo_stem' => null,
                    'group_header' => 'Jury-Gruppe',
                    'rows' => [
                        [
                            'number' => '0001',
                            'name' => 'Alpha',
                            'noshow' => false,
                            'room' => 'Aula',
                            'group' => 'A',
                            'coaches' => 'Ada',
                            'phone' => '',
                            'coach_count' => '1',
                            'player_count' => '4',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertTrue(str_starts_with($pdf, '%PDF'));
        $this->assertGreaterThan(1000, strlen($pdf));
        $this->assertStringContainsString('Challenge Event Test', self::pdfText($pdf));
        $this->assertStringContainsString('FIRST', self::pdfText($pdf));
        $this->assertStringContainsString('LEGO League Challenge', self::pdfText($pdf));
    }

    public function test_footer_teaser_for_the_check_in_app_only_with_a_link(): void
    {
        $document = [
            'title_long' => 'Challenge Event Test',
            'created_at' => '18.09.2026 16:20',
            'sections' => [[
                'display_name' => 'Challenge', 'official_name' => 'Challenge', 'logo_stem' => null,
                'group_header' => 'Jury-Gruppe', 'rows' => [],
            ]],
        ];

        $without = self::pdfText((new TeamlisteTcpdfRenderer)->render($document));
        $with = self::pdfText((new TeamlisteTcpdfRenderer)->render($document + ['check_in_url' => 'https://flow.test/mein-event/check-in']));

        $this->assertStringNotContainsString('Check-In App', $without);
        $this->assertStringContainsString('Check-In App', $with);
    }

    public function test_two_explore_groups_get_a_heading_each(): void
    {
        $row = fn (string $name, int $half): array => [
            'number' => '0001', 'name' => $name, 'noshow' => false, 'room' => '–', 'group' => '1',
            'half' => $half, 'coaches' => 'Ada', 'phone' => '', 'coach_count' => '1', 'player_count' => '4',
        ];
        $pdf = (new TeamlisteTcpdfRenderer)->render([
            'title_long' => 'Explore Event Test',
            'created_at' => '18.09.2026 16:20',
            'sections' => [[
                'display_name' => 'Explore', 'official_name' => 'Explore', 'logo_stem' => null,
                'group_header' => 'Gutachter:innen-Gruppe',
                'rows' => [$row('Alpha', 1), $row('Beta', 2)],
            ]],
        ]);

        $text = self::pdfText($pdf);
        $this->assertStringContainsString('Vormittag', $text);
        $this->assertStringContainsString('Nachmittag', $text);
    }

    public function test_institution_and_place_stand_under_the_team_name(): void
    {
        $section = [
            'subject' => 'Teamliste', 'color_hex' => 'F78B1F', 'display_name' => 'Challenge',
            'official_name' => 'Challenge', 'logo_stem' => null, 'group_header' => 'Jury-Gruppe',
            'rows' => [
                ['number' => '0001', 'name' => 'Alpha', 'detail' => 'Goethe-Schule, Leipzig', 'noshow' => false,
                    'room' => 'Aula', 'group' => 'A', 'coaches' => '', 'phone' => '', 'coach_count' => '', 'player_count' => ''],
                ['number' => '0002', 'name' => 'Beta', 'detail' => '', 'noshow' => true,
                    'room' => 'Aula', 'group' => 'A', 'coaches' => '', 'phone' => '', 'coach_count' => '', 'player_count' => ''],
            ],
        ];
        $text = self::pdfText((new TeamlisteTcpdfRenderer)->render(['title_long' => 'T', 'sections' => [$section]]));

        $this->assertStringContainsString('Goethe-Schule, Leipzig', $text);
        $this->assertStringContainsString('Beta', $text);
    }

    public function test_detail_leaves_out_what_is_missing(): void
    {
        $this->assertSame('Schule, Ort', \App\Print\TeamlisteAssembler::detail(' Schule ', 'Ort'));
        $this->assertSame('Ort', \App\Print\TeamlisteAssembler::detail(null, 'Ort'));
        $this->assertSame('', \App\Print\TeamlisteAssembler::detail('', null));
    }

    public function test_important_times_are_printed_above_the_table(): void
    {
        $pdf = (new TeamlisteTcpdfRenderer)->render([
            'sections' => [[
                'display_name' => 'Challenge',
                'group_header' => 'Jury-Gruppe',
                'times' => [['time' => '08:00', 'label' => 'Jury-Briefing', 'room' => 'Lehrerzimmer']],
                'rows' => [],
            ]],
        ]);

        $text = self::pdfText($pdf);
        $this->assertStringContainsString('Wichtige Zeiten', $text);
        $this->assertStringContainsString('Jury-Briefing', $text);
        $this->assertStringContainsString('Lehrerzimmer', $text);
    }

    public function test_important_times_get_a_heading_per_day_only_for_several_days(): void
    {
        $section = fn (array $days): array => [
            'display_name' => 'Challenge',
            'group_header' => 'Jury-Gruppe',
            'times' => array_map(fn (string $day): array => ['day' => $day, 'time' => '08:00', 'label' => 'Check-In', 'room' => ''], $days),
            'rows' => [],
        ];

        $two = self::pdfText((new TeamlisteTcpdfRenderer)->render(['sections' => [$section(['2027-04-09', '2027-04-10'])]]));
        $this->assertStringContainsString('Freitag, 9. April', $two);
        $this->assertStringContainsString('Samstag, 10. April', $two);

        $one = self::pdfText((new TeamlisteTcpdfRenderer)->render(['sections' => [$section(['2027-04-09', '2027-04-09'])]]));
        $this->assertStringNotContainsString('April', $one);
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

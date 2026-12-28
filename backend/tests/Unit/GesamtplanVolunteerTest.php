<?php

namespace Tests\Unit;

use App\Print\GesamtplanAssembler;
use App\Print\GesamtplanTcpdfRenderer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Volunteer team without scoring (odd team count) on the Gesamtplan.
 */
class GesamtplanVolunteerTest extends TestCase
{
    private function row(array $fields): array
    {
        $assembler = (new ReflectionClass(GesamtplanAssembler::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass($assembler))->getMethod('row');

        return $method->invoke($assembler, (object) array_merge([
            'start_time' => '2027-04-09 10:00:00',
            'end_time' => '2027-04-09 10:15:00',
            'activity_atd_name' => 'Robot-Game',
            'table_1_team_name' => '', 'table_2_team_name' => '',
            'table_1_volunteer' => false, 'table_2_volunteer' => false,
        ], $fields));
    }

    public function test_switch_off_keeps_the_single_name_as_before(): void
    {
        $row = $this->row(['table_1' => 1, 'table_1_team' => 3, 'table_1_team_name' => 'Alpha']);

        $this->assertSame('Robot-Game — Alpha', $row['action']);
        $this->assertSame([], $row['volunteer']);
    }

    public function test_switch_on_names_both_teams_and_marks_the_volunteer(): void
    {
        $row = $this->row([
            'table_1' => 1, 'table_1_team' => 3, 'table_1_team_name' => 'Alpha',
            'table_2' => 2, 'table_2_team' => 7, 'table_2_team_name' => 'Beta (ohne Wertung)', 'table_2_volunteer' => true,
        ]);

        $this->assertSame('Robot-Game — Alpha, Beta (ohne Wertung)', $row['action']);
        $this->assertContains('Beta (ohne Wertung)', $row['volunteer']);
    }

    public function test_switch_off_names_the_empty_place_like_the_role_sheets(): void
    {
        $row = $this->row([
            'activity_type_code' => 'r_match',
            'table_1' => 1, 'table_1_team' => 3, 'table_1_team_name' => 'Alpha',
            'table_2' => 2, 'table_2_team' => 0, 'table_2_team_name' => null,
        ]);

        $this->assertSame('Robot-Game — Alpha, Freiwilliges Team ohne Wertung', $row['action']);
        $this->assertSame([], $row['volunteer']);
    }

    public function test_a_match_with_two_teams_names_both_and_has_no_empty_place(): void
    {
        $row = $this->row([
            'activity_type_code' => 'r_match',
            'table_1' => 1, 'table_1_team' => 3, 'table_1_team_name' => 'Alpha',
            'table_2' => 2, 'table_2_team' => 4, 'table_2_team_name' => 'Beta',
        ]);

        $this->assertSame('Robot-Game — Alpha, Beta', $row['action']);
    }

    public function test_both_teams_of_a_match_are_named_like_the_jury_team(): void
    {
        $row = $this->row([
            'table_1' => 1, 'table_1_team' => 3, 'table_1_team_name' => 'Alpha',
            'table_2' => 2, 'table_2_team' => 4, 'table_2_team_name' => 'Beta',
        ]);
        $this->assertSame('Robot-Game — Alpha, Beta', $row['action']);

        $jury = $this->row(['activity_atd_name' => 'Jurygespräch', 'jury_team_name' => 'Gamma']);
        $this->assertSame('Jurygespräch — Gamma', $jury['action']);
    }

    public function test_a_team_not_yet_registered_is_named_by_its_number(): void
    {
        $row = $this->row([
            'table_1' => 1, 'table_1_team' => 7, 'table_1_team_name' => '',
            'table_2' => 2, 'table_2_team' => 4, 'table_2_team_name' => 'Beta',
        ]);

        $this->assertSame('Robot-Game — T07 (Noch nicht angemeldet), Beta', $row['action']);
    }

    public function test_an_activity_without_teams_has_no_names(): void
    {
        $this->assertSame('Robot-Game', $this->row(['table_1' => null, 'table_1_team' => null])['action']);
    }

    public function test_the_volunteer_name_is_set_in_grey_in_the_pdf(): void
    {
        $row = $this->row([
            'table_1' => 1, 'table_1_team' => 3, 'table_1_team_name' => 'Alpha',
            'table_2' => 2, 'table_2_team' => 7, 'table_2_team_name' => 'Beta (ohne Wertung)', 'table_2_volunteer' => true,
        ]);
        $plain = $row;
        $plain['volunteer'] = [];

        $render = fn (array $r): string => (new GesamtplanTcpdfRenderer)->render([
            'title_long' => 'Test',
            'sections' => [['subject' => 'Gesamtplan', 'ablauf' => [$r]]],
        ]);

        $this->assertNotSame(strlen($render($plain)), strlen($render($row)));
        $this->assertStringContainsString('0.419608 0.447059 0.501961 rg', $this->inflate($render($row)));
    }

    private function inflate(string $pdf): string
    {
        $out = '';
        if (preg_match_all('/stream\r?\n(.*)\r?\nendstream/sU', $pdf, $m)) {
            foreach ($m[1] as $chunk) {
                $d = str_starts_with($chunk, "\x78") ? @gzuncompress($chunk) : false;
                $out .= is_string($d) ? $d : $chunk;
            }
        }

        return $out;
    }
}

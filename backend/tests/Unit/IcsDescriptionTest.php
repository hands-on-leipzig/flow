<?php

namespace Tests\Unit;

use App\Support\IcsDescription;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IcsDescriptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('m_first_program');
        Schema::create('m_first_program', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name', 50);
            $table->string('display_name')->nullable();
            $table->string('official_name')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
        });

        DB::table('m_first_program')->insert([
            [
                'id' => 2,
                'name' => 'EXPLORE',
                'display_name' => 'Explore',
                'official_name' => '<i>FIRST</i> LEGO League Explore',
                'sequence' => 1,
            ],
            [
                'id' => 3,
                'name' => 'CHALLENGE',
                'display_name' => 'Challenge',
                'official_name' => '<i>FIRST</i> LEGO League Challenge',
                'sequence' => 2,
            ],
            [
                'id' => 8,
                'name' => 'FUTURE_8',
                'display_name' => 'Future 8+',
                'official_name' => '<i>FIRST</i> LEGO League Future 8+',
                'sequence' => 5,
            ],
        ]);
    }

    public function test_level_1_shows_everything_but_times_and_emails(): void
    {
        $this->assertSame(
            "Programme: FIRST LEGO League Explore, FIRST LEGO League Challenge\n"
            ."Kontakt: Ada Lovelace, RP West oder\n"
            ."Kontakt: Grace Hopper\n\n"
            ."Qualifikation\nChallenge: 2 Plätze für Qualifikation Köln\n\n"
            ."Angemeldete Teams\nFIRST LEGO League Challenge (1 von 16)\n1234 · Robo · Schule A · Köln\n\n"
            .'Weitere Informationen: https://handson.tools/aachen',
            $this->text(1)
        );
        $this->assertSame($this->text(1), $this->text(2));
    }

    public function test_level_3_adds_times_and_level_4_names_the_online_schedule(): void
    {
        $times = "Wichtige Zeiten\nFIRST LEGO League Challenge\n09:00 · Eröffnung\n16:30 · Ende ca.\n\nQualifikation";

        $this->assertStringContainsString($times, $this->text(3));
        $this->assertStringContainsString('Weitere Informationen: https://', $this->text(3));
        $this->assertStringContainsString($times, $this->text(4));
        $this->assertStringContainsString('Online-Zeitplan: https://', $this->text(4));
    }

    public function test_two_day_events_name_the_day(): void
    {
        $this->assertStringContainsString('Sa. 30.01. 09:00 · Eröffnung', str_replace('Sa 30', 'Sa. 30', $this->text(3, ['days' => 2])));
    }

    public function test_empty_payload(): void
    {
        $this->assertSame('', IcsDescription::fromPublicPayload(['level' => 4]));
    }

    /** @param array<string, mixed> $override */
    private function text(int $level, array $override = []): string
    {
        $official = '<i>FIRST</i> LEGO League Challenge';

        return IcsDescription::fromPublicPayload($override + [
            'level' => $level,
            'days' => 1,
            'contact' => [
                ['contact' => "Ada\nLovelace", 'contact_email' => 'ada@example.org', 'contact_infos' => 'RP  West oder ada@example.org'],
                ['contact' => 'Grace Hopper'],
            ],
            'qualification' => [['name' => 'Challenge', 'spots' => 2, 'qualifies_to' => ['name' => 'Qualifikation Köln']]],
            'teams' => ['lanes' => [[
                'name' => 'Challenge', 'official_name' => $official, 'capacity' => 16,
                'teams' => [['ref' => '1234', 'name' => 'Robo', 'organization' => 'Schule A', 'location' => 'Köln']],
            ]]],
            // Level 1 must not show them even if they were passed in.
            'plan' => ['lanes' => [['name' => 'Challenge', 'official_name' => $official, 'times' => [
                ['label' => 'Eröffnung', 'value' => '2027-01-30 09:00:00'],
                ['label' => 'Ende ca.', 'value' => '2027-01-30 16:30:00'],
            ]]]],
        ], 'https://handson.tools/aachen', ['<i>FIRST</i> LEGO League Explore', '<i>FIRST</i> LEGO League Challenge']);
    }
}

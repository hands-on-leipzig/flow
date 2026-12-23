<?php

namespace Tests\Unit;

use App\Enums\FirstProgram;
use App\Services\ImportantTimesService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportantTimesServiceTest extends TestCase
{
    private ImportantTimesService $service;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('ImportantTimesService tests require sqlite.');
        }

        $this->createSchema();
        $this->service = new ImportantTimesService;
    }

    public function test_returns_only_activities_with_public_time(): void
    {
        $planId = $this->seedPlan();
        $this->insertActivity($planId, 101, '2026-03-15 09:00:00', true);
        $this->insertActivity($planId, 102, '2026-03-15 10:00:00', false);

        $payload = $this->service->buildPayload($planId, '2026-03-15 08:00:00');

        $this->assertCount(1, $payload['lanes']);
        $this->assertCount(1, $payload['lanes'][0]['times']);
        $this->assertSame('Challenge', $payload['lanes'][0]['name']);
        $this->assertSame('<i>FIRST</i> LEGO League Challenge', $payload['lanes'][0]['official_name']);
        $this->assertSame('Challenge opening', $payload['lanes'][0]['times'][0]['label']);
    }

    public function test_joint_activity_is_copied_to_all_lanes_with_joint_flag(): void
    {
        $planId = $this->seedPlan(withExplore: true);
        $this->insertActivity($planId, 103, '2026-03-15 09:15:00', true);

        $payload = $this->service->buildPayload($planId, '2026-03-15 08:00:00');

        $this->assertCount(2, $payload['lanes']);
        foreach ($payload['lanes'] as $lane) {
            $this->assertCount(1, $lane['times']);
            $this->assertTrue($lane['times'][0]['joint']);
            $this->assertSame('Joint opening', $lane['times'][0]['label']);
        }
    }

    public function test_program_specific_activity_goes_to_one_lane_only(): void
    {
        $planId = $this->seedPlan(withExplore: true);
        $this->insertActivity($planId, 101, '2026-03-15 09:00:00', true);
        $this->insertActivity($planId, 104, '2026-03-15 11:00:00', true);

        $payload = $this->service->buildPayload($planId, '2026-03-15 08:00:00');

        $explore = collect($payload['lanes'])->firstWhere('program_id', FirstProgram::EXPLORE->value);
        $challenge = collect($payload['lanes'])->firstWhere('program_id', FirstProgram::CHALLENGE->value);

        $this->assertFalse($explore['times'][0]['joint']);
        $this->assertSame('Explore awards', $explore['times'][0]['label']);
        $this->assertSame('Challenge opening', $challenge['times'][0]['label']);
    }

    public function test_times_are_sorted_chronologically_within_lane(): void
    {
        $planId = $this->seedPlan();
        $this->insertActivity($planId, 101, '2026-03-15 11:00:00', true);
        $this->insertActivity($planId, 105, '2026-03-15 09:00:00', true);

        $payload = $this->service->buildPayload($planId, '2026-03-15 08:00:00');
        $times = $payload['lanes'][0]['times'];

        $this->assertSame('Challenge briefing', $times[0]['label']);
        $this->assertSame('Challenge opening', $times[1]['label']);
    }

    public function test_empty_lane_is_omitted(): void
    {
        $planId = $this->seedPlan(withExplore: true);
        $this->insertActivity($planId, 101, '2026-03-15 09:00:00', true);

        $payload = $this->service->buildPayload($planId, '2026-03-15 08:00:00');

        $this->assertCount(1, $payload['lanes']);
        $this->assertSame(FirstProgram::CHALLENGE->value, $payload['lanes'][0]['program_id']);
    }

    public function test_free_block_uses_block_name_for_label(): void
    {
        $planId = $this->seedPlan();
        $blockId = DB::table('extra_block')->insertGetId([
            'plan' => $planId,
            'first_program' => FirstProgram::CHALLENGE->value,
            'name' => 'Mittagspause',
            'type' => 'free',
        ]);
        $groupId = DB::table('activity_group')->insertGetId(['plan' => $planId]);
        DB::table('activity')->insert([
            'activity_group' => $groupId,
            'activity_type_detail' => 101,
            'start' => '2026-03-15 12:00:00',
            'extra_block' => $blockId,
            'public_time' => true,
        ]);

        $payload = $this->service->buildPayload($planId, '2026-03-15 08:00:00');

        $this->assertSame('Mittagspause', $payload['lanes'][0]['times'][0]['label']);
    }

    public function test_program_end_replaces_the_shared_end(): void
    {
        $planId = $this->seedPlan(withExplore: true);
        $this->insertActivity($planId, 107, '2026-03-15 12:00:00', true, 1);
        $this->insertActivity($planId, 108, '2026-03-15 17:00:00', true);
        $this->insertActivity($planId, 106, '2026-03-15 17:00:00', true);

        $ends = $this->endsByProgram($planId);

        $this->assertSame(['12:00 Ende der Veranstaltung ca.'], $ends[FirstProgram::EXPLORE->value]);
        $this->assertSame(['17:00 Ende der Veranstaltung ca.'], $ends[FirstProgram::CHALLENGE->value]);
    }

    public function test_two_explore_ends_are_named_by_group(): void
    {
        $planId = $this->seedPlan(withExplore: true);
        $this->insertActivity($planId, 107, '2026-03-15 12:00:00', true, 1);
        $this->insertActivity($planId, 107, '2026-03-15 17:00:00', true, 2);

        $ends = $this->endsByProgram($planId);

        $this->assertSame(['12:00 Ende Vormittag ca.', '17:00 Ende Nachmittag ca.'], $ends[FirstProgram::EXPLORE->value]);
    }

    public function test_plan_without_program_ends_keeps_the_shared_end(): void
    {
        $planId = $this->seedPlan(withExplore: true);
        $this->insertActivity($planId, 106, '2026-03-15 17:00:00', true);

        $ends = $this->endsByProgram($planId);

        $this->assertSame(['17:00 Ende der Veranstaltung ca.'], $ends[FirstProgram::EXPLORE->value]);
        $this->assertSame(['17:00 Ende der Veranstaltung ca.'], $ends[FirstProgram::CHALLENGE->value]);
    }

    public function test_all_days_shows_both_days_and_explore_only_on_day_two(): void
    {
        $planId = $this->seedPlan(withExplore: true, days: 2);
        $this->insertActivity($planId, 101, '2026-03-15 12:00:00', true);
        $this->insertActivity($planId, 101, '2026-03-16 09:00:00', true);
        $this->insertActivity($planId, 104, '2026-03-16 13:00:00', true);
        $this->insertActivity($planId, 101, '2026-03-17 09:00:00', true);

        $lanes = collect($this->service->buildPayload($planId, '2026-03-15 08:00:00', allDays: true)['lanes']);

        $this->assertSame(['2026-03-15 12:00:00', '2026-03-16 09:00:00'], array_column($lanes->firstWhere('program_id', FirstProgram::CHALLENGE->value)['times'], 'value'));
        $this->assertSame(['2026-03-16 13:00:00'], array_column($lanes->firstWhere('program_id', FirstProgram::EXPLORE->value)['times'], 'value'));
    }

    public function test_joint_times_only_reach_the_programs_they_are_for(): void
    {
        $planId = $this->seedPlan(withExplore: true, days: 2);
        $this->insertActivity($planId, 103, '2026-03-15 12:00:00', true);   // joint, day 1: Explore is not there
        $this->insertActivity($planId, 101, '2026-03-15 11:00:00', true);
        $this->insertActivity($planId, 112, '2026-03-16 09:00:00', true);   // named for Challenge and Future 8+
        $this->insertActivity($planId, 104, '2026-03-16 13:00:00', true);
        $this->insertActivity($planId, 103, '2026-03-16 09:30:00', true);   // joint, day 2: everyone

        $lanes = collect($this->service->buildPayload($planId, '2026-03-15 08:00:00', allDays: true)['lanes']);

        $this->assertSame(
            ['2026-03-16 09:30:00 Joint opening', '2026-03-16 13:00:00 Explore awards'],
            array_map(fn (array $time): string => $time['value'].' '.$time['label'], $lanes->firstWhere('program_id', FirstProgram::EXPLORE->value)['times']),
        );
        $this->assertContains(
            '2026-03-16 09:00:00 Challenge and Future opening',
            array_map(fn (array $time): string => $time['value'].' '.$time['label'], $lanes->firstWhere('program_id', FirstProgram::CHALLENGE->value)['times']),
        );
    }

    public function test_without_all_days_only_the_first_day_counts(): void
    {
        $planId = $this->seedPlan(withExplore: true, days: 2);
        $this->insertActivity($planId, 101, '2026-03-15 12:00:00', true);
        $this->insertActivity($planId, 104, '2026-03-16 13:00:00', true);

        $lanes = $this->service->buildPayload($planId, '2026-03-15 08:00:00')['lanes'];

        $this->assertCount(1, $lanes);
        $this->assertSame(FirstProgram::CHALLENGE->value, $lanes[0]['program_id']);
    }

    public function test_only_the_first_briefing_of_a_kind_counts(): void
    {
        $planId = $this->seedPlan(days: 2);
        $this->insertActivity($planId, 105, '2026-03-15 11:00:00', true);
        $this->insertActivity($planId, 105, '2026-03-16 08:30:00', true);
        $this->insertActivity($planId, 110, '2026-03-15 18:35:00', true);
        $this->insertActivity($planId, 109, '2026-03-16 08:00:00', true);
        $this->insertActivity($planId, 111, '2026-03-15 16:35:00', true);
        $this->insertActivity($planId, 111, '2026-03-16 16:35:00', true);

        $times = $this->service->buildPayload($planId, '2026-03-15 08:00:00', allDays: true)['lanes'][0]['times'];

        $this->assertSame(
            ['2026-03-15 11:00:00 Challenge briefing', '2026-03-15 16:35:00 Referee debriefing', '2026-03-15 18:35:00 Jury briefing day 1', '2026-03-16 16:35:00 Referee debriefing'],
            array_map(fn (array $time): string => $time['value'].' '.$time['label'], $times),
        );
    }

    /** @return array<int, list<string>> */
    private function endsByProgram(int $planId): array
    {
        $ends = [];
        foreach ($this->service->buildPayload($planId, '2026-03-15 08:00:00')['lanes'] as $lane) {
            $ends[$lane['program_id']] = array_map(
                fn (array $time): string => substr($time['value'], 11, 5).' '.$time['label'],
                $lane['times'],
            );
        }

        return $ends;
    }

    private function createSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('event', function (Blueprint $table) {
            $table->id();
            $table->date('date')->nullable();
            $table->unsignedInteger('days')->default(1);
        });

        Schema::create('plan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event');
            $table->timestamp('last_change')->nullable();
        });

        Schema::create('event_program', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event');
            $table->unsignedInteger('first_program');
        });

        Schema::create('m_first_program', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('display_name')->nullable();
            $table->string('official_name')->nullable();
            $table->integer('sequence');
            $table->string('color_hex')->nullable();
        });

        Schema::create('m_activity_type_detail', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('name_preview')->nullable();
            $table->unsignedInteger('first_program')->nullable();
            $table->boolean('public_time')->default(false);
        });

        Schema::create('activity_group', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan');
        });

        Schema::create('activity', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('activity_group');
            $table->unsignedBigInteger('activity_type_detail');
            $table->dateTime('start')->nullable();
            $table->unsignedInteger('explore_group')->nullable();
            $table->unsignedBigInteger('extra_block')->nullable();
            $table->boolean('public_time')->default(false);
        });

        Schema::create('extra_block', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan');
            $table->unsignedInteger('first_program')->nullable();
            $table->string('name')->nullable();
            $table->string('type')->default('free');
            $table->boolean('public_time')->default(false);
        });

        DB::table('m_first_program')->insert([
            ['id' => FirstProgram::EXPLORE->value, 'name' => 'EXPLORE', 'display_name' => 'Explore', 'official_name' => '<i>FIRST</i> LEGO League Explore', 'sequence' => 1, 'color_hex' => '00A651'],
            ['id' => FirstProgram::CHALLENGE->value, 'name' => 'CHALLENGE', 'display_name' => 'Challenge', 'official_name' => '<i>FIRST</i> LEGO League Challenge', 'sequence' => 2, 'color_hex' => 'ED1C24'],
        ]);

        DB::table('m_activity_type_detail')->insert([
            ['id' => 101, 'code' => 'c_opening', 'name' => 'Challenge opening', 'name_preview' => null, 'first_program' => FirstProgram::CHALLENGE->value, 'public_time' => false],
            ['id' => 102, 'code' => 'c_hidden', 'name' => 'Hidden', 'name_preview' => null, 'first_program' => FirstProgram::CHALLENGE->value, 'public_time' => false],
            ['id' => 103, 'code' => 'g_opening', 'name' => 'Joint opening', 'name_preview' => null, 'first_program' => FirstProgram::JOINT->value, 'public_time' => false],
            ['id' => 104, 'code' => 'e_awards', 'name' => 'Explore awards', 'name_preview' => null, 'first_program' => FirstProgram::EXPLORE->value, 'public_time' => false],
            ['id' => 105, 'code' => 'c_briefing', 'name' => 'Challenge briefing', 'name_preview' => null, 'first_program' => FirstProgram::CHALLENGE->value, 'public_time' => false],
            ['id' => 106, 'code' => 'g_end', 'name' => 'Ende der Veranstaltung ca.', 'name_preview' => null, 'first_program' => null, 'public_time' => true],
            ['id' => 107, 'code' => 'e_end', 'name' => 'Ende der Veranstaltung ca.', 'name_preview' => null, 'first_program' => FirstProgram::EXPLORE->value, 'public_time' => true],
            ['id' => 109, 'code' => 'j_briefing', 'name' => 'Jury briefing', 'name_preview' => null, 'first_program' => FirstProgram::CHALLENGE->value, 'public_time' => true],
            ['id' => 110, 'code' => 'j_briefing_day_1', 'name' => 'Jury briefing day 1', 'name_preview' => null, 'first_program' => FirstProgram::CHALLENGE->value, 'public_time' => true],
            ['id' => 111, 'code' => 'r_debriefing', 'name' => 'Referee debriefing', 'name_preview' => null, 'first_program' => FirstProgram::CHALLENGE->value, 'public_time' => true],
            ['id' => 112, 'code' => 'c+f8_opening', 'name' => 'Challenge and Future opening', 'name_preview' => null, 'first_program' => null, 'public_time' => true],
            ['id' => 108, 'code' => 'c_end', 'name' => 'Ende der Veranstaltung ca.', 'name_preview' => null, 'first_program' => FirstProgram::CHALLENGE->value, 'public_time' => true],
        ]);
    }

    private function seedPlan(bool $withExplore = false, int $days = 1): int
    {
        DB::table('event')->insert(['id' => 1, 'date' => '2026-03-15', 'days' => $days]);
        DB::table('plan')->insert(['id' => 1, 'event' => 1, 'last_change' => now()]);
        DB::table('event_program')->insert([
            ['event' => 1, 'first_program' => FirstProgram::CHALLENGE->value],
        ]);
        if ($withExplore) {
            DB::table('event_program')->insert([
                ['event' => 1, 'first_program' => FirstProgram::EXPLORE->value],
            ]);
        }

        return 1;
    }

    private function insertActivity(int $planId, int $atdId, string $start, bool $publicTime, ?int $exploreGroup = null): void
    {
        $groupId = DB::table('activity_group')->insertGetId(['plan' => $planId]);
        DB::table('activity')->insert([
            'activity_group' => $groupId,
            'activity_type_detail' => $atdId,
            'start' => $start,
            'explore_group' => $exploreGroup,
            'public_time' => $publicTime,
        ]);
    }
}

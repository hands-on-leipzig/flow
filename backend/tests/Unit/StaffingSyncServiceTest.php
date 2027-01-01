<?php

namespace Tests\Unit;

use App\Enums\FirstProgram;
use App\Http\Controllers\Api\EventStaffingAssignmentController;
use App\Http\Controllers\Api\EventStaffingController;
use App\Models\Event;
use App\Models\EventStaffingAssignment;
use App\Models\EventStaffingGroup;
use App\Models\EventStaffingRole;
use App\Services\StaffingSyncService;
use App\Support\PlanParameter;
use App\Support\StaffingAssignmentLabel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StaffingSyncServiceTest extends TestCase
{
    private StaffingSyncService $sync;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('StaffingSyncService tests require sqlite.');
        }

        $this->createSchema();
        $this->sync = app(StaffingSyncService::class);
    }

    public function test_sync_creates_groups_from_differentiation_count(): void
    {
        $this->seedChallengeEvent(lanes: 3);

        $stats = $this->sync->syncForEvent(1);

        $this->assertSame(1, $stats['roles']);
        $this->assertSame(3, $stats['groups_created']);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->first();
        $this->assertNotNull($role);
        $this->assertSame(2, $role->min);
        $this->assertSame(3, $role->best);
        $this->assertSame('Jury help text', $role->ui_description);
        $this->assertSame('Jury-Gruppe', $role->group_label);
        $this->assertSame(3, EventStaffingGroup::query()->where('event_staffing_role', $role->id)->count());
        $this->assertFalse($this->sync->staffingOk(1));
    }

    public function test_sync_marks_surplus_and_collapses_empty(): void
    {
        $this->seedChallengeEvent(lanes: 3);
        $this->sync->syncForEvent(1);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $group3 = EventStaffingGroup::query()
            ->where('event_staffing_role', $role->id)
            ->where('group_index', 3)
            ->firstOrFail();

        EventStaffingAssignment::create([
            'event_staffing_role' => $role->id,
            'event_staffing_group' => $group3->id,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        DB::table('plan_param_value')->where('parameter', 50)->update(['set_value' => '2']);
        PlanParameter::load(1); // warm nothing special; sync reloads

        $stats = $this->sync->syncForEvent(1);

        $group3->refresh();
        $this->assertTrue((bool) $group3->surplus);
        $this->assertGreaterThanOrEqual(1, $stats['groups_surplus']);
        $this->assertFalse($this->sync->staffingOk(1));

        EventStaffingAssignment::query()->where('event_staffing_group', $group3->id)->delete();
        $stats2 = $this->sync->syncForEvent(1);

        $this->assertDatabaseMissing('event_staffing_group', ['id' => $group3->id]);
        $this->assertGreaterThanOrEqual(1, $stats2['groups_collapsed']);
    }

    public function test_sync_snapshots_rule_values_on_next_run(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $this->sync->syncForEvent(1);

        DB::table('m_staffing_rule')->where('m_role', 4)->update([
            'min' => 1,
            'best' => 1,
            'ui_description' => 'updated',
        ]);

        $this->sync->syncForEvent(1);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $this->assertSame(1, $role->min);
        $this->assertSame(1, $role->best);
        $this->assertSame('updated', $role->ui_description);
        $this->assertSame('Jury-Gruppe', $role->group_label);

        DB::table('m_role')->where('id', 4)->update(['group_label' => 'Jury-Spur']);
        $this->sync->syncForEvent(1);
        $role->refresh();
        $this->assertSame('Jury-Spur', $role->group_label);
    }

    public function test_sync_allows_optional_catalog_role_with_min_zero(): void
    {
        $this->seedChallengeEvent(lanes: 1);

        DB::table('m_staffing_rule')->where('m_role', 4)->update([
            'min' => 0,
            'best' => 1,
        ]);

        $stats = $this->sync->syncForEvent(1);

        $this->assertSame(1, $stats['roles']);
        $this->assertNotContains('invalid min/best on rule for role 4', $stats['skipped']);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $this->assertSame(0, $role->min);
        $this->assertSame(1, $role->best);
    }

    public function test_program_off_marks_catalog_groups_surplus(): void
    {
        $this->seedChallengeEvent(lanes: 2);
        $this->sync->syncForEvent(1);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $g1 = EventStaffingGroup::query()->where('event_staffing_role', $role->id)->where('group_index', 1)->firstOrFail();
        EventStaffingAssignment::create([
            'event_staffing_role' => $role->id,
            'event_staffing_group' => $g1->id,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        // Detach Challenge from event → role no longer active
        DB::table('event_program')->where('event', 1)->delete();

        $this->sync->syncForEvent(1);

        $g1->refresh();
        $this->assertTrue((bool) $g1->surplus);
        $this->assertFalse($this->sync->staffingOk(1));
    }

    public function test_staffing_ok_when_min_met_and_no_surplus_people(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        DB::table('m_staffing_rule')->where('m_role', 4)->update(['min' => 1, 'best' => 1]);
        $this->sync->syncForEvent(1);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $group = EventStaffingGroup::query()->where('event_staffing_role', $role->id)->firstOrFail();
        EventStaffingAssignment::create([
            'event_staffing_role' => $role->id,
            'event_staffing_group' => $group->id,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        $this->assertTrue($this->sync->staffingOk(1));
    }

    public function test_summary_by_scope_counts_assigned_and_missing_min(): void
    {
        $this->seedChallengeEvent(lanes: 2);
        DB::table('m_staffing_rule')->where('m_role', 4)->update(['min' => 2, 'best' => 2]);
        $this->sync->syncForEvent(1);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $groups = EventStaffingGroup::query()
            ->where('event_staffing_role', $role->id)
            ->orderBy('group_index')
            ->get();

        EventStaffingAssignment::create([
            'event_staffing_role' => $role->id,
            'event_staffing_group' => $groups[0]->id,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        $summary = collect($this->sync->summaryByScope(1, [FirstProgram::CHALLENGE->value]))
            ->keyBy('key');

        $this->assertSame(0, $summary['cross']['assigned']);
        $this->assertSame(0, $summary['cross']['missing_min']);
        $this->assertSame(0, $summary['cross']['roles']);
        $this->assertSame(1, $summary['program:'.FirstProgram::CHALLENGE->value]['assigned']);
        $this->assertSame(3, $summary['program:'.FirstProgram::CHALLENGE->value]['missing_min']);
        $this->assertSame(1, $summary['program:'.FirstProgram::CHALLENGE->value]['roles']);
        $this->assertSame(0, $summary['local']['assigned']);
        $this->assertSame(0, $summary['local']['missing_min']);
        $this->assertSame(0, $summary['local']['roles']);
    }

    public function test_open_positions_aggregates_critical_and_recommended_per_role(): void
    {
        $this->seedChallengeEvent(lanes: 2);
        DB::table('m_staffing_rule')->where('m_role', 4)->update(['min' => 2, 'best' => 4]);
        $this->sync->syncForEvent(1);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $groups = EventStaffingGroup::query()
            ->where('event_staffing_role', $role->id)
            ->orderBy('group_index')
            ->get();

        EventStaffingAssignment::create([
            'event_staffing_role' => $role->id,
            'event_staffing_group' => $groups[0]->id,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        $openPositions = collect($this->sync->openPositionsByScope(1, [FirstProgram::CHALLENGE->value]))
            ->keyBy('key');

        $challenge = $openPositions['program:'.FirstProgram::CHALLENGE->value];
        $this->assertCount(1, $challenge['critical']);
        $this->assertSame('Jury', $challenge['critical'][0]['label']);
        $this->assertSame(3, $challenge['critical'][0]['wanted']);
        $this->assertNull($challenge['critical'][0]['group_id']);
        $this->assertCount(1, $challenge['recommended']);
        $this->assertSame('Jury', $challenge['recommended'][0]['label']);
        $this->assertSame(4, $challenge['recommended'][0]['wanted']);
        $this->assertArrayNotHasKey('cross', $openPositions->all());
    }

    public function test_open_positions_skips_surplus_groups(): void
    {
        $this->seedChallengeEvent(lanes: 2);
        $this->sync->syncForEvent(1);

        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $group = EventStaffingGroup::query()
            ->where('event_staffing_role', $role->id)
            ->where('group_index', 2)
            ->firstOrFail();
        $group->surplus = true;
        $group->save();

        DB::table('plan_param_value')->where('parameter', 50)->update(['set_value' => '1']);
        $this->sync->syncForEvent(1);

        $openPositions = $this->sync->openPositionsByScope(1, [FirstProgram::CHALLENGE->value]);
        $challenge = collect($openPositions)->firstWhere('key', 'program:'.FirstProgram::CHALLENGE->value);
        $this->assertNotNull($challenge);
        $this->assertSame(2, $challenge['critical'][0]['wanted']);
        $this->assertSame('Jury', $challenge['critical'][0]['label']);
        $this->assertSame(1, $challenge['recommended'][0]['wanted']);
    }

    public function test_ungrouped_catalog_role_creates_no_groups(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $this->insertUngroupedChallengeRole();

        $stats = $this->sync->syncForEvent(1);

        $head = EventStaffingRole::query()->where('event', 1)->where('m_role', 27)->first();
        $this->assertNotNull($head);
        $this->assertNull($head->group_label);
        $this->assertFalse((bool) $head->surplus);
        $this->assertSame(0, EventStaffingGroup::query()->where('event_staffing_role', $head->id)->count());
        $this->assertGreaterThanOrEqual(2, $stats['roles']);
    }

    public function test_sync_leaves_local_role_without_groups(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $local = EventStaffingRole::create([
            'event' => 1,
            'm_role' => null,
            'label' => 'Catering',
            'group_label' => null,
            'min' => 1,
            'best' => 1,
            'sequence' => 90,
            'surplus' => false,
        ]);

        $this->sync->syncForEvent(1);

        $this->assertSame(0, EventStaffingGroup::query()->where('event_staffing_role', $local->id)->count());
        $this->assertFalse((bool) $local->fresh()->surplus);
    }

    public function test_ungrouped_program_off_sets_role_surplus(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $this->insertUngroupedChallengeRole();
        $this->sync->syncForEvent(1);

        $head = EventStaffingRole::query()->where('event', 1)->where('m_role', 27)->firstOrFail();
        EventStaffingAssignment::create([
            'event_staffing_role' => $head->id,
            'event_staffing_group' => null,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        DB::table('event_program')->where('event', 1)->delete();
        $this->sync->syncForEvent(1);

        $head->refresh();
        $this->assertTrue((bool) $head->surplus);
        $this->assertSame(0, EventStaffingGroup::query()->where('event_staffing_role', $head->id)->count());
        $this->assertFalse($this->sync->staffingOk(1));
    }

    public function test_local_role_create_has_no_group(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $event = Event::query()->findOrFail(1);
        $controller = app(EventStaffingAssignmentController::class);

        $response = $controller->storeLocalRole(
            Request::create('/', 'POST', [
                'label' => 'Catering A',
                'min' => 1,
                'best' => 2,
            ]),
            $event,
        );

        $this->assertSame(201, $response->getStatusCode());
        $roleId = $response->getData(true)['role']['id'];
        $this->assertSame(0, EventStaffingGroup::query()->where('event_staffing_role', $roleId)->count());
    }

    public function test_assign_via_role_for_ungrouped(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $this->insertUngroupedChallengeRole();
        $this->sync->syncForEvent(1);

        $head = EventStaffingRole::query()->where('event', 1)->where('m_role', 27)->firstOrFail();
        DB::table('event_volunteer_roster')->insert([
            'event' => 1,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        $event = Event::query()->findOrFail(1);
        $controller = app(EventStaffingAssignmentController::class);
        $response = $controller->storeOnRole(
            Request::create('/', 'POST', ['volunteer_person' => 1]),
            $event,
            $head,
        );

        $this->assertSame(201, $response->getStatusCode());
        $this->assertDatabaseHas('event_staffing_assignment', [
            'event_staffing_role' => $head->id,
            'event_staffing_group' => null,
            'volunteer_person' => 1,
        ]);
    }

    public function test_person_can_hold_catalog_and_local_roles(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $this->insertUngroupedChallengeRole();
        $this->sync->syncForEvent(1);

        $head = EventStaffingRole::query()->where('event', 1)->where('m_role', 27)->firstOrFail();
        DB::table('event_volunteer_roster')->insert([
            'event' => 1,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        $event = Event::query()->findOrFail(1);
        $controller = app(EventStaffingAssignmentController::class);

        $catalog = $controller->storeOnRole(
            Request::create('/', 'POST', ['volunteer_person' => 1]),
            $event,
            $head,
        );
        $this->assertSame(201, $catalog->getStatusCode());

        $localResponse = $controller->storeLocalRole(
            Request::create('/', 'POST', [
                'label' => 'Catering',
                'min' => 1,
                'best' => 1,
            ]),
            $event,
        );
        $this->assertSame(201, $localResponse->getStatusCode());
        $localRole = EventStaffingRole::query()->findOrFail($localResponse->getData(true)['role']['id']);

        $local = $controller->storeOnRole(
            Request::create('/', 'POST', ['volunteer_person' => 1]),
            $event,
            $localRole,
        );
        $this->assertSame(201, $local->getStatusCode());

        $this->assertSame(
            2,
            EventStaffingAssignment::query()->where('volunteer_person', 1)->count()
        );
        $this->assertDatabaseHas('event_staffing_assignment', [
            'event_staffing_role' => $head->id,
            'volunteer_person' => 1,
        ]);
        $this->assertDatabaseHas('event_staffing_assignment', [
            'event_staffing_role' => $localRole->id,
            'volunteer_person' => 1,
        ]);
    }

    public function test_second_assign_same_role_is_idempotent(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $this->insertUngroupedChallengeRole();
        $this->sync->syncForEvent(1);

        $head = EventStaffingRole::query()->where('event', 1)->where('m_role', 27)->firstOrFail();
        DB::table('event_volunteer_roster')->insert([
            'event' => 1,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        $event = Event::query()->findOrFail(1);
        $controller = app(EventStaffingAssignmentController::class);

        $first = $controller->storeOnRole(
            Request::create('/', 'POST', ['volunteer_person' => 1]),
            $event,
            $head,
        );
        $second = $controller->storeOnRole(
            Request::create('/', 'POST', ['volunteer_person' => 1]),
            $event,
            $head,
        );

        $this->assertSame(201, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame(
            1,
            EventStaffingAssignment::query()
                ->where('event_staffing_role', $head->id)
                ->where('volunteer_person', 1)
                ->count()
        );
    }

    public function test_second_assign_on_ungrouped_role_is_not_capped(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $this->insertUngroupedChallengeRole();
        $this->sync->syncForEvent(1);

        DB::table('m_staffing_rule')->where('m_role', 27)->update(['min' => 1, 'best' => 1]);
        $this->sync->syncForEvent(1);

        $head = EventStaffingRole::query()->where('event', 1)->where('m_role', 27)->firstOrFail();
        $this->assertSame(1, $head->best);

        DB::table('volunteer_person')->insert([
            'id' => 2,
            'regional_partner' => 1,
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'email' => 'grace@example.com',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_volunteer_roster')->insert([
            ['event' => 1, 'volunteer_person' => 1, 'created_at' => now()],
            ['event' => 1, 'volunteer_person' => 2, 'created_at' => now()],
        ]);

        $event = Event::query()->findOrFail(1);
        $controller = app(EventStaffingAssignmentController::class);

        $first = $controller->storeOnRole(
            Request::create('/', 'POST', ['volunteer_person' => 1]),
            $event,
            $head,
        );
        $second = $controller->storeOnRole(
            Request::create('/', 'POST', ['volunteer_person' => 2]),
            $event,
            $head,
        );

        $this->assertSame(201, $first->getStatusCode());
        $this->assertSame(201, $second->getStatusCode());
        $this->assertSame(2, EventStaffingAssignment::query()->where('event_staffing_role', $head->id)->count());
    }

    public function test_open_positions_for_ungrouped_role_min_gap(): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $this->insertUngroupedChallengeRole();
        $this->sync->syncForEvent(1);

        $openPositions = collect($this->sync->openPositionsByScope(1, [FirstProgram::CHALLENGE->value]))
            ->keyBy('key');
        $challenge = $openPositions['program:'.FirstProgram::CHALLENGE->value];
        $head = collect($challenge['critical'])->firstWhere('label', 'Jury-Verantwortliche:r');
        $this->assertNotNull($head);
        $this->assertNull($head['group_id']);
        $this->assertSame(1, $head['wanted']);
    }

    public function test_assignment_tile_name_uses_group_label_and_program(): void
    {
        $this->seedChallengeEvent(lanes: 2);
        $this->sync->syncForEvent(1);
        $role = EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->firstOrFail();
        $group2 = EventStaffingGroup::query()
            ->where('event_staffing_role', $role->id)
            ->where('group_index', 2)
            ->firstOrFail();
        EventStaffingAssignment::create([
            'event_staffing_role' => $role->id,
            'event_staffing_group' => $group2->id,
            'volunteer_person' => 1,
            'created_at' => now(),
        ]);

        $byPerson = StaffingAssignmentLabel::assignmentsByPerson(1);
        $this->assertSame('CHALLENGE: Jury-Gruppe 2', $byPerson[1][0]['tile_name']);
        $this->assertSame('Jury (Jury-Gruppe 2)', $byPerson[1][0]['caption']);
        $this->assertSame('Jury', $byPerson[1][0]['label']);
        $this->assertSame(2, $byPerson[1][0]['group_index']);
        $this->assertSame('Jury-Gruppe', $byPerson[1][0]['group_label']);
    }

    public function test_assignment_labels_use_place_helper_except_allianz(): void
    {
        $this->seedChallengeEvent(lanes: 2);
        $c = FirstProgram::CHALLENGE->value;
        $f8 = FirstProgram::FUTURE_8->value;

        DB::table('m_parameter')->insert([
            ['id' => 48, 'name' => 'r_tables', 'value' => '2', 'first_program' => $c],
            ['id' => 210, 'name' => 'f8_fields', 'value' => '2', 'first_program' => $f8],
        ]);
        DB::table('plan_param_value')->insert([
            ['plan' => 1, 'parameter' => 48, 'set_value' => '2'],
            ['plan' => 1, 'parameter' => 210, 'set_value' => '2'],
        ]);
        DB::table('table_event')->insert([
            ['event' => 1, 'first_program' => $c, 'table_number' => 1, 'table_name' => 'Anton'],
        ]);

        DB::table('m_role')->insert([
            [
                'id' => 5,
                'name' => 'Schiedsrichter:in',
                'sequence' => 6,
                'first_program' => $c,
                'differentiation_parameter' => 'table',
                'staffable' => 1,
                'group_label' => 'Tisch',
            ],
            [
                'id' => 11,
                'name' => 'Robot-Check',
                'sequence' => 7,
                'first_program' => $c,
                'differentiation_parameter' => 'table',
                'staffable' => 1,
                'group_label' => 'Robot-Check',
            ],
            [
                'id' => 23,
                'name' => 'Schiedsrichter:in',
                'sequence' => 8,
                'first_program' => $f8,
                'differentiation_parameter' => 'table',
                'staffable' => 1,
                'group_label' => 'Spiel-Matte',
            ],
            [
                'id' => 35,
                'name' => 'Betreuer:in Allianz-Gespräche',
                'sequence' => 9,
                'first_program' => $f8,
                'differentiation_parameter' => 'table',
                'staffable' => 1,
                'group_label' => null,
            ],
        ]);

        $this->insertGroupedAssignment(10, 5, 'Schiedsrichter:in', 'Tisch', 1, 1);
        $this->insertGroupedAssignment(11, 11, 'Robot-Check', 'Robot-Check', 2, 1);
        $this->insertGroupedAssignment(12, 23, 'Schiedsrichter:in', 'Spiel-Matte', 3, 1);
        DB::table('volunteer_person')->insert([
            'id' => 4,
            'regional_partner' => 1,
            'first_name' => 'Dana',
            'last_name' => 'Alliance',
            'email' => 'dana@example.com',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('event_staffing_role')->insert([
            'id' => 13,
            'event' => 1,
            'm_role' => 35,
            'label' => 'Betreuer:in Allianz-Gespräche',
            'group_label' => null,
            'min' => 1,
            'best' => 1,
            'sequence' => 9,
        ]);
        DB::table('event_staffing_assignment')->insert([
            'event_staffing_role' => 13,
            'event_staffing_group' => null,
            'volunteer_person' => 4,
            'created_at' => now(),
        ]);

        $byPerson = StaffingAssignmentLabel::assignmentsByPerson(1);

        $this->assertSame('CHALLENGE: Anton', $byPerson[1][0]['tile_name']);
        $this->assertSame('Schiedsrichter:in (Anton)', $byPerson[1][0]['caption']);
        $this->assertSame('CHALLENGE: Robot-Check für Anton', $byPerson[2][0]['tile_name']);
        $this->assertSame('Robot-Check (Robot-Check für Anton)', $byPerson[2][0]['caption']);
        $this->assertSame('FUTURE_8: Matte rot', $byPerson[3][0]['tile_name']);
        $this->assertSame('Schiedsrichter:in (Matte rot)', $byPerson[3][0]['caption']);
        $this->assertSame('FUTURE_8: Betreuer:in Allianz-Gespräche', $byPerson[4][0]['tile_name']);
        $this->assertSame('Betreuer:in Allianz-Gespräche', $byPerson[4][0]['caption']);
    }

    public function test_ceremony_on_plan_does_not_staff_juror_unless_they_own_the_atd(): void
    {
        $this->seedChallengeEvent(lanes: 3);
        $this->insertUngroupedChallengeRole();

        DB::table('m_role')->insert([
            'id' => 2,
            'name' => 'Moderation',
            'sequence' => 2,
            'first_program' => null,
            'staffable' => 1,
            'group_label' => null,
        ]);
        DB::table('m_staffing_rule')->insert([
            'id' => 3,
            'm_role' => 2,
            'min' => 1,
            'best' => 1,
            'ui_description' => null,
        ]);

        DB::table('m_activity_type_detail')->insert([
            ['id' => 100, 'name' => 'Judging', 'role' => 4],
            ['id' => 101, 'name' => 'Awards', 'role' => 2],
        ]);
        DB::table('activity_group')->insert([
            'id' => 1,
            'activity_type_detail' => 101,
            'plan' => 1,
        ]);
        DB::table('activity')->insert([
            'id' => 1,
            'activity_group' => 1,
            'start' => '2026-01-01 10:00:00',
            'end' => '2026-01-01 10:30:00',
            'activity_type_detail' => 101,
            'extra_block' => null,
        ]);

        $this->sync->syncForEvent(1);

        $this->assertNull(
            EventStaffingRole::query()->where('event', 1)->where('m_role', 4)->first()
        );
        $this->assertNotNull(
            EventStaffingRole::query()->where('event', 1)->where('m_role', 2)->first()
        );
        $this->assertNotNull(
            EventStaffingRole::query()->where('event', 1)->where('m_role', 27)->first()
        );
    }

    public function test_robot_check_is_staffed_only_when_its_atd_is_on_the_plan(): void
    {
        $this->seedChallengeEvent(lanes: 1);

        DB::table('m_role')->insert([
            [
                'id' => 5,
                'name' => 'Schiedsrichter:in',
                'sequence' => 6,
                'first_program' => FirstProgram::CHALLENGE->value,
                'differentiation_parameter' => 'table',
                'staffable' => 1,
                'group_label' => null,
            ],
            [
                'id' => 11,
                'name' => 'Robot-Check',
                'sequence' => 7,
                'first_program' => FirstProgram::CHALLENGE->value,
                'differentiation_parameter' => 'table',
                'staffable' => 1,
                'group_label' => 'Robot-Check',
            ],
        ]);
        DB::table('m_staffing_rule')->insert([
            ['id' => 5, 'm_role' => 5, 'min' => 1, 'best' => 1, 'ui_description' => null],
            ['id' => 11, 'm_role' => 11, 'min' => 1, 'best' => 1, 'ui_description' => null],
        ]);

        DB::table('m_activity_type_detail')->insert([
            ['id' => 15, 'name' => 'Match', 'role' => 5],
            ['id' => 16, 'name' => 'Check', 'role' => 11],
        ]);
        DB::table('activity_group')->insert([
            'id' => 1,
            'activity_type_detail' => 15,
            'plan' => 1,
        ]);
        DB::table('activity')->insert([
            'id' => 1,
            'activity_group' => 1,
            'start' => '2026-01-01 10:00:00',
            'end' => '2026-01-01 10:30:00',
            'activity_type_detail' => 15,
            'extra_block' => null,
        ]);

        $this->sync->syncForEvent(1);

        $this->assertNotNull(
            EventStaffingRole::query()->where('event', 1)->where('m_role', 5)->first()
        );
        $this->assertNull(
            EventStaffingRole::query()->where('event', 1)->where('m_role', 11)->first()
        );
    }

    public function test_two_explore_groups_have_their_own_judge_groups_and_an_afternoon_lead(): void
    {
        $this->seedExploreEvent(['e_teams' => 12, 'e_mode' => 5, 'e1_teams' => 7, 'e1_lanes' => 2, 'e2_teams' => 5, 'e2_lanes' => 1], briefings: [109, 110]);

        $this->sync->syncForEvent(1);

        $roles = $this->staffingRoles();
        $this->assertSame([1, 1, 2], array_column($roles[9]['groups'], 'explore_group'));
        $this->assertArrayHasKey(32, $roles);
        $this->assertSame('Leitung (Nachmittag)', $roles[38]['label']);
        $this->assertSame([], $roles[38]['groups']);
        $this->assertSame([32 => 1, 38 => 2, 4 => null], [32 => $roles[32]['explore_group'], 38 => $roles[38]['explore_group'], 4 => $roles[4]['explore_group'] ?? null]);

        // The same person may lead in the morning and in the afternoon.
        DB::table('event_volunteer_roster')->insert(['event' => 1, 'volunteer_person' => 1]);
        foreach ([32, 38] as $mRole) {
            $response = app(EventStaffingAssignmentController::class)->storeOnRole(
                Request::create('/', 'POST', ['volunteer_person' => 1]),
                Event::findOrFail(1),
                EventStaffingRole::query()->where('m_role', $mRole)->firstOrFail(),
            );
            $this->assertSame(201, $response->getStatusCode());
        }
    }

    public function test_one_explore_group_has_no_afternoon_lead_and_no_half_day(): void
    {
        $this->seedExploreEvent(['e_teams' => 7, 'e_mode' => 3, 'e1_teams' => 7, 'e1_lanes' => 2, 'e2_teams' => 0, 'e2_lanes' => 0], briefings: [39]);

        $this->sync->syncForEvent(1);

        $roles = $this->staffingRoles();
        $this->assertSame([null, null], array_column($roles[9]['groups'], 'explore_group'));
        $this->assertArrayHasKey(32, $roles);
        $this->assertNull($roles[32]['explore_group']);
        $this->assertArrayNotHasKey(38, $roles);
    }

    /** @return array<int, array<string, mixed>> m_role => role as the Zuordnung page gets it */
    private function staffingRoles(): array
    {
        $data = app(EventStaffingController::class)->index(Event::findOrFail(1))->getData(true);

        return array_column($data['roles'], null, 'm_role');
    }

    /**
     * @param  array<string, int>  $params
     * @param  list<int>  $briefings  activity types on the plan: 39 one group, 109 and 110 two groups
     */
    private function seedExploreEvent(array $params, array $briefings): void
    {
        $this->seedChallengeEvent(lanes: 1);
        $explore = FirstProgram::EXPLORE->value;
        DB::table('event_program')->insert(['event' => 1, 'first_program' => $explore]);

        $ids = ['e_teams' => 6, 'e_mode' => 7, 'e1_teams' => 301, 'e1_lanes' => 302, 'e2_teams' => 303, 'e2_lanes' => 304];
        foreach ($params as $name => $value) {
            if ($ids[$name] > 300) {
                DB::table('m_parameter')->insert(['id' => $ids[$name], 'name' => $name, 'value' => '0', 'first_program' => $explore]);
            }
            DB::table('plan_param_value')->insert(['plan' => 1, 'parameter' => $ids[$name], 'set_value' => (string) $value]);
        }

        foreach ([[9, 'Gutachter:in', 'lane', 'Gutachter-Gruppe'], [32, 'Leitung', null, null], [38, 'Leitung (Nachmittag)', null, null]] as [$id, $name, $diff, $group]) {
            DB::table('m_role')->insert([
                'id' => $id, 'name' => $name, 'sequence' => 10, 'first_program' => $explore,
                'differentiation_parameter' => $diff, 'staffable' => 1, 'group_label' => $group,
            ]);
            DB::table('m_staffing_rule')->insert(['m_role' => $id, 'min' => 1, 'best' => 1]);
        }
        foreach ([40 => 9, 39 => 32, 109 => 32, 110 => 38] as $type => $role) {
            DB::table('m_activity_type_detail')->insert(['id' => $type, 'name' => 'T'.$type, 'role' => $role]);
        }
        foreach ([40, ...$briefings] as $type) {
            DB::table('activity_group')->insert(['id' => $type, 'activity_type_detail' => $type, 'plan' => 1]);
            DB::table('activity')->insert([
                'id' => $type, 'activity_group' => $type, 'activity_type_detail' => $type,
                'start' => '2026-01-01 10:00:00', 'end' => '2026-01-01 10:30:00',
            ]);
        }
    }

    private function insertUngroupedChallengeRole(): void
    {
        DB::table('m_role')->insert([
            'id' => 27,
            'name' => 'Jury-Verantwortliche:r',
            'sequence' => 3,
            'first_program' => FirstProgram::CHALLENGE->value,
            'differentiation_parameter' => null,
            'staffable' => 1,
            'group_label' => null,
        ]);
        DB::table('m_staffing_rule')->insert([
            'id' => 2,
            'm_role' => 27,
            'min' => 1,
            'best' => 1,
            'ui_description' => null,
        ]);
    }

    private function createSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('event', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('regional_partner')->default(1);
            $table->date('date')->nullable();
            $table->integer('level')->default(1);
            $table->integer('days')->default(1);
        });

        Schema::create('plan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event');
        });

        Schema::create('event_program', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event');
            $table->unsignedInteger('first_program');
        });

        Schema::create('m_first_program', function (Blueprint $table) {
            $table->id();
            $table->integer('sequence');
            $table->string('name')->nullable();
            $table->string('display_name')->nullable();
            $table->string('color_hex')->nullable();
            $table->string('logo_stem')->nullable();
            $table->string('logo_white')->nullable();
        });

        Schema::create('m_parameter', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type')->default('integer');
            $table->string('value')->nullable();
            $table->unsignedInteger('first_program')->nullable();
            $table->integer('level')->default(1);
            $table->string('context')->default('expert');
            $table->string('min')->nullable();
            $table->string('max')->nullable();
            $table->string('step')->nullable();
        });

        Schema::create('plan_param_value', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan');
            $table->unsignedBigInteger('parameter');
            $table->string('set_value')->nullable();
        });

        Schema::create('m_role', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_short')->nullable();
            $table->unsignedInteger('sequence')->default(0);
            $table->unsignedInteger('first_program')->nullable();
            $table->string('differentiation_parameter')->nullable();
            $table->boolean('preview_matrix')->default(false);
            $table->boolean('pdf_export')->default(false);
            $table->boolean('public_plan')->default(false);
            $table->boolean('staffable')->default(false);
            $table->string('group_label')->nullable();
        });

        Schema::create('m_activity_type_detail', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->string('name')->nullable();
            $table->unsignedInteger('role')->nullable();
        });

        Schema::create('extra_block', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('plan');
            $table->string('type')->nullable();
        });

        Schema::create('activity_group', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('activity_type_detail');
            $table->unsignedInteger('plan');
        });

        Schema::create('activity', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('activity_group');
            $table->datetime('start');
            $table->datetime('end');
            $table->unsignedInteger('activity_type_detail');
            $table->unsignedInteger('extra_block')->nullable();
        });

        Schema::create('m_staffing_rule', function (Blueprint $table) {
            $table->unsignedInteger('id')->autoIncrement();
            $table->unsignedInteger('m_role')->unique();
            $table->unsignedSmallInteger('min');
            $table->unsignedSmallInteger('best');
            $table->text('ui_description')->nullable();
        });

        Schema::create('volunteer_person', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('regional_partner')->default(1);
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email')->nullable();
            $table->timestamps();
        });

        Schema::create('event_staffing_role', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
            $table->unsignedInteger('m_role')->nullable();
            $table->string('label')->nullable();
            $table->string('group_label')->nullable();
            $table->unsignedSmallInteger('min');
            $table->unsignedSmallInteger('best');
            $table->text('ui_description')->nullable();
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->boolean('surplus')->default(false);
        });

        Schema::create('event_staffing_group', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event_staffing_role');
            $table->unsignedSmallInteger('group_index')->default(1);
            $table->boolean('surplus')->default(false);
        });

        Schema::create('event_staffing_assignment', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event_staffing_role');
            $table->unsignedInteger('event_staffing_group')->nullable();
            $table->unsignedInteger('volunteer_person');
            $table->timestamp('created_at')->nullable();
            $table->unique(['event_staffing_role', 'volunteer_person']);
        });

        Schema::create('table_event', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
            $table->unsignedInteger('first_program');
            $table->unsignedInteger('table_number');
            $table->string('table_name')->nullable();
        });

        Schema::create('event_volunteer_roster', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event');
            $table->unsignedInteger('volunteer_person');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    private function seedChallengeEvent(int $lanes): void
    {
        DB::table('m_first_program')->insert([
            ['id' => FirstProgram::EXPLORE->value, 'sequence' => 1, 'name' => 'EXPLORE'],
            ['id' => FirstProgram::CHALLENGE->value, 'sequence' => 2, 'name' => 'CHALLENGE'],
            ['id' => FirstProgram::FUTURE_8->value, 'sequence' => 5, 'name' => 'FUTURE_8'],
        ]);

        DB::table('m_parameter')->insert([
            ['id' => 1, 'name' => 'g_plan', 'value' => '1', 'first_program' => null],
            ['id' => 22, 'name' => 'c_teams', 'value' => '8', 'first_program' => FirstProgram::CHALLENGE->value],
            ['id' => 122, 'name' => 'c_mode', 'value' => '0', 'first_program' => FirstProgram::CHALLENGE->value],
            ['id' => 50, 'name' => 'j_lanes', 'value' => '0', 'first_program' => FirstProgram::CHALLENGE->value],
            ['id' => 6, 'name' => 'e_teams', 'value' => '0', 'first_program' => FirstProgram::EXPLORE->value],
            ['id' => 7, 'name' => 'e_mode', 'value' => '0', 'first_program' => FirstProgram::EXPLORE->value],
            ['id' => 200, 'name' => 'f8_teams', 'value' => '0', 'first_program' => FirstProgram::FUTURE_8->value],
            ['id' => 201, 'name' => 'f8_mode', 'value' => '0', 'first_program' => FirstProgram::FUTURE_8->value],
        ]);

        DB::table('event')->insert(['id' => 1, 'regional_partner' => 1, 'date' => '2026-01-01']);
        DB::table('plan')->insert(['id' => 1, 'event' => 1]);
        DB::table('event_program')->insert([
            ['event' => 1, 'first_program' => FirstProgram::CHALLENGE->value],
        ]);

        DB::table('plan_param_value')->insert([
            ['plan' => 1, 'parameter' => 122, 'set_value' => '1'],
            ['plan' => 1, 'parameter' => 22, 'set_value' => '8'],
            ['plan' => 1, 'parameter' => 50, 'set_value' => (string) $lanes],
        ]);

        DB::table('m_role')->insert([
            'id' => 4,
            'name' => 'Jury',
            'sequence' => 3,
            'first_program' => FirstProgram::CHALLENGE->value,
            'differentiation_parameter' => 'lane',
            'staffable' => 1,
            'group_label' => 'Jury-Gruppe',
        ]);

        DB::table('m_staffing_rule')->insert([
            'id' => 1,
            'm_role' => 4,
            'min' => 2,
            'best' => 3,
            'ui_description' => 'Jury help text',
        ]);

        DB::table('volunteer_person')->insert([
            'id' => 1,
            'regional_partner' => 1,
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertGroupedAssignment(
        int $roleRowId,
        int $mRoleId,
        string $label,
        string $groupLabel,
        int $personId,
        int $groupIndex,
    ): void {
        if ($personId !== 1) {
            DB::table('volunteer_person')->insert([
                'id' => $personId,
                'regional_partner' => 1,
                'first_name' => 'P'.$personId,
                'last_name' => 'Person',
                'email' => "p{$personId}@example.com",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('event_staffing_role')->insert([
            'id' => $roleRowId,
            'event' => 1,
            'm_role' => $mRoleId,
            'label' => $label,
            'group_label' => $groupLabel,
            'min' => 1,
            'best' => 1,
            'sequence' => $mRoleId,
        ]);
        $groupId = $roleRowId * 10;
        DB::table('event_staffing_group')->insert([
            'id' => $groupId,
            'event_staffing_role' => $roleRowId,
            'group_index' => $groupIndex,
        ]);
        DB::table('event_staffing_assignment')->insert([
            'event_staffing_role' => $roleRowId,
            'event_staffing_group' => $groupId,
            'volunteer_person' => $personId,
            'created_at' => now(),
        ]);
    }
}

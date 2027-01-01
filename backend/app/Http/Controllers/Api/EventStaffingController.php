<?php

namespace App\Http\Controllers\Api;

use App\Enums\FirstProgram;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventStaffingGroup;
use App\Models\EventStaffingRole;
use App\Services\StaffingSyncService;
use App\Support\ExploreGroupColor;
use App\Support\PlanParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class EventStaffingController extends Controller
{
    /** Explore lead roles (m_role) => Explore group; the afternoon lead is only staffed with two groups. */
    private const EXPLORE_LEADS = [32 => 1, 38 => 2];

    public function __construct(
        private StaffingSyncService $sync,
    ) {}

    public function index(Event $event): JsonResponse
    {
        $planId = (int) (DB::table('plan')->where('event', $event->id)->value('id') ?? 0);
        $event->loadMissing('programs');
        $programIds = $event->programs
            ->pluck('first_program')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $roles = EventStaffingRole::query()
            ->where('event', $event->id)
            ->with([
                'catalogRole',
                'assignments.person',
                'groups' => fn ($q) => $q->orderBy('group_index'),
                'groups.assignments.person',
            ])
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        $params = $planId > 0 ? PlanParameter::load($planId) : null;

        $payload = $roles->map(function (EventStaffingRole $role) use ($params) {
            $grouped = $role->isGrouped();
            $groups = $grouped
                ? $role->groups->map(function ($group) use ($role, $params) {
                    $people = $this->peoplePayload($group->assignments->map(fn ($a) => $a->person));
                    $filled = $people->count();
                    $label = trim((string) $role->group_label);

                    return [
                        'id' => $group->id,
                        'group_index' => $group->group_index,
                        'name' => $label === '' ? (string) $role->label : $label.' '.$group->group_index,
                        'explore_group' => $this->exploreGroup($role, $group, $params),
                        'surplus' => (bool) $group->surplus,
                        'filled' => $filled,
                        'min' => $role->min,
                        'best' => $role->best,
                        'under_min' => ! $group->surplus && $filled < $role->min,
                        'people' => $people,
                    ];
                })
                : collect();

            $rolePeople = $grouped
                ? collect()
                : $this->peoplePayload($role->assignments->map(fn ($a) => $a->person));

            return [
                'id' => $role->id,
                'm_role' => $role->m_role,
                'is_local' => $role->isLocal(),
                'label' => $role->label ?: ($role->catalogRole?->name ?? 'Rolle'),
                'group_label' => $role->group_label,
                'grouped' => $grouped,
                'explore_group' => $this->leadExploreGroup($role, $params),
                'surplus' => (bool) $role->surplus,
                'first_program' => $role->catalogRole?->first_program,
                'min' => $role->min,
                'best' => $role->best,
                'ui_description' => $role->ui_description,
                'sequence' => $role->sequence,
                'people' => $grouped ? [] : $rolePeople->all(),
                'groups' => $groups->values(),
            ];
        });

        return response()->json([
            'plan_id' => $planId ?: null,
            'roles' => $payload,
            'open_positions' => $this->sync->openPositionsByScope($event->id, $programIds),
        ]);
    }

    public function sync(Event $event): JsonResponse
    {
        $stats = $this->sync->syncForEvent($event->id);

        return response()->json([
            'ok' => true,
            'stats' => $stats,
        ]);
    }

    /** With two Explore groups on one day: 1 for a judge group of the morning, 2 for the afternoon. */
    private function exploreGroup(EventStaffingRole $role, EventStaffingGroup $group, ?PlanParameter $params): ?int
    {
        if ($params === null || $group->surplus
            || (int) $role->catalogRole?->first_program !== FirstProgram::EXPLORE->value
            || ! ExploreGroupColor::twoGroups($params)) {
            return null;
        }

        return $group->group_index <= (int) $params->get('e1_lanes', 0) ? 1 : 2;
    }

    private function leadExploreGroup(EventStaffingRole $role, ?PlanParameter $params): ?int
    {
        if ($params === null || $role->surplus || ! ExploreGroupColor::twoGroups($params)) {
            return null;
        }

        return self::EXPLORE_LEADS[(int) $role->m_role] ?? null;
    }

    private function peoplePayload($people)
    {
        return $people
            ->filter()
            ->sortBy([
                fn ($p) => mb_strtolower($p->last_name),
                fn ($p) => mb_strtolower($p->first_name),
            ])
            ->values()
            ->map(fn ($p) => [
                'id' => $p->id,
                'first_name' => $p->first_name,
                'last_name' => $p->last_name,
                'email' => $p->email,
                'organization' => $p->organization,
            ]);
    }
}

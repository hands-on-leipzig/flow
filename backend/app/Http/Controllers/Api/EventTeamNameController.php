<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Team;
use App\Support\ProgramCatalog;
use App\Support\TeamDataIndex;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Team name, written to DRAHT first and then to FLOW, so FLOW and the registration stay in step
 * and no sync difference appears.
 */
class EventTeamNameController extends Controller
{
    public function __construct(
        private readonly DrahtController $drahtController,
    ) {}

    public function update(Request $request, Event $event, Team $team): JsonResponse
    {
        if ((int) $team->event !== (int) $event->id) {
            return response()->json(['error' => 'Team gehört nicht zu dieser Veranstaltung.'], 404);
        }

        $validated = $request->validate([
            // FLOW stores at most 100 characters (team.name).
            'name' => ['required', 'string', 'max:100'],
        ]);
        $name = trim((string) $validated['name']);
        if ($name === '') {
            return response()->json(['error' => 'Der Teamname darf nicht leer sein.'], 422);
        }

        $teamNumberHot = (int) ($team->team_number_hot ?? 0);
        $drahtEventId = ProgramCatalog::drahtId($event, (int) $team->first_program);
        if ($teamNumberHot <= 0 || $drahtEventId === null || $drahtEventId <= 0) {
            return response()->json(['error' => 'Team ist nicht mit DRAHT verknüpft.'], 404);
        }

        $result = $this->drahtController->putTeamName($drahtEventId, $teamNumberHot, $name);
        if (! $result['ok']) {
            $status = in_array($result['status'], [400, 404], true) ? 422 : 502;

            return response()->json([
                'error' => $result['message'] ?? 'Teamname konnte nicht in DRAHT gespeichert werden.',
            ], $status);
        }

        $stored = is_string($result['data']['name'] ?? null) && $result['data']['name'] !== ''
            ? $result['data']['name']
            : $name;
        $team->name = $stored;
        $team->save();

        return response()->json([
            'name' => $stored,
            'changed' => (bool) ($result['data']['changed'] ?? true),
            'team' => TeamDataIndex::teamPayload($event, $team),
        ]);
    }
}

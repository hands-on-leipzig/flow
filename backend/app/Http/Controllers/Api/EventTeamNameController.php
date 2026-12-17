<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Team;
use App\Support\ProgramCatalog;
use App\Support\TeamDataIndex;
use App\Support\TeamNameLock;
use App\Support\TeamPlayersChangeMailer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Team name, written to DRAHT first and then to FLOW, so FLOW and the registration stay in step
 * and no sync difference appears. Coach and co-coaches get a mail when the name really changed.
 * Once the name is fixed (see TeamNameLock), only a FLOW admin may still change it.
 */
class EventTeamNameController extends Controller
{
    public function __construct(
        private readonly DrahtController $drahtController,
        private readonly TeamPlayersChangeMailer $mailer,
        private readonly TeamNameLock $lock,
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

        $locked = $this->lock->reasonFor($event, (int) $team->first_program);
        if ($locked !== null && ! $request->user()?->isFlowAdmin()) {
            return response()->json(['error' => $locked], 422);
        }

        $teamNumberHot = (int) ($team->team_number_hot ?? 0);
        $drahtEventId = ProgramCatalog::drahtId($event, (int) $team->first_program);
        if ($teamNumberHot <= 0 || $drahtEventId === null || $drahtEventId <= 0) {
            return response()->json(['error' => 'Team ist nicht mit DRAHT verknüpft.'], 404);
        }

        $previousName = (string) $team->name;
        $coaches = $this->coaches($drahtEventId, $teamNumberHot);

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
        $changed = (bool) ($result['data']['changed'] ?? ($stored !== $previousName));
        $team->name = $stored;
        $team->save();

        $mailed = 0;
        if ($changed) {
            $previous = is_string($result['data']['previous'] ?? null) ? $result['data']['previous'] : $previousName;
            $mailed = $this->mailer->sendNameChange($event, $team, $previous, $coaches);
        }

        return response()->json([
            'name' => $stored,
            'changed' => $changed,
            'mailed' => $mailed,
            'team' => TeamDataIndex::teamPayload($event, $team),
        ]);
    }

    /**
     * Coach rows of the team as DRAHT stores them; empty when DRAHT does not answer.
     *
     * @return list<array<string, mixed>>
     */
    private function coaches(int $drahtEventId, int $teamNumberHot): array
    {
        $response = $this->drahtController->getPeople($drahtEventId);
        if ($response->getStatusCode() !== 200) {
            return [];
        }
        $people = $response->getData(true);
        $coaches = is_array($people) ? ($people[(string) $teamNumberHot]['coaches'] ?? []) : [];

        return is_array($coaches) ? array_values(array_filter($coaches, 'is_array')) : [];
    }
}

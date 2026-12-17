<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Team;
use App\Support\KeycloakAccessToken;
use App\Support\TeamDataIndex;
use App\Support\TeamPeopleCounts;
use App\Support\TeamPhotoConsents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Fotoerlaubnis per person for regional partners.
 *
 * Body, one of:
 *   { key, status: granted|denied|null }      set or clear a person's consent
 *   { orphan_key, assign_to }                 give a consent that matches nobody to a person
 *   { orphan_key, remove: true }              delete a consent that matches nobody
 */
class EventTeamPhotoConsentController extends Controller
{
    public function update(Request $request, Event $event, Team $team): JsonResponse
    {
        if ((int) $team->event !== (int) $event->id) {
            return response()->json(['error' => 'Team gehört nicht zu dieser Veranstaltung.'], 404);
        }

        $breakdown = TeamPeopleCounts::breakdownForTeam($event, $team->id);
        if (! is_array($breakdown) || ! isset($breakdown['persons'])) {
            return response()->json(['error' => 'Die Personen dieses Teams konnten nicht aus DRAHT geladen werden.'], 502);
        }
        $persons = collect($breakdown['persons'])->keyBy('key');
        $by = KeycloakAccessToken::email($request);

        try {
            if ($request->filled('orphan_key')) {
                $orphanKey = (string) $request->input('orphan_key');
                if ($request->boolean('remove')) {
                    TeamPhotoConsents::deleteOrphan($team->id, $orphanKey);
                } else {
                    $person = $persons->get((string) $request->input('assign_to', ''));
                    if ($person === null) {
                        return response()->json(['error' => 'Diese Person gehört nicht zum Team.'], 422);
                    }
                    TeamPhotoConsents::assignOrphan($team->id, $orphanKey, $person, $by);
                }
            } else {
                $person = $persons->get((string) $request->input('key', ''));
                if ($person === null) {
                    return response()->json(['error' => 'Diese Person gehört nicht zum Team.'], 422);
                }
                $status = $request->input('status');
                if ($status !== null && ! in_array($status, TeamPhotoConsents::STATUSES, true)) {
                    return response()->json(['error' => 'Ungültige Fotoerlaubnis.'], 422);
                }
                TeamPhotoConsents::set($team->id, $person, $status, TeamPhotoConsents::SOURCE_RP, $by);
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $fresh = TeamPeopleCounts::breakdownForTeam($event, $team->id) ?? [];

        return response()->json([
            'persons' => array_map(
                fn (array $person) => TeamPhotoConsents::publicPerson($person),
                $fresh['persons'] ?? [],
            ),
            'photo_orphans' => $fresh['photo_orphans'] ?? [],
            'team' => TeamDataIndex::teamPayload($event, $team),
        ]);
    }
}

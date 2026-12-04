<?php

namespace App\Http\Controllers\Api;

use App\Export\Spreadsheet\SpreadsheetResponse;
use App\Export\Teams\TeamDataSpreadsheetSource;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventTeamField;
use App\Models\EventTeamFieldValue;
use App\Models\Team;
use App\Support\TeamDataColumns;
use App\Support\TeamDataCustomFields;
use App\Support\TeamDataIndex;
use App\Support\TeamIdsFilter;
use App\Support\TeamMealCounts;
use App\Support\TeamPeopleCounts;
use App\Mail\TeamDataDeadlineMail;
use App\Support\TeamPhotoCounts;
use App\Support\VolunteerCollectOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class EventTeamDataController extends Controller
{
    public function __construct(
        private readonly DrahtController $drahtController,
    ) {}

    public function index(Event $event): JsonResponse
    {
        return response()->json(TeamDataIndex::payloadForEvent($event));
    }

    public function update(Request $request, Event $event, Team $team): JsonResponse
    {
        if ((int) $team->event !== (int) $event->id) {
            return response()->json(['error' => 'Team gehört nicht zu dieser Veranstaltung.'], 404);
        }

        $collectMeal = VolunteerCollectOptions::collectsMeal($event);
        $customFields = TeamDataColumns::customFieldsForEvent($event->id);
        $fieldsByKey = $customFields->keyBy('field_key');
        $peopleCount = TeamPeopleCounts::countsByTeamIdForEvent($event)[$team->id] ?? null;

        if ($request->has('photo_consent')) {
            $validation = TeamPhotoCounts::validateCountMap($request->input('photo_consent'));
            if (! $validation['ok']) {
                return response()->json(['error' => $validation['error']], 422);
            }
            if ($peopleCount !== null && array_sum($validation['api']) !== (int) $peopleCount) {
                return response()->json(['error' => 'Fotoerlaubnis muss in der Summe der Personenanzahl entsprechen.'], 422);
            }
            try {
                TeamPhotoCounts::replaceForTeam($team->id, $validation['api']);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
        }

        if ($request->has('meals')) {
            if (! $collectMeal) {
                return response()->json(['error' => 'Essen ist für diese Veranstaltung deaktiviert.'], 422);
            }
            $meals = $request->input('meals');
            if (! is_array($meals)) {
                return response()->json(['error' => 'Ungültige Essensdaten.'], 422);
            }
            $normalized = [];
            foreach ($meals as $key => $count) {
                $normalized[(string) $key] = (int) $count;
            }
            if ($peopleCount !== null && array_sum($normalized) !== (int) $peopleCount) {
                return response()->json(['error' => 'Essen muss in der Summe der Personenanzahl entsprechen.'], 422);
            }
            try {
                TeamMealCounts::replaceForTeam($team->id, $event->id, $normalized);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
        }

        if ($request->has('custom')) {
            $custom = $request->input('custom');
            if (! is_array($custom)) {
                return response()->json(['error' => 'Ungültige Zusatzfelder.'], 422);
            }

            try {
                DB::transaction(function () use ($custom, $fieldsByKey, $team) {
                    foreach ($custom as $fieldKey => $value) {
                        $fieldKey = (string) $fieldKey;
                        /** @var EventTeamField|null $field */
                        $field = $fieldsByKey->get($fieldKey);
                        if (! $field) {
                            throw new \InvalidArgumentException('Unbekanntes Zusatzfeld: '.$fieldKey);
                        }

                        $validation = TeamDataCustomFields::validateValue($field, $value);
                        if (! $validation['ok']) {
                            throw new \InvalidArgumentException($validation['error']);
                        }

                        if ($validation['stored'] === null) {
                            EventTeamFieldValue::query()
                                ->where('team', $team->id)
                                ->where('event_team_field', $field->id)
                                ->delete();
                            continue;
                        }

                        EventTeamFieldValue::query()->updateOrCreate(
                            ['team' => $team->id, 'event_team_field' => $field->id],
                            ['value' => $validation['stored'], 'updated_at' => now()],
                        );
                    }
                });
            } catch (\InvalidArgumentException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
        }

        return response()->json(TeamDataIndex::teamPayload($event, $team));
    }

    public function exportXlsx(Request $request, Event $event)
    {
        return SpreadsheetResponse::download(
            (new TeamDataSpreadsheetSource(
                $event,
                TeamIdsFilter::parse($request),
            ))->document()
        );
    }

    public function updateDeadline(Request $request, Event $event): JsonResponse
    {
        $deadlineRules = ['required', 'date_format:Y-m-d'];
        if ($event->date) {
            // Team names must be final before the event day, or late JOIN edits miss SCORE.
            $deadlineRules[] = 'before:'.\Carbon\Carbon::parse($event->date)->toDateString();
        }
        $validated = $request->validate([
            'deadline' => $deadlineRules,
            'answers_deadline' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'deadline.before' => 'Die Frist Teilnehmende muss spätestens am Tag vor der Veranstaltung liegen.',
        ]);

        $event->loadMissing('programs');
        $drahtIds = [];
        foreach ($event->programs as $program) {
            $drahtId = (int) ($program->draht_id ?? 0);
            if ($drahtId > 0) {
                $drahtIds[$drahtId] = $drahtId;
            }
        }
        if ($drahtIds === []) {
            return response()->json(['error' => 'Veranstaltung ist nicht mit DRAHT verknüpft.'], 422);
        }

        $deadline = $validated['deadline'];
        $answersDeadline = $validated['answers_deadline'] ?? null;
        $changed = false;
        $coaches = [];
        foreach ($drahtIds as $drahtId) {
            $result = $this->drahtController->putTeamDataDeadline($drahtId, $deadline, $answersDeadline);
            if (! $result['ok'] || ! is_array($result['data'])) {
                $status = in_array($result['status'], [400, 404], true) ? 422 : 502;

                return response()->json([
                    'error' => $result['message'] ?? 'Frist konnte nicht in DRAHT gespeichert werden.',
                ], $status);
            }
            if (! empty($result['data']['changed'])) {
                $changed = true;
            }
            foreach ($result['data']['coaches'] ?? [] as $coach) {
                if (! is_array($coach)) {
                    continue;
                }
                $email = strtolower(trim((string) ($coach['email'] ?? '')));
                if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $coaches[$email] = trim((string) ($coach['firstname'] ?? ''));
            }
        }

        $mailed = 0;
        if ($changed) {
            $formatted = \Carbon\Carbon::parse($deadline)->locale('de')->isoFormat('DD.MM.YYYY');
            $office = 'info@hands-on-technology.org';
            foreach ($coaches as $email => $firstname) {
                if ($email === $office) {
                    continue;
                }
                Mail::to($email)->send(new TeamDataDeadlineMail($event->name, $formatted, $firstname));
                $mailed++;
            }
            Mail::to($office)->send(new TeamDataDeadlineMail($event->name, $formatted, '', true));
            $mailed++;
        }

        return response()->json([
            'team_data_deadline' => $deadline,
            'answers_deadline' => is_array($result['data'] ?? null)
                ? ($result['data']['answers_deadline'] ?? $answersDeadline ?? $deadline)
                : ($answersDeadline ?? $deadline),
            'changed' => $changed,
            'mailed' => $mailed,
        ]);
    }
}

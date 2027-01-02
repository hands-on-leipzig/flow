<?php

namespace App\Http\Controllers\Api;

use App\Export\Spreadsheet\SpreadsheetResponse;
use App\Export\Volunteers\VolunteerPersonSpreadsheetSource;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventVolunteerRoster;
use App\Models\VolunteerPerson;
use App\Services\PdfDownloadRecorder;
use App\Services\VolunteerCancellationService;
use App\Services\VolunteerPersonImportService;
use App\Support\GermanMobileNumber;
use App\Support\PersonIdsFilter;
use App\Support\SpreadsheetExportVariant;
use App\Support\VolunteerPersonColumns;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class VolunteerPersonController extends Controller
{
    /**
     * RP pool for the event's regional partner.
     */
    public function index(Request $request, Event $event, VolunteerCancellationService $cancellations): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $query = VolunteerPerson::query()
            ->where('regional_partner', $event->regional_partner)
            ->orderBy('last_name')
            ->orderBy('first_name');

        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('mobile', 'like', $like)
                    ->orWhere('organization', 'like', $like);
            });
        }

        $rosterIds = EventVolunteerRoster::query()
            ->where('event', $event->id)
            ->pluck('volunteer_person')
            ->all();

        $cancelledAt = $cancellations->datesByPerson($event->id);
        $persons = $query->get();
        $eventsByPerson = $this->eventsByPerson($persons->modelKeys());

        $people = $persons->map(function (VolunteerPerson $person) use ($rosterIds, $event, $eventsByPerson, $cancelledAt) {
            $otherEvents = array_diff_key($eventsByPerson[$person->id] ?? [], [$event->id => true]);

            return [
                ...$this->serializePerson($person, in_array($person->id, $rosterIds, true)),
                'other_rosters' => array_values($otherEvents),
                'cancelled_at' => ($cancelledAt[$person->id] ?? null)?->toIso8601String(),
            ];
        });

        return response()->json([
            'people' => $people,
            'columns' => VolunteerPersonColumns::tablePayload(),
            'country' => $event->country,
        ]);
    }

    public function store(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => ['nullable', 'email', 'max:255'],
            'mobile' => 'nullable|string|max:50',
            'organization' => 'nullable|string|max:255',
        ]);

        $mobile = $this->normalizeMobile($validated['mobile'] ?? null, $event->country);

        $person = VolunteerPerson::create([
            'regional_partner' => $event->regional_partner,
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $this->normalizeEmail($validated['email'] ?? null),
            'mobile' => $mobile,
            'organization' => $this->nullableTrim($validated['organization'] ?? null),
        ]);

        return response()->json([
            'person' => $this->serializePerson($person, false),
        ], 201);
    }

    public function update(Request $request, VolunteerPerson $volunteer): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => 'sometimes|required|string|max:100',
            'last_name' => 'sometimes|required|string|max:100',
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'mobile' => 'nullable|string|max:50',
            'organization' => 'nullable|string|max:255',
        ]);

        if (array_key_exists('mobile', $validated)) {
            // People belong to a regional partner, not to one event. The planner page adds the calling code.
            $validated['mobile'] = $this->normalizeMobile($validated['mobile']);
        }

        if (array_key_exists('organization', $validated)) {
            $validated['organization'] = $this->nullableTrim($validated['organization']);
        }

        if (array_key_exists('email', $validated)) {
            $validated['email'] = $this->normalizeEmail($validated['email']);
        }

        $volunteer->fill($validated);
        $volunteer->save();

        return response()->json([
            'person' => $this->serializePerson($volunteer->fresh(), null),
        ]);
    }

    public function destroy(VolunteerPerson $volunteer): JsonResponse
    {
        $events = $this->eventsByPerson([$volunteer->id])[$volunteer->id] ?? [];
        if ($events !== []) {
            return response()->json([
                'error' => 'Löschen nicht möglich: Steht auf der Helfer:innenliste von '.implode(', ', $events).'.',
            ], 409);
        }

        $volunteer->delete();

        return response()->json(['ok' => true]);
    }

    public function import(Request $request, Event $event, VolunteerPersonImportService $importService): JsonResponse
    {
        $validated = $request->validate([
            'dry_run' => 'sometimes|boolean',
            'rows' => 'required|array|max:'.VolunteerPersonImportService::MAX_ROWS,
            'rows.*.first_name' => 'required|string|max:100',
            'rows.*.last_name' => 'required|string|max:100',
            'rows.*.email' => 'nullable|string|max:255',
            'rows.*.mobile' => 'nullable|string|max:50',
            'rows.*.organization' => 'nullable|string|max:255',
            'rows.*.create_anyway' => 'sometimes|boolean',
        ]);

        $result = $importService->import(
            $event,
            $validated['rows'],
            (bool) ($validated['dry_run'] ?? false),
        );

        if ($result['errors'] !== [] && $result['results'] === []) {
            return response()->json($result, 422);
        }

        return response()->json($result);
    }

    public function exportXlsx(Request $request, Event $event): Response
    {
        $scope = $request->query('scope', 'pool'); // pool | roster
        if (! in_array($scope, ['pool', 'roster'], true)) {
            $scope = 'pool';
        }

        app(PdfDownloadRecorder::class)->record((int) $event->id, 'excel_volunteers');

        return SpreadsheetResponse::download(
            (new VolunteerPersonSpreadsheetSource(
                $event,
                $scope,
                PersonIdsFilter::parse($request),
                SpreadsheetExportVariant::parse($request),
            ))->document()
        );
    }

    private function serializePerson(VolunteerPerson $person, ?bool $onRoster): array
    {
        $payload = [
            'id' => $person->id,
            'regional_partner' => $person->regional_partner,
            'draht_id' => $person->hasAccount() ? (int) $person->draht_id : null,
            'has_account' => $person->hasAccount(),
            'first_name' => $person->first_name,
            'last_name' => $person->last_name,
            'email' => $person->email,
            'mobile' => $person->mobile,
            'organization' => $person->organization,
            'created_at' => optional($person->created_at)?->toIso8601String(),
            'updated_at' => optional($person->updated_at)?->toIso8601String(),
        ];

        if ($onRoster !== null) {
            $payload['on_roster'] = $onRoster;
        }

        return $payload;
    }

    private function normalizeMobile(?string $mobile, ?string $country = null): ?string
    {
        $result = GermanMobileNumber::validateAndNormalize($mobile, $country);
        if (! $result['ok']) {
            throw ValidationException::withMessages([
                'mobile' => [$result['error']],
            ]);
        }

        return $result['normalized'];
    }

    private function normalizeEmail(mixed $value): ?string
    {
        $trimmed = $this->nullableTrim($value);
        if ($trimmed === null) {
            return null;
        }

        return strtolower($trimmed);
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Events with these people on the roster or in a role. They block deleting the person.
     *
     * @param  list<int>  $personIds
     * @return array<int, array<int, string>>  person id => event id => "Chur (28.11.2026)", newest first
     */
    private function eventsByPerson(array $personIds): array
    {
        $roster = DB::table('event_volunteer_roster')
            ->whereIn('volunteer_person', $personIds)
            ->select(['volunteer_person', 'event']);
        $links = DB::table('event_staffing_assignment as a')
            ->join('event_staffing_role as r', 'r.id', '=', 'a.event_staffing_role')
            ->whereIn('a.volunteer_person', $personIds)
            ->select(['a.volunteer_person', 'r.event'])
            ->union($roster);

        $events = [];
        DB::query()
            ->fromSub($links, 'l')
            ->join('event as e', 'e.id', '=', 'l.event')
            ->orderByDesc('e.date')
            ->get(['l.volunteer_person', 'e.id', 'e.name', 'e.date'])
            ->each(function ($row) use (&$events) {
                $date = $row->date ? ' ('.Carbon::parse($row->date)->format('d.m.Y').')' : '';
                $events[(int) $row->volunteer_person][(int) $row->id] = $row->name.$date;
            });

        return $events;
    }
}

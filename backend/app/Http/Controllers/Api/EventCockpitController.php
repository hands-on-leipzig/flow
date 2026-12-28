<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Scor\ScorAccessException;
use App\Scor\ScorPublicGame;
use App\Services\CheckInService;
use App\Services\CockpitResultsService;
use App\Services\CockpitRoomSearchService;
use App\Services\CockpitScheduleService;
use App\Services\CockpitService;
use App\Services\CockpitStagePresentationService;
use App\Services\CockpitTimeShiftService;
use App\Services\CockpitVolunteerService;
use App\Support\EventDayClock;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Cockpit inside FLOW. Uses the FLOW login, so it works without PIN and while
 * the Cockpit app is closed. Event access is checked by the route middleware.
 */
class EventCockpitController extends Controller
{
    public function __construct(
        private CockpitScheduleService $schedule,
        private CockpitTimeShiftService $timeShift,
        private CockpitResultsService $results,
        private ScorPublicGame $publicGame,
        private ContaoController $contao,
        private CheckInService $checkIn,
        private CockpitStagePresentationService $stagePresentations,
        private CockpitService $cockpit,
        private CockpitRoomSearchService $roomSearch,
        private CockpitVolunteerService $volunteers,
    ) {}

    /** A test clock for the preview of the Cockpit app. */
    public function appTestClock(Request $request, Event $event): JsonResponse
    {
        if (! CockpitService::testClockAllowed($event)) {
            return response()->json(['error' => 'Die Uhr lässt sich gerade nicht verstellen. Am Tag der Veranstaltung gilt die echte Uhr.'], 422);
        }

        $data = $request->validate([
            'time' => ['required', 'date_format:H:i'],
            'day' => ['required', 'integer', 'min:1'],
        ]);
        $token = $this->cockpit->makeTestClockToken($event, $data['time'], (int) $data['day']);

        return $token === null
            ? response()->json(['error' => 'Die Veranstaltung hat kein Datum.'], 422)
            : response()->json(['token' => $token]);
    }

    public function schedule(Request $request, Event $event): JsonResponse
    {
        return response()->json($this->schedule->state($event, $this->pivot($request, $event)));
    }

    public function timeshiftBootstrap(Request $request, Event $event): JsonResponse
    {
        return response()->json($this->timeShift->state($event, $this->pivot($request, $event)));
    }

    public function timeshiftShift(Request $request, Event $event): JsonResponse
    {
        $minutes = (int) $request->input('minutes');
        if (! CockpitTimeShiftService::isValidMinutes($minutes)) {
            return response()->json(['error' => 'Ungültige Anzahl Minuten.'], 422);
        }

        return response()->json($this->timeShift->shift($event, $minutes, $this->pivot($request, $event)));
    }

    public function results(Event $event): JsonResponse
    {
        return response()->json($this->results->sections($event));
    }

    /** One switch for all programs of the event. */
    public function saveAutoRelease(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->results->setAutoRelease($event, (bool) $data['enabled']);

        return response()->json(['auto_release' => (bool) $data['enabled']]);
    }

    public function saveGameRound(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'round' => ['required', 'integer', 'min:1'],
            'visible' => ['required', 'boolean'],
        ]);

        try {
            return response()->json($this->publicGame->setRound($event->id, (int) $data['round'], (bool) $data['visible']));
        } catch (ScorAccessException $e) {
            return response()->json(['error' => $e->getMessage()], $e->status);
        }
    }

    public function getRounds(Request $request, Event $event): JsonResponse
    {
        return $this->contao->getRoundsToShowEndpoint($request, $event->id);
    }

    public function saveRounds(Request $request, Event $event): JsonResponse
    {
        return $this->contao->saveRoundsToShow($request, $event->id);
    }

    public function stagePresentationsBootstrap(Event $event): JsonResponse
    {
        return response()->json($this->stagePresentations->state($event));
    }

    public function stagePresentationsSaveSelection(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'program' => ['required', 'string', 'max:50'],
            'teams' => ['present', 'array'],
            'teams.*' => ['nullable', 'integer'],
        ]);

        return response()->json($this->stagePresentations->saveSelection($event, $data['program'], $data['teams']));
    }

    public function stagePresentationsSetLock(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'program' => ['required', 'string', 'max:50'],
            'locked' => ['required', 'boolean'],
        ]);

        return response()->json($this->stagePresentations->setLock($event, $data['program'], (bool) $data['locked']));
    }

    public function volunteers(Event $event): JsonResponse
    {
        return response()->json($this->volunteers->state($event));
    }

    public function chooseVolunteer(Request $request, Event $event, int $match): JsonResponse
    {
        $data = $request->validate(CockpitVolunteerService::CHOICE_RULES);

        return response()->json($this->volunteers->choose($event, $match, $data['team']));
    }

    public function publishVolunteers(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        return response()->json($this->volunteers->publish($event, (bool) $data['enabled']));
    }

    /** Checked-in counts per program, as in the Check-In app. */
    public function attendanceTotals(Event $event): JsonResponse
    {
        return response()->json($this->checkIn->overview($event));
    }

    public function overview(Event $event): JsonResponse
    {
        return response()->json($this->checkIn->overviewAttendance($event));
    }

    public function phonebook(Request $request, Event $event): JsonResponse
    {
        $q = (string) $request->query('q', '');

        return response()->json([
            'rooms' => $this->roomSearch->search($event, $q, $this->pivot($request, $event)),
            'contacts' => $this->checkIn->phonebookContacts($event, $q),
        ]);
    }

    public function subjectContacts(Event $event, string $subjectType, int $subjectId): JsonResponse
    {
        return response()->json(['contacts' => $this->checkIn->callContacts($event, $subjectType, $subjectId)]);
    }

    public function setSubjectStatus(Request $request, Event $event, string $subjectType, int $subjectId): JsonResponse
    {
        $data = $request->validate(CheckInService::STATUS_RULES);
        $this->checkIn->setStatus($event, $subjectType, $subjectId, $data, 'Cockpit');

        return response()->json($this->checkIn->status($event, $subjectType, $subjectId));
    }

    /** Another time for testing (test_time, test_day); on the days of the event it is ignored. */
    private function pivot(Request $request, Event $event): Carbon
    {
        $date = $event->date ? Carbon::parse($event->date)->format('Y-m-d') : null;
        $days = max(1, (int) ($event->days ?? 1));
        $time = $request->input('test_time');

        if (is_string($time) && CockpitService::testClockAllowed($event)) {
            $test = EventDayClock::at($date, $days, $time, (int) $request->input('test_day', 1));
            if ($test) {
                return $test;
            }
        }

        return EventDayClock::live($date, $days);
    }
}

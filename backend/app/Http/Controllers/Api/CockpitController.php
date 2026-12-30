<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Scor\ScorAccessException;
use App\Scor\ScorPublicGame;
use App\Services\CheckInService;
use App\Services\CockpitResetService;
use App\Services\CockpitResultsService;
use App\Services\CockpitRoomSearchService;
use App\Services\CockpitScheduleService;
use App\Services\CockpitService;
use App\Services\CockpitStagePresentationService;
use App\Services\CockpitVolunteerService;
use App\Services\EventScreenService;
use App\Services\EventTitleService;
use App\Services\SeasonService;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class CockpitController extends Controller
{
    public function __construct(
        private CockpitService $cockpit,
        private CheckInService $checkIn,
        private ContaoController $contao,
        private CockpitScheduleService $schedule,
        private CockpitStagePresentationService $stagePresentations,
        private EventTitleService $eventTitles,
        private ScorPublicGame $publicGame,
        private CockpitResultsService $results,
        private EventScreenService $screens,
        private CockpitRoomSearchService $roomSearch,
        private CockpitVolunteerService $volunteers,
    ) {}

    public function getSettings(Event $event): JsonResponse
    {
        return response()->json($this->cockpit->settingsPayload($event));
    }

    public function updateSettings(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate([
            'enabled' => 'sometimes|boolean',
            'pin' => 'sometimes|nullable|string|max:16',
        ]);

        try {
            return response()->json($this->cockpit->updateSettings($event, $data));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function reset(Request $request, Event $event, CockpitResetService $reset): JsonResponse
    {
        $data = $request->validate(['attendance' => 'required|boolean']);
        $reset->reset($event, (bool) $data['attendance']);

        return response()->json(['ok' => true]);
    }

    public function bootstrap(string $slug): JsonResponse
    {
        $event = $this->eventBySlug($slug);

        return response()
            ->json($this->eventTitles->withTitles([
                'event_id' => $event->id,
                'event_name' => $this->eventTitles->getEventTitleLong($event),
                'slug' => $event->slug,
                'enabled' => (bool) $event->cockpit_enabled,
                'public_link' => $event->link,
            ], $event))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate')
            ->header('Pragma', 'no-cache');
    }

    public function openSession(Request $request, string $slug): JsonResponse
    {
        $event = $this->eventBySlug($slug);

        if (! $event->cockpit_enabled) {
            return response()->json(['error' => 'Cockpit ist nicht geöffnet.'], 423);
        }

        $rateKey = sprintf('day-app-pin:cockpit:%s:%s', $slug, $request->ip());
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return response()->json(['error' => 'Zu viele PIN-Versuche. Bitte warte eine Minute.'], 429);
        }

        $pin = (string) $request->input('pin', '');
        if (! $this->cockpit->verifyPin($event, $pin)) {
            RateLimiter::hit($rateKey, 60);

            return response()->json(['error' => 'PIN ungültig.'], 401);
        }

        RateLimiter::clear($rateKey);

        return response()->json($this->eventTitles->withTitles([
            'token' => $this->cockpit->makeSessionToken($event),
            'event_id' => $event->id,
            'event_name' => $this->eventTitles->getEventTitleLong($event),
        ], $event));
    }

    public function schedule(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        return response()->json($this->schedule->state($event, $this->testPivot($request, $event)));
    }

    public function getRounds(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        return $this->contao->getRoundsToShowEndpoint($request, $event->id);
    }

    public function saveRounds(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        return $this->contao->saveRoundsToShow($request, $event->id);
    }

    /**
     * Programs with a results page in the Cockpit: Challenge (SCORE rounds in Contao) and Future 8+ (SCORE rounds in FLOW, without the last one).
     */
    public function results(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        return response()->json($this->results->sections($event));
    }

    /** One switch for all programs of the event. */
    public function saveAutoRelease(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->results->setAutoRelease($event, (bool) $data['enabled']);

        return response()->json(['auto_release' => (bool) $data['enabled']]);
    }

    public function saveGameRound(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);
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

    public function wifi(Request $request, string $slug): JsonResponse
    {
        return response()->json(['wifi' => $this->authorizedEvent($request, $slug)->guestWifi()]);
    }

    public function organizerContact(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        return response()->json([
            'organizer' => $this->checkIn->organizerContact($event),
        ]);
    }

    public function phonebook(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);
        $q = (string) $request->query('q', '');

        return response()->json([
            'rooms' => $this->roomSearch->search($event, $q, $this->testPivot($request, $event)),
            'contacts' => $this->checkIn->phonebookContacts($event, $q),
        ]);
    }

    public function overview(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        return response()->json($this->checkIn->overviewAttendance($event));
    }

    /** Checked-in counts per program, as in the Check-In app. */
    public function attendanceTotals(Request $request, string $slug): JsonResponse
    {
        return response()->json($this->checkIn->overview($this->authorizedEvent($request, $slug)));
    }

    public function subjectContacts(Request $request, string $slug, string $subjectType, int $subjectId): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        return response()->json(['contacts' => $this->checkIn->callContacts($event, $subjectType, $subjectId)]);
    }

    public function setSubjectStatus(Request $request, string $slug, string $subjectType, int $subjectId): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);
        $data = $request->validate(CheckInService::STATUS_RULES);
        $this->checkIn->setStatus($event, $subjectType, $subjectId, $data, 'Cockpit');

        return response()->json($this->checkIn->status($event, $subjectType, $subjectId));
    }

    public function screens(Request $request, string $slug): JsonResponse
    {
        return response()->json($this->screens->state($this->authorizedEvent($request, $slug)));
    }

    /** The app only switches; adding, naming and deleting screens is done in FLOW. */
    public function switchScreen(Request $request, string $slug, int $number): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);
        $data = $request->validate([
            'slideshow' => ['required', 'integer', EventScreenService::slideshowRule($event)],
        ]);
        $this->screens->update($event, $number, $data);

        return response()->json($this->screens->state($event));
    }

    public function stagePresentationsBootstrap(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        return response()->json($this->stagePresentations->state($event));
    }

    public function stagePresentationsSaveSelection(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        $data = $request->validate([
            'program' => ['required', 'string', 'max:50'],
            'teams' => ['present', 'array'],
            'teams.*' => ['nullable', 'integer'],
        ]);

        return response()->json(
            $this->stagePresentations->saveSelection($event, $data['program'], $data['teams'])
        );
    }

    public function stagePresentationsSetLock(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);

        $data = $request->validate([
            'program' => ['required', 'string', 'max:50'],
            'locked' => ['required', 'boolean'],
        ]);

        return response()->json(
            $this->stagePresentations->setLock($event, $data['program'], (bool) $data['locked'])
        );
    }

    public function volunteers(Request $request, string $slug): JsonResponse
    {
        return response()->json($this->volunteers->state($this->authorizedEvent($request, $slug)));
    }

    public function chooseVolunteer(Request $request, string $slug, int $match): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);
        $data = $request->validate(CockpitVolunteerService::CHOICE_RULES);

        return response()->json($this->volunteers->choose($event, $match, $data['team']));
    }

    public function publishVolunteers(Request $request, string $slug): JsonResponse
    {
        $event = $this->authorizedEvent($request, $slug);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        return response()->json($this->volunteers->publish($event, (bool) $data['enabled']));
    }

    private function eventBySlug(string $slug): Event
    {
        $event = Event::query()
            ->where('slug', $slug)
            ->where('season', SeasonService::currentSeasonId())
            ->first();

        if (! $event) {
            abort(404, 'Event not found');
        }

        return $event;
    }

    /** Signed test clock from the preview in FLOW; null means the real clock. */
    private function testPivot(Request $request, Event $event): ?Carbon
    {
        $testClock = $request->query('test_clock');
        if (! is_string($testClock) || $testClock === '' || ! CockpitService::testClockAllowed($event)) {
            return null;
        }

        return $this->cockpit->testClock($event, $testClock) ?? throw new HttpResponseException(
            response()->json(['error' => 'Die Test-Uhr ist abgelaufen. Bitte in FLOW neu einstellen.'], 422)
        );
    }

    private function authorizedEvent(Request $request, string $slug): Event
    {
        $event = $this->eventBySlug($slug);

        if (! $event->cockpit_enabled) {
            abort(423, 'Cockpit ist nicht geöffnet.');
        }

        $token = $request->header('X-Cockpit-Token');
        $eventId = $this->cockpit->eventIdFromSessionToken(is_string($token) ? $token : null);
        if ($eventId !== (int) $event->id) {
            abort(401, 'Cockpit Sitzung ungültig.');
        }

        return $event;
    }
}

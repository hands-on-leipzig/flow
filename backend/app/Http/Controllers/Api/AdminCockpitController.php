<?php

namespace App\Http\Controllers\Api;

use App\Export\Admin\AdminCockpitSpreadsheetSource;
use App\Export\Spreadsheet\SpreadsheetResponse;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\AdminCockpitService;
use App\Services\NoticeService;
use App\Services\SlideshowUsageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminCockpitController extends Controller
{
    public function __construct(
        private AdminCockpitService $cockpit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $seasonId = $this->cockpit->resolveSeasonId($request->query('season'));

        return response()->json($this->cockpit->payload($seasonId));
    }

    /** One event at a time: the dot needs slow DRAHT requests, so the page loads it after the list. */
    public function teamDot(Event $event, NoticeService $notices): JsonResponse
    {
        return response()->json(['team' => $notices->teamDot($event)]);
    }

    public function slideshow(Event $event, SlideshowUsageService $usage): JsonResponse
    {
        return response()->json(['days' => $usage->byDay($event)]);
    }

    public function prints(Event $event): JsonResponse
    {
        return response()->json(['kinds' => $this->cockpit->prints($event->id)]);
    }

    public function spreadsheet(Request $request): Response
    {
        $seasonId = $this->cockpit->resolveSeasonId($request->query('season'));
        $payload = $this->cockpit->payload($seasonId);
        $programIds = $this->positiveIds($request->query('programs'));
        // An empty value arrives as null and means that everything is switched off.
        $levels = $request->has('levels') ? $this->levels($request->query('levels')) : [1, 2, 3];
        // The page sends the team dots it has loaded; asking DRAHT for all events here would take minutes.
        $red = array_flip($this->positiveIds($request->query('teams_red')));
        $ok = array_flip($this->positiveIds($request->query('teams_ok')));
        foreach ($payload['events'] as &$event) {
            $id = $event['event_id'];
            $event['dots']['team'] = isset($red[$id]) ? true : (isset($ok[$id]) ? false : null);
        }
        unset($event);
        $programColumns = $this->cockpit->programColumns($payload['events']);
        $events = $this->cockpit->filterUpcoming(
            $payload['events'],
            $request->query('upcoming') === '1',
        );
        $events = $this->cockpit->filterPrograms($events, $programIds);
        $events = $this->cockpit->filterLevels($events, $levels);
        if ($request->has('publication')) {
            $events = $this->cockpit->filterPublication($events, $this->positiveIds($request->query('publication')));
        }
        $events = $this->cockpit->filterWithoutPlan(
            $events,
            $request->query('without_plan') === '1',
        );
        $events = $this->cockpit->filterHelferliste(
            $events,
            (string) $request->query('helferliste', 'both'),
        );
        $events = $this->cockpit->sortEvents(
            $events,
            (string) $request->query('sort', 'date'),
            (string) $request->query('dir', 'asc'),
        );

        return SpreadsheetResponse::download(
            (new AdminCockpitSpreadsheetSource($events, $programColumns))->document(),
        );
    }

    /**
     * @return list<int>
     */
    private function positiveIds(mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('intval', explode(',', $raw)),
            static fn (int $id) => $id > 0,
        ));
    }

    /**
     * @return list<int>
     */
    private function levels(mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('intval', explode(',', $raw)),
            static fn (int $level) => in_array($level, [1, 2, 3], true),
        ));
    }
}

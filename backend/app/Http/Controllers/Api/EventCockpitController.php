<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\CockpitScheduleService;
use App\Services\CockpitTimeShiftService;
use App\Support\EventDayClock;
use App\Support\FlowAccess;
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
    ) {}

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

    /** Admins may test with another time (test_time, test_day); for everyone else it is ignored. */
    private function pivot(Request $request, Event $event): Carbon
    {
        $date = $event->date ? Carbon::parse($event->date)->format('Y-m-d') : null;
        $days = max(1, (int) ($event->days ?? 1));
        $time = $request->input('test_time');

        if (is_string($time) && FlowAccess::requestIsAdmin($request)) {
            $test = EventDayClock::at($date, $days, $time, (int) $request->input('test_day', 1));
            if ($test) {
                return $test;
            }
        }

        // Off the event day the pivot drops the seconds; the clock on the page needs them.
        return EventDayClock::pivot($date, $days)->setSecond(now()->second);
    }
}

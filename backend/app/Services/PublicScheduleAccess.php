<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Publication;
use App\Models\User;
use App\Print\OverviewSheetPdf;
use App\Support\EventDayClock;
use App\Support\FlowAccess;
use App\Support\KeycloakAccessToken;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Who gets the online schedule through the public routes. Guests get it once the organiser has
 * published it; before that only accounts of the event do, so that their preview works.
 */
class PublicScheduleAccess
{
    /** "Volle Details (= Online Zeitplan)" */
    public const LEVEL = 4;

    public function __construct(private readonly OverviewSheetPdf $printJobs) {}

    public function allows(Request $request, int $eventId): bool
    {
        return Publication::levelOf($eventId) >= self::LEVEL || $this->isOrganiser($request, $eventId);
    }

    /** Displays run without a login, so on the days of the event the schedule slides always work. */
    public function allowsOnScreen(Request $request, Event $event): bool
    {
        return $this->isEventDay($event) || $this->allows($request, (int) $event->id);
    }

    /** The PDF service opens the print page without a login. Its job names the plan and expires. */
    public function isPrintJob(Request $request, int $planId): bool
    {
        $job = $request->query('print');

        return is_string($job) && $job !== ''
            && (int) ($this->printJobs->payload($job)['plan_id'] ?? 0) === $planId;
    }

    /** Public routes have no login middleware: a missing, invalid or expired token means guest. */
    public function isOrganiser(Request $request, int $eventId): bool
    {
        $claims = KeycloakAccessToken::optionalClaims($request);
        if ($claims === null || ! in_array('flow', (array) ($claims['aud'] ?? []), true)) {
            return false;
        }
        if (FlowAccess::isAdmin(FlowAccess::rolesFromJwt($claims))) {
            return true;
        }

        $subject = (string) ($claims['sub'] ?? '');
        $user = $subject === '' ? null : User::query()->where('subject', $subject)->first();

        return $user !== null && $user->hasEventAccess($eventId);
    }

    private function isEventDay(Event $event): bool
    {
        if (! $event->date) {
            return false;
        }
        $first = Carbon::parse($event->date);
        $last = $first->copy()->addDays(max(1, (int) $event->days) - 1);
        $today = now(EventDayClock::TZ)->toDateString();

        return $first->toDateString() <= $today && $today <= $last->toDateString();
    }
}

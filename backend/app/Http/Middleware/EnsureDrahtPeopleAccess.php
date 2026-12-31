<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\FlowAccess;
use App\Support\ScorGrant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the people of a DRAHT event ({drahtEventId}): names, birthdays and contacts.
 * Open for FLOW accounts of the event, and for those who see its results in SCORE,
 * because the results page there lists the coaches.
 */
class EnsureDrahtPeopleAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! FlowAccess::requestIsAdmin($request) && ! $this->allowed($request)) {
            return response()->json(['error' => 'Kein Zugriff auf diese Veranstaltung.'], 403);
        }

        return $next($request);
    }

    private function allowed(Request $request): bool
    {
        $user = $request->user();
        $drahtId = (string) $request->route('drahtEventId');
        if (! $user || ! ctype_digit($drahtId) || (int) $drahtId <= 0) {
            return false;
        }

        $eventIds = DB::table('event_program')->where('draht_id', (int) $drahtId)->distinct()->pluck('event');

        return $eventIds->contains(
            fn ($eventId) => $user->hasEventAccess((int) $eventId) || $this->seesScorResults($user, (int) $eventId)
        );
    }

    private function seesScorResults(User $user, int $eventId): bool
    {
        $viaDraht = DB::table('user_regional_partner')
            ->where('user', $user->id)
            ->where('regional_partner', DB::table('event')->where('id', $eventId)->value('regional_partner'))
            ->where('source', FlowAccess::SOURCE_DRAHT)
            ->first();
        $direct = DB::table('event_user_access')->where('user', $user->id)->where('event', $eventId)->first();

        return ScorGrant::fromRow($viaDraht)->or(ScorGrant::fromRow($direct))->seesResults();
    }
}

<?php

namespace App\Http\Middleware;

use App\Support\FlowAccess;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only accounts that belong to the event of the request pass. The keycloak
 * middleware checks the login and the app permission, not the single event.
 *
 * Usage: event.access                      the {event} of the route
 *        event.access:event,eventId        an event id in another route parameter
 *        event.access:plan,planId          the event of a plan (also: team, room, extra_block)
 *        event.access:input,event_id       an event id in the request body or query
 *
 * An unknown id is refused like a foreign one; admins pass and get the 404 of the controller.
 */
class EnsureEventAccess
{
    public function handle(Request $request, Closure $next, string $source = 'event', string $name = 'event'): Response
    {
        if (! FlowAccess::requestIsAdmin($request)) {
            $eventId = $this->eventId($request, $source, $name);
            $user = $request->user();

            if ($eventId <= 0 || ! $user || ! $user->hasEventAccess($eventId)) {
                return response()->json(['error' => 'Kein Zugriff auf diese Veranstaltung.'], 403);
            }
        }

        return $next($request);
    }

    private function eventId(Request $request, string $source, string $name): int
    {
        $id = self::id($source === 'input' ? $request->input($name) : $request->route($name));
        if ($id <= 0) {
            return 0;
        }

        return match ($source) {
            'event', 'input' => $id,
            'plan', 'team', 'room' => (int) DB::table($source)->where('id', $id)->value('event'),
            'extra_block' => (int) DB::table('extra_block')
                ->join('plan', 'plan.id', '=', 'extra_block.plan')
                ->where('extra_block.id', $id)
                ->value('plan.event'),
            default => throw new \InvalidArgumentException("Unknown event.access source: {$source}"),
        };
    }

    /** Digits only: anything else must not be read as a different id here than in the controller. */
    private static function id(mixed $value): int
    {
        if ($value instanceof Model) {
            $value = $value->getKey();
        }

        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }
}

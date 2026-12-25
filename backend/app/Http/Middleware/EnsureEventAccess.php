<?php

namespace App\Http\Middleware;

use App\Models\Event;
use App\Support\FlowAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only accounts that belong to the {event} of the route pass. The keycloak
 * middleware checks the login and the app permission, not the single event.
 */
class EnsureEventAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $param = $request->route('event');
        $eventId = $param instanceof Event ? (int) $param->id : (int) $param;
        $user = $request->user();

        $allowed = $eventId > 0
            && (FlowAccess::requestIsAdmin($request) || ($user && $user->hasEventAccess($eventId)));

        if (! $allowed) {
            return response()->json(['error' => 'Kein Zugriff auf diese Veranstaltung.'], 403);
        }

        return $next($request);
    }
}

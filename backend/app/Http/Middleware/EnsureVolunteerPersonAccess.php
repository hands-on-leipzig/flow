<?php

namespace App\Http\Middleware;

use App\Models\VolunteerPerson;
use App\Support\FlowAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only accounts pass that belong to the regional partner of the {volunteer} of the route.
 * People are shared by all events of a regional partner, so there is no {event} to check.
 */
class EnsureVolunteerPersonAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $person = $request->route('volunteer');
        $user = $request->user();

        $allowed = $person instanceof VolunteerPerson
            && (FlowAccess::requestIsAdmin($request)
                || ($user && $user->hasRegionalPartnerAccess((int) $person->regional_partner)));

        if (! $allowed) {
            return response()->json(['error' => 'Kein Zugriff auf diese Person.'], 403);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Support\FlowAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Admin check for routes outside api/admin, which KeycloakJwtMiddleware does not restrict. */
class EnsureFlowAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! FlowAccess::requestIsAdmin($request)) {
            return response()->json(['error' => 'Forbidden - admin role required'], 403);
        }

        return $next($request);
    }
}

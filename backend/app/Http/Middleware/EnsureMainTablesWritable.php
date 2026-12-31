<?php

namespace App\Http\Middleware;

use App\Support\MainTables;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** For routes that write to m-tables: refuses on Test and Production. */
class EnsureMainTablesWritable
{
    public function handle(Request $request, Closure $next): Response
    {
        if (MainTables::isReadOnly($request)) {
            return response()->json(['error' => 'm-Tabellen lassen sich nur auf Dev ändern.'], 403);
        }

        return $next($request);
    }
}

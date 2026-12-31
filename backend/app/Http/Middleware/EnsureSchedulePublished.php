<?php

namespace App\Http\Middleware;

use App\Services\PublicScheduleAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * For public routes that return the schedule, see PublicScheduleAccess.
 *
 * Usage: schedule.published:plan,planId         a plan id in the route
 *        schedule.published:plan,planId,print   also open to the PDF service while it prints this plan
 *        schedule.published:event,eventId       an event id in the route
 */
class EnsureSchedulePublished
{
    public function __construct(private readonly PublicScheduleAccess $access) {}

    public function handle(Request $request, Closure $next, string $source, string $name, string $print = ''): Response
    {
        // Digits only: anything else must not be read as a different id here than in the controller.
        $raw = (string) $request->route($name);
        $id = ctype_digit($raw) ? (int) $raw : 0;
        $eventId = $source === 'plan' ? (int) DB::table('plan')->where('id', $id)->value('event') : $id;
        abort_if($eventId <= 0, 404, 'Plan not found');

        $printing = $print === 'print' && $source === 'plan' && $this->access->isPrintJob($request, $id);
        if (! $printing && ! $this->access->allows($request, $eventId)) {
            return response()->json([
                'error' => 'Der Online-Zeitplan ist noch nicht veröffentlicht.',
                'code' => 'not_published',
            ], 403);
        }

        return $next($request);
    }
}

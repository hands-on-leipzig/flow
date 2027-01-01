<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CalendarFeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CalendarFeedController extends Controller
{
    public function __construct(private readonly CalendarFeedService $calendar) {}

    /** Public subscription. Without a key: all events. */
    public function ics(Request $request, string $key = CalendarFeedService::ALL): Response
    {
        $feed = $this->calendar->findFeed($key);
        if ($feed === null) {
            return new Response('', 404);
        }

        $body = $this->calendar->body($feed);
        $response = new Response($body, 200, ['Content-Type' => 'text/calendar; charset=utf-8']);
        // No Last-Modified: it would hide that an event was deleted.
        $response->setEtag(sha1($body));
        $response->isNotModified($request);

        return $response;
    }

    public function feeds(Request $request): JsonResponse
    {
        return response()->json($this->calendar->listFeeds($this->baseUrl($request)));
    }

    private function baseUrl(Request $request): string
    {
        return CalendarFeedService::subscriptionBase($request->getSchemeAndHttpHost());
    }
}

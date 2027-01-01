<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CalendarFeedService;
use App\Services\CalendarUsageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CalendarFeedController extends Controller
{
    public function __construct(
        private readonly CalendarFeedService $calendar,
        private readonly CalendarUsageService $usage,
    ) {}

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

        // Counted after the response is sent, so nobody waits for it.
        $token = $request->query('abo');
        $agent = $request->userAgent();
        app()->terminating(fn () => $this->usage->record($feed['key'], is_string($token) ? $token : null, $agent));

        return $response;
    }

    public function feeds(Request $request): JsonResponse
    {
        return response()->json($this->calendar->listFeeds($this->baseUrl($request)));
    }

    /** A link of its own for a new subscription. Who asked for it is not stored. */
    public function subscribe(Request $request, string $key): JsonResponse
    {
        $feed = $this->calendar->findFeed($key, $this->baseUrl($request));
        if ($feed === null) {
            return response()->json(['error' => 'Unbekannter Kalender'], 404);
        }

        return response()->json(['url' => $feed['url'].'?abo='.$this->usage->createToken($feed['key'])]);
    }

    /** Admin: all feeds with their numbers, and every entry once. */
    public function overview(Request $request): JsonResponse
    {
        $numbers = $this->usage->numbers();
        $feeds = array_map(fn (array $feed): array => $feed + [
            'event_ids' => array_column($this->calendar->entriesFor($feed), 'event_id'),
            'usage' => $numbers[$feed['key']] ?? null,
        ], $this->calendar->listFeeds($this->baseUrl($request)));

        return response()->json(['feeds' => $feeds, 'entries' => $this->calendar->entries()]);
    }

    private function baseUrl(Request $request): string
    {
        return CalendarFeedService::subscriptionBase($request->getSchemeAndHttpHost());
    }
}

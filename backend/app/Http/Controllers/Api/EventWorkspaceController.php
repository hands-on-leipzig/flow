<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\EventWorkspaceEnsureService;
use Illuminate\Http\JsonResponse;

class EventWorkspaceController extends Controller
{
    public function __construct(
        private EventWorkspaceEnsureService $ensure,
    ) {}

    public function ensure(Event $event): JsonResponse
    {
        $result = $this->ensure->ensure((int) $event->id);

        return response()->json($result);
    }
}

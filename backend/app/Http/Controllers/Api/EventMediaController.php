<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\EventMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventMediaController extends Controller
{
    public function __construct(private readonly EventMediaService $media) {}

    public function index(Event $event): JsonResponse
    {
        return response()->json($this->media->forEvent($event));
    }

    /** The browser has already scaled the photo down and dropped its metadata. */
    public function store(Request $request, Event $event): JsonResponse
    {
        $request->validate(['file' => ['required', 'image', 'mimes:jpg,png', 'max:2048']]);

        return response()->json([...$this->media->add($event, $request->file('file'))->toArray(), 'slides' => []], 201);
    }

    public function destroy(Event $event, int $media): JsonResponse
    {
        $this->media->remove($event, $media);

        return $this->index($event);
    }
}

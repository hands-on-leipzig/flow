<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\EventScreenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventScreenController extends Controller
{
    public function __construct(private readonly EventScreenService $screens) {}

    public function index(Event $event): JsonResponse
    {
        return response()->json($this->screens->state($event));
    }

    public function store(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:60']]);
        $this->screens->add($event, $data['name'] ?? null);

        return $this->index($event);
    }

    public function sort(Request $request, Event $event): JsonResponse
    {
        $data = $request->validate(['numbers' => ['required', 'array'], 'numbers.*' => ['integer']]);
        $this->screens->sort($event, array_values($data['numbers']));

        return $this->index($event);
    }

    public function update(Request $request, Event $event, int $number): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60'],
            'slideshow' => ['sometimes', 'required', 'integer', EventScreenService::slideshowRule($event)],
            'livestream' => ['sometimes', 'required', 'boolean'],
        ]);
        $this->screens->update($event, $number, $data);

        return $this->index($event);
    }

    public function destroy(Event $event, int $number): JsonResponse
    {
        $this->screens->remove($event, $number);

        return $this->index($event);
    }

    /** Public: the slideshow this screen shows, with its active slides. */
    public function show(Event $event, int $number): JsonResponse
    {
        return response()->json([
            'slideshow' => $this->screens->shown($event, $number),
            'livestream' => $this->screens->isLivestream($event, $number),
        ]);
    }

    /** Public and polled by every display, so it only says what to show in which version. */
    public function state(Event $event, int $number): JsonResponse
    {
        $slideshow = $this->screens->shown($event, $number);

        return response()->json([
            'slideshow_id' => $slideshow?->id,
            'version' => $slideshow?->version,
            'livestream' => $this->screens->isLivestream($event, $number),
        ]);
    }
}

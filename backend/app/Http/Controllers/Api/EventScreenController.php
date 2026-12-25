<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\SlideShow;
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

    public function store(Event $event): JsonResponse
    {
        $this->screens->add($event);

        return $this->index($event);
    }

    public function update(Request $request, Event $event, int $number): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60'],
            'slideshow' => ['sometimes', 'required', 'integer', EventScreenService::slideshowRule($event)],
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
        $id = $this->screens->slideshowId($event, $number);

        return response()->json([
            'slideshow' => $id === null ? null : SlideShow::query()
                ->with(['slides' => fn ($query) => $query->where('active', true)])
                ->find($id),
        ]);
    }

    /** Public and polled by every display, so it only says which slideshow to show. */
    public function state(Event $event, int $number): JsonResponse
    {
        return response()->json(['slideshow_id' => $this->screens->slideshowId($event, $number)]);
    }
}

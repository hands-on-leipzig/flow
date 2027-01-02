<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Slide;
use App\Models\SlideShow;
use App\Services\PublicScheduleAccess;
use App\Services\SlideFrameService;
use App\Services\SlideGeneratorService;
use App\Services\SlideHostService;
use App\Services\SlideLiveContentService;
use App\Services\SlideWifiService;
use App\Services\WebsiteEmbedService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;


class CarouselController extends Controller
{

    public function __construct(
        private readonly SlideGeneratorService $slideGeneratorService,
        private readonly SlideLiveContentService $liveContent,
        private readonly SlideHostService $host,
    )
    {
    }

    // Public Endpoint
    public function getPublicSlideshowForEvent($event)
    {
        // TODO slideshow selection logic
        // only active slides
        $slideshows = SlideShow::where('event', $event->id)
            ->with(['slides' => function ($query) {
                $query->where('active', true);
            }])
            ->get();
        $this->liveContent->refresh($event, $slideshows->flatMap->slides);

        return response()->json($slideshows);
    }

    /** Public: background and logos that all slides of the event share. */
    public function getFrame(Event $event, SlideFrameService $frame)
    {
        return response()->json($frame->forEvent($event));
    }

    /** Public: null unless a slide of the event shows the WLAN; a hidden one counts for organisers only. */
    public function getWifi(Request $request, Event $event, SlideWifiService $wifi, PublicScheduleAccess $access)
    {
        return response()->json([
            'wifi' => $wifi->forEvent($event) ?? ($access->isOrganiser($request, (int) $event->id) ? $wifi->forEvent($event, true) : null),
        ]);
    }

    private function hasEventAccess($eventId): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }

        return $user->hasEventAccess((int) $eventId);
    }

    private function hasEventAccessOrThrow($eventId): void
    {
        if (!$this->hasEventAccess($eventId)) {
            abort(response()->json(['error' => 'unauthorized'], 403));
        }
    }

    // Authenticated Endpoint, includes hidden slides:
    public function getAllSlideshows($event)
    {
        $this->hasEventAccessOrThrow($event->id);

        $slideshows = SlideShow::where('event', $event->id)
            ->sorted()
            ->with('slides')
            ->get();
        $this->liveContent->refresh($event, $slideshows->flatMap->slides);

        return response()->json($slideshows);
    }

    public function getSlide($slide)
    {
        $res = Slide::with('slideshow')
            ->findOrFail($slide);

        $this->hasEventAccessOrThrow($res->slideshow->event);
        $this->liveContent->refresh(Event::findOrFail($res->slideshow->event), [$res]);

        return response()->json($res);
    }

    /** Whether a website can be shown on a slide; the browser itself does not say why it stays empty. */
    public function checkWebsite(Request $request, WebsiteEmbedService $websites)
    {
        $url = $request->validate(['url' => 'required|string|max:2000'])['url'];

        return response()->json(['status' => $websites->check($url)]);
    }

    public function updateSlide(Request $request, $slide)
    {
        $data = $this->onlySlide($request, false);

        $slideModel = Slide::findOrFail($slide);

        $this->hasEventAccessOrThrow($slideModel->slideshow->event);

        $slideModel->update($data);
        // A slide can have the small QR code although its slideshow has none.
        $content = is_string($data['content'] ?? null) ? json_decode($data['content'], true) : $data['content'] ?? null;
        if (($content['showQrCode'] ?? null) === 'on') {
            $this->slideGeneratorService->ensureQrCode($slideModel->slideshow->event);
        }

        return response()->json(['success' => true]);
    }

    public function updateSlideshowOrder($slideshowId, Request $request)
    {
        $slideIds = $request->input('slide_ids');
        if (!is_array($slideIds) || empty($slideIds)) {
            return response()->json(['error' => 'slide_ids array required'], 400);
        }

        $slideshow = SlideShow::findOrFail($slideshowId);
        if (!$slideshow) {
            return response()->json(['error' => 'Slideshow not found for event'], 404);
        }

        $this->hasEventAccessOrThrow($slideshow->event);

        foreach ($slideIds as $order => $slideId) {
            Slide::where('id', $slideId)
                ->whereBelongsTo($slideshow)
                ->update(['order' => $order]);
        }

        return response()->json(['success' => true]);
    }

    public function updateSlideshow(Request $request, $slideshowId)
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'transition_time' => 'sometimes|required|integer|min:1',
            'show_season_logo' => 'sometimes|required|boolean',
            'show_event_logos' => 'sometimes|required|boolean',
            'show_qr_code' => 'sometimes|required|boolean',
        ]);

        $slideshow = SlideShow::findOrFail($slideshowId);

        $this->hasEventAccessOrThrow($slideshow->event);

        $slideshow->update($data);
        if ($data['show_qr_code'] ?? false) {
            $this->slideGeneratorService->ensureQrCode($slideshow->event);
        }

        return response()->json(['success' => true]);
    }

    /** The order of the slideshows in all lists; what a screen shows does not depend on it. */
    public function sortSlideshows(Request $request, Event $event)
    {
        $this->hasEventAccessOrThrow($event->id);

        $ids = $request->validate(['slideshow_ids' => 'required|array', 'slideshow_ids.*' => 'integer'])['slideshow_ids'];
        foreach (array_values($ids) as $position => $id) {
            SlideShow::where('event', $event->id)->where('id', $id)->update(['position' => $position]);
        }

        return response()->json(['success' => true]);
    }

    public function deleteSlideshow($slideshowId)
    {
        $slideshow = SlideShow::findOrFail($slideshowId);
        $this->hasEventAccessOrThrow($slideshow->event);

        $slideshow->slides()->delete();
        $slideshow->delete();

        // Every screen shows something, so the last one is replaced at once.
        $event = Event::findOrFail($slideshow->event);
        $replacement = SlideShow::where('event', $event->id)->exists() ? null : $this->createStandardSlideshow($event);

        return response()->json(['success' => true, 'created' => $replacement]);
    }

    public function deleteSlide(Request $request, $slideId)
    {
        $slide = Slide::find($slideId);
        if (!$slide) {
            return response()->json(['error' => 'Slide nicht gefunden'], 404);
        }

        $this->hasEventAccessOrThrow($slide->slideshow->event);

        $slide->delete();

        return response()->json(['success' => true]);
    }

    public function addSlide(Request $request, $slideshowId)
    {
        $slideshow = SlideShow::findOrFail($slideshowId);
        $this->hasEventAccessOrThrow($slideshow->event);

        $data = $this->onlySlide($request, true);

        $data = $this->setDefaultValuesForNewSlide($data);
        $data['slideshow_id'] = $slideshowId;

        // TODO Input-Validierung (Type korrekt, etc.)

        if (in_array($data['type'], ['QrPlanSlideContent', SlideWifiService::SLIDE_TYPE], true)) {
            $this->slideGeneratorService->ensureQrCode($slideshow->event);
        }

        $event = Event::findOrFail($slideshow->event);
        if ($data['type'] === SlideHostService::SLIDE_TYPE) {
            $content = json_decode($data['content'], true);
            if (trim((string) ($content['name'] ?? '')) === '') {
                $data['content'] = json_encode([...$content, 'name' => $this->host->suggestedName($event)]);
            }
        }

        $slide = Slide::create($data);
        $this->placeAt($slideshow, $slide, $request->integer('order', PHP_INT_MAX));
        $this->liveContent->refresh($event, [$slide]);

        return response()->json(['success' => true, 'slide' => $slide]);
    }

    /** A copy with everything that was set on the slide, in this or another slideshow of the same event. */
    public function copySlide(Request $request, Slide $slide)
    {
        $eventId = $slide->slideshow->event;
        $this->hasEventAccessOrThrow($eventId);

        $data = $request->validate(['slideshow_id' => 'required|integer', 'order' => 'required|integer|min:0']);
        $target = SlideShow::where('event', $eventId)->findOrFail($data['slideshow_id']);

        $copy = $slide->replicate()->fill(['slideshow_id' => $target->id]);
        $copy->save();
        $this->placeAt($target, $copy, $data['order']);
        $this->liveContent->refresh(Event::findOrFail($eventId), [$copy]);

        return response()->json(['success' => true, 'slide' => $copy]);
    }

    /** Puts a slide before the one that has this place so far, counted from 0. */
    private function placeAt(SlideShow $slideshow, Slide $slide, int $place): void
    {
        $ids = $slideshow->slides()->where('id', '!=', $slide->id)->pluck('id')->all();
        array_splice($ids, max(0, min($place, count($ids))), 0, [$slide->id]);
        foreach ($ids as $order => $id) {
            Slide::where('id', $id)->where('order', '!=', $order)->update(['order' => $order]);
        }
        $slide->order = array_search($slide->id, $ids, true);
        $slide->syncOriginalAttribute('order');
    }

    private function onlySlide(Request $request, bool $allowOrder)
    {
        $fields = [
            'name',
            'type',
            'content',
            'active',
            'transition_time'
        ];

        if ($allowOrder) {
            $fields[] = 'order';
        }

        return $request->only($fields);
    }

    private function setDefaultValuesForNewSlide($slide)
    {
        $providedContent = $slide['content'] ?? null;
        if ($providedContent) {
            $providedContent = json_decode($providedContent, true);
        } else {
            $providedContent = [];
        }

        $type = $slide['type'];
        if ($type == "PublicPlanUpcomingSlideContent") {
            $slide['name'] = "Zeitplan - Jetzt und gleich";
        } else if ($type == "PublicPlanNextEventSlideContent") {
            $slide['name'] = "Zeitplan - Nächstes Event";
        } else if ($type === 'RobotGameSlideContent') {
            $slide['name'] = 'Robot-Game-Ergebnisse';
        } else if ($type === 'FutureGameSlideContent') {
            $slide['name'] = 'Spiel-Ergebnisse';
        } else if ($type === 'UrlSlideContent') {
            $slide['name'] = 'Externer Inhalt';
        } else if ($type === 'FabricSlideContent') {
            $slide['name'] = 'Eigener Inhalt';
        } else if ($type === 'TeamsMapSlideContent') {
            $slide['name'] = 'Karte aller Teams';
        } else if ($type === 'TeamsTableSlideContent') {
            $slide['name'] = 'Alle Teams';
        } else if ($type === 'WelcomeSlideContent') {
            $slide['name'] = 'Herzlich willkommen';
        } else if ($type === 'TeamNumbersSlideContent') {
            $slide['name'] = 'Teams in Zahlen';
        } else if ($type === 'QrPlanSlideContent') {
            $slide['name'] = 'QR-Code zum Online-Zeitplan';
        } else if ($type === SlideWifiService::SLIDE_TYPE) {
            $slide['name'] = 'QR-Codes für WLAN und Online-Zeitplan';
        } else if ($type === 'SurveyTeamsSlideContent') {
            $slide['name'] = 'Umfrage für Teams';
        } else if ($type === 'SurveyCoachesSlideContent') {
            $slide['name'] = 'Umfrage für Coaches';
        } else if ($type === SlideLiveContentService::PHOTOS_TYPE) {
            $slide['name'] = 'Fotos';
        } else if ($type === SlideLiveContentService::PARTNERS_TYPE) {
            $slide['name'] = 'Unsere Partner';
        } else if ($type === SlideLiveContentService::SEASON_TYPE) {
            $slide['name'] = 'Die Saison';
        } else if ($type === SlideHostService::SLIDE_TYPE) {
            $slide['name'] = 'Euer Gastgeber';
        } else if ($type === 'AboutHotSlideContent') {
            $slide['name'] = 'Über HANDS on TECHNOLOGY';
        }

        if (!array_key_exists('background', $providedContent)) {
            $providedContent['background'] = $this->slideGeneratorService->generateDefaultBackground();
        }

        $slide['content'] = json_encode($providedContent);
        return $slide;
    }

    public function generateSlideshow(Request $request, $event)
    {
        $eventId = $event->id;

        $this->hasEventAccessOrThrow($eventId);

        // The caller adds the slides itself.
        if ($request->boolean('empty')) {
            $slideshow = SlideShow::create([
                'event' => $eventId,
                'name' => $this->slideshowNameFromRequest($request),
                'transition_time' => 10,
            ]);
            return response()->json(['success' => true, 'slideshow' => $slideshow->refresh()->setRelation('slides', collect())]);
        }

        $planId = $request->input('planId');
        if (!$planId || !is_numeric($planId)) {
            return response()->json(['error' => 'plan id required'], 400);
        }

        $slideshow = $this->createWithStandardSlides($eventId, ['name' => $this->slideshowNameFromRequest($request)]);

        return response()->json(['success' => true, 'slideshow' => $slideshow]);
    }

    /**
     * The slideshow for the day of the event. Created if there is none, for example after it was deleted;
     * one that exists stays as the organiser changed it. An event that is over does not get one anymore.
     */
    public function ensureStandardSlideshow(Event $event)
    {
        $this->hasEventAccessOrThrow($event->id);

        $existing = fn () => SlideShow::where('event', $event->id)->where('standard', true)->with('slides')->first();
        if ($slideshow = $existing()) {
            $this->liveContent->refresh($event, $slideshow->slides);

            return response()->json(['created' => false, 'slideshow' => $slideshow]);
        }

        $slideshow = $this->createStandardSlideshow($event);

        return response()->json(['created' => $slideshow !== null, 'slideshow' => $slideshow ?? $existing()]);
    }

    /** Null if the event is over, or if another request created it at the same moment. */
    private function createStandardSlideshow(Event $event): ?SlideShow
    {
        if ($event->isOver()) {
            return null;
        }

        try {
            return $this->createWithStandardSlides($event->id, ['name' => 'Veranstaltungstag', 'standard' => true]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function createWithStandardSlides(int $eventId, array $attributes): SlideShow
    {
        return DB::transaction(function () use ($eventId, $attributes) {
            $slideshow = SlideShow::create(['event' => $eventId, 'transition_time' => 10, ...$attributes]);
            $slides = $this->slideGeneratorService->generateStandardSlides($eventId, $slideshow->id);
            $this->liveContent->refresh(Event::findOrFail($eventId), $slides);

            // With the defaults of the database.
            return $slideshow->refresh()->setRelation('slides', collect($slides));
        });
    }

    private function slideshowNameFromRequest(Request $request): string
    {
        $name = trim((string) $request->input('name', ''));
        return $name !== '' ? $name : 'Standard-Slideshow';
    }
}

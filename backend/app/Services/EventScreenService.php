<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventScreen;
use App\Models\Slide;
use App\Models\SlideShow;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Which slideshow runs on which screen.
 *
 * An event always has a screen: without any row it is screen 1. The link /carousel/{event} belongs to screen 1.
 * A screen without a choice, or one that was deleted while a display still shows it, falls back to the
 * standard slideshow of the event, or to the oldest one if there is none. The order in the lists does not matter for that.
 */
class EventScreenService
{
    public function __construct(private readonly SlideLiveContentService $liveContent) {}

    public const FIRST = 1;

    /** Screens and the slideshows to choose from. */
    public function state(Event $event): array
    {
        return [
            'screens' => $this->screens($event),
            'slideshows' => SlideShow::query()->where('event', $event->id)->sorted()->get(['id', 'name']),
        ];
    }

    /** Rule for a slideshow of this event. */
    public static function slideshowRule(Event $event): Exists
    {
        return Rule::exists('slideshow', 'id')->where('event', $event->id);
    }

    /** @return list<array{number: int, name: string, slideshow_id: int|null, livestream: bool}> */
    public function screens(Event $event): array
    {
        $rows = EventScreen::query()->where('event', $event->id)->orderBy('position')->orderByDesc('number')->get();
        if ($rows->isEmpty()) {
            $rows->push($this->make($event, self::FIRST));
        }
        $default = $this->defaultSlideshowId($event);

        return $rows->map(fn (EventScreen $row) => [
            'number' => $row->number,
            'name' => $row->name,
            'slideshow_id' => $row->slideshow ?? $default,
            'livestream' => (bool) $row->livestream,
        ])->values()->all();
    }

    /** For a live stream the slides have no background and no logos of the event. */
    public function isLivestream(Event $event, int $number): bool
    {
        return EventScreen::query()->where('event', $event->id)->where('number', $number)->where('livestream', true)->exists();
    }

    public function slideshowId(Event $event, int $number): ?int
    {
        $chosen = EventScreen::query()->where('event', $event->id)->where('number', $number)->value('slideshow');

        return $chosen !== null ? (int) $chosen : $this->defaultSlideshowId($event);
    }

    /**
     * What a screen shows: the slideshow with its active slides and a version.
     * The version changes with everything a display has to load again, so not with names.
     */
    public function shown(Event $event, int $number): ?SlideShow
    {
        $id = $this->slideshowId($event, $number);
        $slideshow = $id === null ? null : SlideShow::query()
            ->with(['slides' => fn ($query) => $query->where('active', true)])
            ->find($id);
        $this->liveContent->refresh($event, $slideshow?->slides ?? []);

        return $slideshow?->setAttribute('version', md5((string) json_encode([
            $slideshow->only(['transition_time', 'show_season_logo', 'show_event_logos', 'show_qr_code']),
            $slideshow->slides->map(fn (Slide $slide) => [$slide->id, $slide->type, $slide->content, $slide->transition_time]),
        ])));
    }

    public function add(Event $event, ?string $name = null): void
    {
        $last = (int) EventScreen::query()->where('event', $event->id)->max('number');
        if ($last === 0) {
            $this->make($event, self::FIRST)->save();
        }
        $this->make($event, max($last, self::FIRST) + 1)->fill($name === null ? [] : ['name' => $name])->save();
    }

    /** @param list<int> $numbers */
    public function sort(Event $event, array $numbers): void
    {
        foreach ($numbers as $position => $number) {
            EventScreen::query()->where('event', $event->id)->where('number', $number)->update(['position' => $position]);
        }
    }

    /** @param array{name?: string, slideshow?: int, livestream?: bool} $changes */
    public function update(Event $event, int $number, array $changes): void
    {
        $screen = EventScreen::query()->where('event', $event->id)->where('number', $number)->first();
        if (! $screen) {
            $isOnly = $number === self::FIRST && EventScreen::query()->where('event', $event->id)->doesntExist();
            abort_unless($isOnly, 404, 'Screen not found');
            $screen = $this->make($event, $number);
        }
        $screen->fill($changes)->save();
    }

    public function remove(Event $event, int $number): void
    {
        EventScreen::query()->where('event', $event->id)->where('number', $number)->delete();
    }

    private function make(Event $event, int $number): EventScreen
    {
        return new EventScreen(['event' => $event->id, 'number' => $number, 'name' => 'Bildschirm '.$number]);
    }

    private function defaultSlideshowId(Event $event): ?int
    {
        $id = SlideShow::query()->where('event', $event->id)->orderByDesc('standard')->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }
}

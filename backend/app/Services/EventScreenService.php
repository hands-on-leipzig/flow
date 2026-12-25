<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventScreen;
use App\Models\SlideShow;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Which slideshow runs on which screen.
 *
 * Screen 1 always exists and has the link /carousel/{event}. A screen without a choice, or one that
 * was deleted while a display still shows it, falls back to the first slideshow of the event.
 */
class EventScreenService
{
    public const FIRST = 1;

    /** Screens and the slideshows to choose from. */
    public function state(Event $event): array
    {
        return [
            'screens' => $this->screens($event),
            'slideshows' => SlideShow::query()->where('event', $event->id)->orderBy('id')->get(['id', 'name']),
        ];
    }

    /** Rule for a slideshow of this event. */
    public static function slideshowRule(Event $event): Exists
    {
        return Rule::exists('slideshow', 'id')->where('event', $event->id);
    }

    /** @return list<array{number: int, name: string, slideshow_id: int|null}> */
    public function screens(Event $event): array
    {
        $rows = EventScreen::query()->where('event', $event->id)->orderBy('number')->get();
        if ($rows->first()?->number !== self::FIRST) {
            $rows->prepend($this->make($event, self::FIRST));
        }
        $default = $this->defaultSlideshowId($event);

        return $rows->map(fn (EventScreen $row) => [
            'number' => $row->number,
            'name' => $row->name,
            'slideshow_id' => $row->slideshow ?? $default,
        ])->values()->all();
    }

    public function slideshowId(Event $event, int $number): ?int
    {
        $chosen = EventScreen::query()->where('event', $event->id)->where('number', $number)->value('slideshow');

        return $chosen !== null ? (int) $chosen : $this->defaultSlideshowId($event);
    }

    public function add(Event $event): void
    {
        $last = (int) EventScreen::query()->where('event', $event->id)->max('number');
        $this->make($event, max($last, self::FIRST) + 1)->save();
    }

    /** @param array{name?: string, slideshow?: int} $changes */
    public function update(Event $event, int $number, array $changes): void
    {
        $screen = EventScreen::query()->where('event', $event->id)->where('number', $number)->first();
        if (! $screen) {
            abort_unless($number === self::FIRST, 404, 'Screen not found');
            $screen = $this->make($event, $number);
        }
        $screen->fill($changes)->save();
    }

    public function remove(Event $event, int $number): void
    {
        abort_if($number === self::FIRST, 422, 'Screen 1 cannot be deleted');
        EventScreen::query()->where('event', $event->id)->where('number', $number)->delete();
    }

    private function make(Event $event, int $number): EventScreen
    {
        return new EventScreen(['event' => $event->id, 'number' => $number, 'name' => 'Bildschirm '.$number]);
    }

    private function defaultSlideshowId(Event $event): ?int
    {
        $id = SlideShow::query()->where('event', $event->id)->min('id');

        return $id !== null ? (int) $id : null;
    }
}

<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventMedia;
use App\Models\Slide;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Photos for the slides of an event. */
class EventMediaService
{
    private const DISK = 'public';

    /** Newest first, each with the names of the slides that show it. */
    public function forEvent(Event $event): Collection
    {
        $slides = Slide::query()
            ->whereHas('slideshow', fn ($query) => $query->where('event', $event->id))
            ->orderBy('order')
            ->get(['id', 'name', 'type', 'content']);

        return EventMedia::query()->where('event', $event->id)->orderByDesc('id')->get()
            ->map(fn (EventMedia $media) => [
                ...$media->toArray(),
                // File names are random, so finding the name in the slide is enough.
                'slides' => $slides->filter(fn (Slide $slide) => str_contains((string) $slide->content, basename($media->path))
                    || SlideLiveContentService::showsPhoto($slide, $media->id))
                    ->pluck('name')->values()->all(),
            ]);
    }

    public function add(Event $event, UploadedFile $file): EventMedia
    {
        $title = Str::limit(trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)), 120, '');

        return EventMedia::create([
            'event' => $event->id,
            'title' => $title !== '' ? $title : 'Foto',
            'path' => $file->store('media/'.$event->id, self::DISK),
        ]);
    }

    public function remove(Event $event, int $id): void
    {
        $media = EventMedia::query()->where('event', $event->id)->findOrFail($id);
        $media->delete();
        Storage::disk(self::DISK)->delete($media->path);
    }
}

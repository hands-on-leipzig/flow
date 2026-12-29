<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventMedia;
use App\Models\Slide;

/**
 * What slides show changes without anybody editing them. Whenever slides are read, they get:
 * - the current QR codes of the event, where the editor placed one and marked it with "flowQr"
 * - the photos of the event, on slides for photos
 *
 * It is part of the content, so displays notice a change by the version of their slideshow.
 */
class SlideLiveContentService
{
    public const PHOTOS_TYPE = 'PhotosSlideContent';

    private const MARK = 'flowQr';

    /** @param iterable<Slide> $slides slides of this event; changed in memory only */
    public function refresh(Event $event, iterable $slides): void
    {
        $codes = ['plan' => $event->qrcode, 'wifi' => $event->wifi_qrcode];

        foreach ($slides as $slide) {
            if ($slide->type === self::PHOTOS_TYPE) {
                $this->setPhotos($event, $slide);
            }
            if (! str_contains((string) $slide->content, self::MARK)) {
                continue;
            }
            // Objects, not arrays: an empty {} must not come back as [].
            $content = json_decode($slide->content);
            $background = $content->background ?? null;
            $asText = is_string($background);
            $elements = $asText ? json_decode($background) : $background;
            if (! is_array($elements->objects ?? null)) {
                continue;
            }

            $this->setCodes($elements->objects, $codes);
            $content->background = $asText ? json_encode($elements) : $elements;
            $slide->content = json_encode($content);
        }
    }

    /** Whether a slide for photos shows this one: without a selection it shows all of the event. */
    public static function showsPhoto(Slide $slide, int $id): bool
    {
        $chosen = json_decode((string) $slide->content)->photoIds ?? null;

        return $slide->type === self::PHOTOS_TYPE && (! is_array($chosen) || in_array($id, $chosen, true));
    }

    private function setPhotos(Event $event, Slide $slide): void
    {
        $content = json_decode((string) $slide->content) ?? (object) [];
        $content->photos = EventMedia::query()->where('event', $event->id)->orderByDesc('id')->get()
            ->filter(fn (EventMedia $media) => self::showsPhoto($slide, $media->id))
            ->map(fn (EventMedia $media) => ['id' => $media->id, 'url' => $media->url])
            ->values();
        $slide->content = json_encode($content);
    }

    /** @param list<object> $objects */
    private function setCodes(array $objects, array $codes): void
    {
        foreach ($objects as $object) {
            if (is_array($object->objects ?? null)) {
                $this->setCodes($object->objects, $codes);
            }
            $code = $codes[$object->{self::MARK} ?? ''] ?? null;
            if (! empty($code)) {
                $this->setCode($object, $code);
            }
        }
    }

    /** Keeps the size on the slide if the new image has other dimensions. */
    private function setCode(object $object, string $code): void
    {
        $object->src = 'data:image/png;base64,'.$code;

        $size = @getimagesizefromstring((string) base64_decode($code));
        foreach (['width' => 'scaleX', 'height' => 'scaleY'] as $side => $scale) {
            $pixels = $size ? $size[$side === 'width' ? 0 : 1] : 0;
            if ($pixels && ! empty($object->$side) && $object->$side != $pixels) {
                $object->$scale = ($object->$scale ?? 1) * $object->$side / $pixels;
                $object->$side = $pixels;
            }
        }
    }
}

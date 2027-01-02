<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventMedia;
use App\Models\Slide;

/**
 * What slides show changes without anybody editing them. Whenever slides are read, they get:
 * - the current QR codes of the event, where the editor placed one and marked it with "flowQr"
 * - the photos of the event, on slides for photos
 * - the logos of the event, on slides for the partners, except those switched off there
 * - logo, photo and QR code of the host, on slides about the host
 * - the name of its season, on slides about the season
 *
 * It is part of the content, so displays notice a change by the version of their slideshow.
 */
class SlideLiveContentService
{
    public const PHOTOS_TYPE = 'PhotosSlideContent';

    public const PARTNERS_TYPE = 'PartnersSlideContent';

    public const SEASON_TYPE = 'SeasonSlideContent';

    private const MARK = 'flowQr';

    public function __construct(private readonly SlideFrameService $frame, private readonly SlideHostService $host) {}

    /** @param iterable<Slide> $slides slides of this event; changed in memory only */
    public function refresh(Event $event, iterable $slides): void
    {
        $codes = ['plan' => $event->qrcode, 'wifi' => $event->wifi_qrcode];

        foreach ($slides as $slide) {
            if ($slide->type === self::PHOTOS_TYPE) {
                $this->add($slide, 'photos', $this->photos($event, $slide));
            } elseif ($slide->type === self::PARTNERS_TYPE) {
                $hidden = json_decode((string) $slide->content)->hiddenLogos ?? [];
                $this->add($slide, 'logos', $this->frame->logos($event, is_array($hidden) ? $hidden : []));
            } elseif ($slide->type === SlideHostService::SLIDE_TYPE) {
                $this->add($slide, 'live', $this->host->live($event, json_decode((string) $slide->content) ?? (object) []));
            } elseif ($slide->type === self::SEASON_TYPE) {
                $this->add($slide, 'season', $event->seasonRel?->name);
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

    /** Whether a slide shows this photo: a slide for photos without a selection shows all of the event. */
    public static function showsPhoto(Slide $slide, int $id): bool
    {
        $content = json_decode((string) $slide->content);
        if ($slide->type === SlideHostService::SLIDE_TYPE) {
            return ($content->photoId ?? null) === $id;
        }
        $chosen = $content->photoIds ?? null;

        return $slide->type === self::PHOTOS_TYPE && (! is_array($chosen) || in_array($id, $chosen, true));
    }

    private function add(Slide $slide, string $field, array|string|null $value): void
    {
        $content = json_decode((string) $slide->content) ?? (object) [];
        $content->$field = $value;
        $slide->content = json_encode($content);
    }

    /** @return list<array{id: int, url: string}> newest first */
    private function photos(Event $event, Slide $slide): array
    {
        return EventMedia::query()->where('event', $event->id)->orderByDesc('id')->get()
            ->filter(fn (EventMedia $media) => self::showsPhoto($slide, $media->id))
            ->map(fn (EventMedia $media) => ['id' => $media->id, 'url' => $media->url])
            ->values()
            ->all();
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

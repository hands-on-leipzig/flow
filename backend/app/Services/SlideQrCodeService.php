<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Slide;

/**
 * QR codes placed on slides in the editor. The editor marks them with "flowQr"; whenever slides are
 * read, they get the current code of the event, so a new link or WLAN needs no work on the slides.
 */
class SlideQrCodeService
{
    private const MARK = 'flowQr';

    /** @param iterable<Slide> $slides slides of this event; changed in memory only */
    public function refresh(Event $event, iterable $slides): void
    {
        $codes = ['plan' => $event->qrcode, 'wifi' => $event->wifi_qrcode];

        foreach ($slides as $slide) {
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

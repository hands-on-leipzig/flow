<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Slide;

/**
 * The WLAN for guests as the slide shows it. Slideshows are public, so the password
 * only leaves FLOW if the organiser put a slide with the WLAN into a slideshow.
 */
class SlideWifiService
{
    public const SLIDE_TYPE = 'QrWifiSlideContent';

    /** @return array{ssid: string, password: string, instruction: string, qrcode: string}|null */
    public function forEvent(Event $event): ?array
    {
        $wifi = $event->guestWifi();

        return $wifi !== null && $this->isShown($event) ? $wifi : null;
    }

    private function isShown(Event $event): bool
    {
        return Slide::where('type', self::SLIDE_TYPE)
            ->whereHas('slideshow', fn ($query) => $query->where('event', $event->id))
            ->exists();
    }
}

<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Slide;

/**
 * The WLAN for guests as the slide shows it. Slideshows are public, so the password
 * only leaves FLOW if the organiser put a slide with the WLAN into a slideshow and did not hide it.
 */
class SlideWifiService
{
    public const SLIDE_TYPE = 'QrWifiSlideContent';

    /** @return array{ssid: string, password: string, instruction: string, qrcode: string}|null */
    public function forEvent(Event $event, bool $withHidden = false): ?array
    {
        $wifi = $event->guestWifi();

        return $wifi !== null && $this->isShown($event, $withHidden) ? $wifi : null;
    }

    private function isShown(Event $event, bool $withHidden): bool
    {
        return Slide::where('type', self::SLIDE_TYPE)
            ->when(! $withHidden, fn ($query) => $query->where('active', true))
            ->whereHas('slideshow', fn ($query) => $query->where('event', $event->id))
            ->exists();
    }
}

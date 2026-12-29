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
        $ssid = trim((string) $event->wifi_ssid);
        if ($ssid === '' || empty($event->wifi_qrcode) || ! $this->isShown($event)) {
            return null;
        }

        return [
            'ssid' => $ssid,
            'password' => $event->decryptedWifiPassword(),
            'instruction' => trim((string) $event->wifi_instruction),
            'qrcode' => 'data:image/png;base64,'.$event->wifi_qrcode,
        ];
    }

    private function isShown(Event $event): bool
    {
        return Slide::where('type', self::SLIDE_TYPE)
            ->whereHas('slideshow', fn ($query) => $query->where('event', $event->id))
            ->exists();
    }
}

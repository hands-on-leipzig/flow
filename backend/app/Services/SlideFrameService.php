<?php

namespace App\Services;

use App\Models\Event;
use App\Models\MSeason;

/**
 * What every slide of an event has in common.
 *
 * The images of a season are files in public/flow, named after the season:
 * season_{name}_slide_background.png and season_{name}_slide_logo.png.
 * Without a logo made for slides the normal season logo is used, without a background slides stay plain.
 */
class SlideFrameService
{
    /** @return array{background: string|null, season_logo: string|null, logos: list<string>, qr_code: string|null} */
    public function forEvent(Event $event): array
    {
        return [
            'background' => $this->seasonImage($event->seasonRel, 'slide_background'),
            'season_logo' => $this->seasonImage($event->seasonRel, 'slide_logo') ?? $this->seasonImage($event->seasonRel, 'v'),
            'logos' => $this->logos($event),
            'qr_code' => $event->qrcode ? 'data:image/png;base64,'.$event->qrcode : null,
        ];
    }

    /**
     * The logos the organiser chose for the event, in the order of the online schedule and the prints.
     *
     * @param  list<int>  $except  ids of logos to leave out
     * @return list<string>
     */
    public function logos(Event $event, array $except = []): array
    {
        return $event->logos()->orderBy('event_logo.sort_order')->get()->except($except)->pluck('url')->all();
    }

    private function seasonImage(?MSeason $season, string $kind): ?string
    {
        if (! $season?->name) {
            return null;
        }
        $path = 'flow/season_'.strtolower(str_replace(' ', '_', $season->name)).'_'.$kind.'.png';

        return is_file(public_path($path)) ? '/'.$path : null;
    }
}

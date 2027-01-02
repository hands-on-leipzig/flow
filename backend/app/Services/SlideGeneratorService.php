<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Http\Controllers\Api\PublishController;
use App\Models\Event;
use App\Models\Slide;
use App\Support\ProgramPresence;

class SlideGeneratorService
{
    public function __construct(private readonly PublishController $publishController, private readonly SlideHostService $host)
    {
    }

    /**
     * The slides every slideshow starts with. The programs of the event decide about some of them.
     *
     * @return list<Slide>
     */
    public function generateStandardSlides(int $eventId, int $slideshowId): array
    {
        $this->ensureQrCode($eventId);
        $programs = ProgramPresence::attachedProgramIds($eventId);
        $future8 = in_array(FirstProgram::FUTURE_8->value, $programs, true);
        $challenge = in_array(FirstProgram::CHALLENGE->value, $programs, true);

        // Without a WLAN the slide shows the code of the schedule only, so it fits every event.
        $codes = ['QR-Codes für WLAN und Online-Zeitplan', SlideWifiService::SLIDE_TYPE];
        $slides = [
            ['Herzlich willkommen', 'WelcomeSlideContent'],
            // Displays skip it if there is no text about the season yet.
            ['Die Saison', SlideLiveContentService::SEASON_TYPE],
            ['Euer Gastgeber', SlideHostService::SLIDE_TYPE, ['name' => $this->host->suggestedName(Event::findOrFail($eventId))]],
            ['Über HANDS on TECHNOLOGY', 'AboutHotSlideContent'],
            ['Teams in Zahlen', 'TeamNumbersSlideContent'],
            ['Zeitplan - Jetzt und gleich', 'PublicPlanUpcomingSlideContent'],
            ['Alle Teams', 'TeamsTableSlideContent'],
            // Displays skip it until there are photos.
            ['Fotos', SlideLiveContentService::PHOTOS_TYPE],
            ...($future8 ? [['Umfrage für Coaches', 'SurveyCoachesSlideContent']] : []),
            ...($future8 ? [['Spiel-Ergebnisse', 'FutureGameSlideContent']] : []),
            ...($challenge ? [['Robot-Game-Ergebnisse', 'RobotGameSlideContent']] : []),
            // Displays skip it if the event has no logos.
            ['Unsere Partner', SlideLiveContentService::PARTNERS_TYPE],
            ['Karte aller Teams', 'TeamsMapSlideContent'],
        ];

        // The codes come again after every four other slides, so that nobody waits long for them.
        $slides = array_merge(...array_map(
            fn (array $four) => count($four) === 4 ? [...$four, $codes] : $four,
            array_chunk($slides, 4),
        ));

        // Without a selection the slides show all programs of the event.
        $content = ['background' => $this->generateDefaultBackground()];

        return array_map(fn (array $slide, int $order) => Slide::create([
            'name' => $slide[0],
            'slideshow_id' => $slideshowId,
            'type' => $slide[1],
            'content' => json_encode([...$content, ...($slide[2] ?? [])]),
            'order' => $order,
            'active' => 1,
        ]), $slides, array_keys($slides));
    }

    /** Own elements of the slide; the background image comes from the season (SlideFrameService). */
    public function generateDefaultBackground(): array
    {
        return ['version' => '6.7.1', 'objects' => []];
    }

    /** The slides show the stored code of the event; this makes sure there is one. */
    public function ensureQrCode($eventId): void
    {
        $this->publishController->linkAndQRcode((int) $eventId);
    }
}

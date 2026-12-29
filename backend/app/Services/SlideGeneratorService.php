<?php

namespace App\Services;

use App\Enums\FirstProgram;
use App\Http\Controllers\Api\PublishController;
use App\Models\Slide;
use App\Support\ProgramPresence;

class SlideGeneratorService
{
    public function __construct(private readonly PublishController $publishController)
    {
    }

    public function generatePublicPlanSlide($planId, $slideshowId, $order)
    {
        $contentArray = [
            'background' => $this->generateDefaultBackground(),
            'planId' => (int)$planId,
        ];

        return $this->createSlide('Zeitplan - Jetzt und gleich', $slideshowId, 'PublicPlanUpcomingSlideContent', json_encode($contentArray), $order);
    }

    /** Own elements of the slide; the background image comes from the season (SlideFrameService). */
    public function generateDefaultBackground(): array
    {
        return ['version' => '6.7.1', 'objects' => []];
    }

    public function generateWelcomeSlide($slideshowId, $order)
    {
        $contentArray = ['background' => $this->generateDefaultBackground()];

        return $this->createSlide('Herzlich willkommen', $slideshowId, 'WelcomeSlideContent', json_encode($contentArray), $order);
    }

    /** The slides show the stored code of the event; this makes sure there is one. */
    public function ensureQrCode($eventId): void
    {
        $this->publishController->linkAndQRcode((int) $eventId);
    }

    public function generateQRCodeSlide($eventId, $slideshowId, $order)
    {
        $this->ensureQrCode($eventId);
        $contentArray = ['background' => $this->generateDefaultBackground()];

        return $this->createSlide('QR-Code zum Online-Zeitplan', $slideshowId, 'QrPlanSlideContent', json_encode($contentArray), $order);
    }

    public function generateRobotGameResultsSlide($slideshowId, $order)
    {
        $contentArray = ['background' => $this->generateDefaultBackground()];
        return $this->createSlide("Robot-Game Ergebnisse", $slideshowId, 'RobotGameSlideContent', json_encode($contentArray), $order);
    }

    /** The surveys are for Future 8+; other events get no slides. */
    public function generateSurveySlides($eventId, $slideshowId, $order): array
    {
        if (!in_array(FirstProgram::FUTURE_8->value, ProgramPresence::attachedProgramIds((int) $eventId), true)) {
            return [];
        }
        $content = json_encode(['background' => $this->generateDefaultBackground()]);

        return [
            $this->createSlide('Umfrage für Teams', $slideshowId, 'SurveyTeamsSlideContent', $content, $order),
            $this->createSlide('Umfrage für Coaches', $slideshowId, 'SurveyCoachesSlideContent', $content, $order + 1),
        ];
    }

    private function createSlide($name, $slideshowId, $type, $contentJson, $order)
    {
        return Slide::create([
            'name' => $name,
            'slideshow_id' => $slideshowId,
            'type' => $type,
            'content' => $contentJson,
            'order' => $order,
            'active' => 1,
        ]);
    }
}

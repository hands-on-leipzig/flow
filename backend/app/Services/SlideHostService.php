<?php

namespace App\Services;

use App\Http\Controllers\Api\DrahtController;
use App\Models\Event;
use App\Models\EventMedia;
use App\Models\Logo;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The slide about the host of an event. The organiser enters name, text, logo, photo and website on the slide;
 * the slide stores only the ids of logo and photo and the address of the website.
 */
class SlideHostService
{
    public const SLIDE_TYPE = 'HostSlideContent';

    public function __construct(private readonly DrahtController $draht) {}

    /**
     * The name a new slide starts with. DRAHT does not know the host, but the first line of the address
     * is nearly always the house where the event takes place. Empty if there is none.
     */
    public function suggestedName(Event $event): string
    {
        foreach ($event->programs as $program) {
            if (! $program->draht_id) {
                continue;
            }
            try {
                $response = $this->draht->makeDrahtCall("/handson/events/{$program->draht_id}/scheduledata");
                $address = $response->ok() ? $response->json('address') : null;
            } catch (\Throwable $e) {
                Log::warning('DRAHT address for the host slide failed', ['event_id' => $event->id, 'error' => $e->getMessage()]);

                // Not reachable: asking for the other programs would only take longer.
                return '';
            }
            $name = $this->firstLine(is_string($address) ? $address : '');
            if ($name !== '') {
                return $name;
            }
        }

        return '';
    }

    /**
     * What the slide shows of the stored ids and the website.
     *
     * @return array{logo: string|null, photo: string|null, qrcode: string|null}
     */
    public function live(Event $event, object $content): array
    {
        $logo = (int) ($content->logoId ?? 0);
        $photo = (int) ($content->photoId ?? 0);

        return [
            'logo' => $logo ? Logo::query()->where('regional_partner', $event->regional_partner)->find($logo)?->url : null,
            'photo' => $photo ? EventMedia::query()->where('event', $event->id)->find($photo)?->url : null,
            'qrcode' => $this->qrCode($content->website ?? null),
        ];
    }

    private function firstLine(string $address): string
    {
        foreach (preg_split('/\R|<br\s*\/?>/iu', $address) ?: [] as $line) {
            $line = trim(strip_tags($line));
            if ($line === '') {
                continue;
            }

            // Some addresses start with a note such as "Die Ausstellung findet am 23.04.2027 statt".
            return preg_match('/\d{1,2}\.\s?\d{1,2}\./', $line) ? '' : mb_substr($line, 0, 100);
        }

        return '';
    }

    private function qrCode(mixed $website): ?string
    {
        if (! is_string($website) || strlen($website) > 500 || ! preg_match('#^https?://[^\s/]#i', $website)) {
            return null;
        }

        // Displays read the slide every few seconds.
        return Cache::remember('slide-host-qr:'.sha1($website), now()->addWeek(), function () use ($website) {
            $code = new QrCode($website, new Encoding('UTF-8'), ErrorCorrectionLevel::Medium, 600, 20);

            return 'data:image/png;base64,'.base64_encode((new PngWriter)->write($code)->getString());
        });
    }
}

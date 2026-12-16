<?php

declare(strict_types=1);

namespace App\Print;

use App\Models\Event;
use App\Services\EventTitleService;
use App\Services\PdfLayoutService;

/**
 * Data for the A4 sheet with the large QR code of the online plan (optionally with WLAN).
 */
final class QrSheetAssembler
{
    public function __construct(
        private EventTitleService $titles,
        private PdfLayoutService $layout,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function assemble(Event $event, bool $withWifi): array
    {
        $titles = $this->titles->titles($event);
        $link = trim((string) ($event->link ?? ''));
        $ssid = trim((string) ($event->wifi_ssid ?? ''));
        $hasWifi = $withWifi && $ssid !== '' && ! empty($event->wifi_qrcode);

        return [
            'title_long' => $titles['title_long'],
            'created_at' => now()->timezone('Europe/Berlin')->format('d.m.Y H:i'),
            'link' => $link,
            'plan_qr' => EventPrintPdf::qrPng(['qr_base64' => $event->qrcode, 'public_url' => $link]),
            'wifi' => $hasWifi ? [
                'ssid' => $ssid,
                'password' => (string) $event->decryptedWifiPassword(),
                'instruction' => trim((string) ($event->wifi_instruction ?? '')),
                'qr' => EventPrintPdf::pngFromBase64($event->wifi_qrcode),
            ] : null,
            'logos' => $this->layout->buildFooterLogos((int) $event->id),
        ];
    }
}

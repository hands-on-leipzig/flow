<?php

namespace Tests\Unit;

use App\Print\QrSheetTcpdfRenderer;
use Tests\TestCase;

/**
 * FLOW-1212: the QR sheet must never spill onto a second page.
 */
class QrSheetTcpdfRendererTest extends TestCase
{
    public function test_always_one_page(): void
    {
        foreach ([0, 1, 9, 20] as $logos) {
            foreach ([false, true] as $wifi) {
                $pdf = (new QrSheetTcpdfRenderer)->render([
                    'title_long' => 'Testevent',
                    'link' => 'https://example.org/test',
                    'wifi' => $wifi ? [
                        'ssid' => 'Gast',
                        'password' => 'test',
                        'instruction' => str_repeat("Langer Hinweis zum WLAN im Gebäude.\n", 40),
                        'qr' => null,
                    ] : null,
                    'logos' => array_fill(0, $logos, $this->logo()),
                ]);

                $this->assertStringStartsWith('%PDF', $pdf);
                $this->assertSame(1, preg_match_all('#/Type\s*/Page(?!s)#', $pdf), "$logos Logos");
            }
        }
    }

    private function logo(): string
    {
        return 'data:image/png;base64,'.base64_encode((string) file_get_contents(public_path('flow/hot.png')));
    }
}

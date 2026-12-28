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

    public function test_layout_places_every_logo_inside_the_free_area_below_the_qr_columns(): void
    {
        foreach ([0, 1, 4, 5, 9] as $logos) {
            foreach ([false, true] as $wifi) {
                $layout = (new QrSheetTcpdfRenderer)->layout([
                    'title_long' => 'Testevent',
                    'link' => 'https://example.org/test',
                    'wifi' => $wifi ? ['ssid' => 'Gast', 'password' => '', 'instruction' => '', 'qr' => null] : null,
                    'logos' => array_fill(0, $logos, $this->logo()),
                ]);

                $this->assertCount($wifi ? 2 : 1, $layout['columns']);
                $this->assertCount($logos, $layout['logos'], "$logos Logos");
                if ($logos === 0) {
                    $this->assertNull($layout['area']);

                    continue;
                }
                $area = $layout['area'];
                foreach ($layout['logos'] as $placed) {
                    $this->assertGreaterThanOrEqual($area['x'] - 0.01, $placed['x']);
                    $this->assertGreaterThanOrEqual($area['y'] - 0.01, $placed['y']);
                    $this->assertLessThanOrEqual($area['x'] + $area['width'] + 0.01, $placed['x'] + $placed['width']);
                    $this->assertLessThanOrEqual($area['y'] + $area['height'] + 0.01, $placed['y'] + $placed['height']);
                }
            }
        }
    }

    public function test_layout_does_not_leave_old_logos_behind_between_calls(): void
    {
        $renderer = new QrSheetTcpdfRenderer;
        $renderer->layout(['link' => 'x', 'logos' => array_fill(0, 5, $this->logo())]);
        $layout = $renderer->layout(['link' => 'x', 'logos' => array_fill(0, 2, $this->logo())]);

        $this->assertCount(2, $layout['logos']);
        $this->assertCount(1, $layout['columns']);
    }

    private function logo(): string
    {
        return 'data:image/png;base64,'.base64_encode((string) file_get_contents(public_path('flow/hot.png')));
    }
}

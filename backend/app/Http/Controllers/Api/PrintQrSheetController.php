<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Print\QrSheetAssembler;
use App\Print\QrSheetTcpdfRenderer;
use App\Services\PdfLayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where the QR sheet (Aushang) puts its QR codes and logos, for the preview on the logo page.
 */
class PrintQrSheetController extends Controller
{
    public function __construct(
        private QrSheetAssembler $assembler,
        private QrSheetTcpdfRenderer $renderer,
        private PdfLayoutService $logos,
    ) {}

    public function logoLayout(Request $request, int $eventId): JsonResponse
    {
        $event = Event::find($eventId);
        if (! $event) {
            return response()->json(['error' => 'Event not found'], 404);
        }

        $withWifi = $request->boolean('wifi');
        $document = $this->assembler->assemble($event, $withWifi);
        $layout = $this->renderer->layout($document);

        // Same order as the logos on the sheet, so the n-th placed logo is the n-th entry
        $ids = array_column($this->logos->buildFooterLogoEntries($eventId), 'id');
        foreach ($layout['logos'] as $index => $placed) {
            $layout['logos'][$index]['id'] = $ids[$index] ?? null;
        }

        return response()->json($layout + [
            'has_wifi' => $document['wifi'] !== null,
            'link' => (string) ($document['link'] ?? ''),
        ]);
    }
}

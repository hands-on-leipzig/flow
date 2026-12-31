<?php

namespace App\Http\Controllers\Api;

use App\Helpers\FlowFilename;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Print\RoomOverviewAssembler;
use App\Print\RoomOverviewTcpdfRenderer;
use App\Services\EventSlugService;
use App\Services\PdfDownloadRecorder;
use Illuminate\Http\Request;

class PrintRoomOverviewController extends Controller
{
    public function __construct(
        private RoomOverviewAssembler $assembler,
        private RoomOverviewTcpdfRenderer $renderer,
        private EventSlugService $slugs,
    ) {}

    public function download(Request $request, int $eventId)
    {
        $event = Event::find($eventId);
        if (! $event) {
            return response()->json(['error' => 'Event not found'], 404);
        }

        $document = $this->assembler->assemble($event);
        $document['created_at'] = now('Europe/Berlin')->format('d.m.Y H:i');
        $document['public_url'] = trim((string) ($event->link ?? '')) !== ''
            ? trim((string) $event->link)
            : (string) ($this->slugs->url($event) ?? '');
        $document['qr_base64'] = is_string($event->qrcode) && $event->qrcode !== '' ? $event->qrcode : null;
        $document['wifi_qr_base64'] = is_string($event->wifi_ssid) && trim($event->wifi_ssid) !== ''
            && is_string($event->wifi_qrcode) && $event->wifi_qrcode !== '' ? $event->wifi_qrcode : null;

        $filename = FlowFilename::make('Raumübersicht', 'pdf', $event->date);

        $pdf = $this->renderer->render($document);
        app(PdfDownloadRecorder::class)->record($eventId, 'room_overview');

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Filename' => $filename,
            'Access-Control-Expose-Headers' => 'X-Filename',
        ]);
    }
}

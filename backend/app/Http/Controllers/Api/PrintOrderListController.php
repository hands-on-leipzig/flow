<?php

namespace App\Http\Controllers\Api;

use App\Helpers\FlowFilename;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Print\OrderListAssembler;
use App\Print\OrderListTcpdfRenderer;
use App\Services\EventSlugService;
use App\Services\PdfDownloadRecorder;
use App\Support\VolunteerCollectOptions;
use Illuminate\Http\Request;

class PrintOrderListController extends Controller
{
    public function __construct(
        private OrderListAssembler $assembler,
        private OrderListTcpdfRenderer $renderer,
        private EventSlugService $slugs,
        private PdfDownloadRecorder $downloads,
    ) {}

    public function meals(Request $request, int $eventId)
    {
        return $this->download($request, $eventId, 'Essen', 'orders-meals');
    }

    public function shirts(Request $request, int $eventId)
    {
        return $this->download($request, $eventId, 'T-Shirts', 'orders-shirts');
    }

    private function download(Request $request, int $eventId, string $title, string $kind)
    {
        $event = Event::find($eventId);
        if (! $event) {
            return response()->json(['error' => 'Event not found'], 404);
        }

        $meals = $kind === 'orders-meals';
        $on = $meals ? VolunteerCollectOptions::collectsMeal($event) : VolunteerCollectOptions::collectsTShirt($event);
        if (! $on) {
            return response()->json(['error' => 'Not collected for this event'], 404);
        }

        $document = $meals ? $this->assembler->meals($event) : $this->assembler->shirts($event);
        $document['created_at'] = now('Europe/Berlin')->format('d.m.Y H:i');
        $document['public_url'] = trim((string) ($event->link ?? '')) !== ''
            ? trim((string) $event->link)
            : (string) ($this->slugs->url($event) ?? '');
        $document['qr_base64'] = is_string($event->qrcode) && $event->qrcode !== '' ? $event->qrcode : null;
        $document['wifi_qr_base64'] = is_string($event->wifi_ssid) && trim($event->wifi_ssid) !== ''
            && is_string($event->wifi_qrcode) && $event->wifi_qrcode !== '' ? $event->wifi_qrcode : null;

        $bytes = $this->renderer->render($document, $title);
        $filename = FlowFilename::make($title, 'pdf', $event->date);

        $this->downloads->record($eventId, $kind, $request->user()?->id);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Filename' => $filename,
            'Access-Control-Expose-Headers' => 'X-Filename',
        ]);
    }
}

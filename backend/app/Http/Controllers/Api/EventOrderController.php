<?php

namespace App\Http\Controllers\Api;

use App\Export\Orders\OrderSummarySpreadsheetSource;
use App\Export\Spreadsheet\SpreadsheetResponse;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\PdfDownloadRecorder;
use App\Support\EventOrderSummary;
use Illuminate\Http\JsonResponse;

/** Ausgabe → Bestellungen: how many people come, and what to order for them. */
class EventOrderController extends Controller
{
    public function show(Event $event): JsonResponse
    {
        return response()->json(EventOrderSummary::forEvent($event));
    }

    public function exportXlsx(Event $event)
    {
        app(PdfDownloadRecorder::class)->record((int) $event->id, 'excel_orders');

        return SpreadsheetResponse::download((new OrderSummarySpreadsheetSource($event))->document());
    }
}

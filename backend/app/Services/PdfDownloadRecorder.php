<?php

namespace App\Services;

use App\Models\PdfDownload;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/** Counts files made for an event: PDFs, Excel lists and PowerPoint. Never who fetched them. */
class PdfDownloadRecorder
{
    public const KINDS = [
        'plan',
        'plan_wifi',
        'room_overview',
        'staffing_list',
        'jury_sheets',
        'overview_sheet',
        'room_sheets',
        'role_sheets',
        'gesamtplan',
        'teamliste',
        'match_plan_score',
        'name_tags',
        'team_signs',
        'orders-meals',
        'orders-shirts',
        'excel_rooms',
        'excel_teams',
        'excel_volunteers',
        'excel_roster',
        'excel_orders',
        'powerpoint',
    ];

    public function record(int $eventId, string $kind): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            return;
        }

        try {
            PdfDownload::create([
                'event' => $eventId,
                'kind' => $kind,
                'created' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to log PDF download', [
                'error' => $e->getMessage(),
                'event_id' => $eventId,
                'kind' => $kind,
            ]);
        }
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Helpers\FlowFilename;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Print\TeamSignAssembler;
use App\Print\TeamSignTcpdfRenderer;
use App\Services\PdfDownloadRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PrintTeamSignController extends Controller
{
    public function __construct(
        private TeamSignAssembler $assembler,
        private TeamSignTcpdfRenderer $renderer,
        private PdfDownloadRecorder $downloads,
    ) {}

    public function download(Request $request, int $eventId)
    {
        $planId = DB::table('plan')->where('event', $eventId)->value('id');
        if ($planId === null) {
            return response()->json(['error' => 'Plan not found'], 404);
        }

        $programIds = array_map('intval', (array) $request->input('program_ids', []));
        $document = $this->assembler->assemble($eventId, (int) $planId, $programIds);
        if ($document['teams'] === []) {
            return response()->json(['error' => 'Keine Teams für die ausgewählten Programme.'], 404);
        }

        $bytes = $this->renderer->render($document);
        $filename = FlowFilename::make('Teamschilder', 'pdf', Event::find($eventId)?->date);

        $this->downloads->record($eventId, 'team_signs', $request->user()?->id);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Filename' => $filename,
            'Access-Control-Expose-Headers' => 'X-Filename',
        ]);
    }
}

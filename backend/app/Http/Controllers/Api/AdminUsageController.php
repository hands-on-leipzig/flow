<?php

namespace App\Http\Controllers\Api;

use App\Export\Admin\AdminUsageSpreadsheetSource;
use App\Export\Spreadsheet\SpreadsheetResponse;
use App\Http\Controllers\Controller;
use App\Services\AdminCockpitService;
use App\Services\AdminUsageService;
use App\Support\FlowAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminUsageController extends Controller
{
    public function __construct(
        private readonly AdminUsageService $usage,
        private readonly AdminCockpitService $cockpit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->adminOnly($request);

        return response()->json($this->usage->payload($this->cockpit->resolveSeasonId($request->query('season'))));
    }

    public function spreadsheet(Request $request): Response
    {
        $this->adminOnly($request);

        $payload = $this->usage->payload($this->cockpit->resolveSeasonId($request->query('season')));
        $events = $this->cockpit->filterUpcoming($payload['events'], $request->query('upcoming') === '1');
        $events = $this->cockpit->filterPrograms($events, $this->ids($request, 'programs'));
        $events = $this->cockpit->filterLevels($events, $this->ids($request, 'levels'));

        return SpreadsheetResponse::download(
            (new AdminUsageSpreadsheetSource($payload['sections'], $payload['metrics'], $events))->document(),
        );
    }

    private function adminOnly(Request $request): void
    {
        abort_unless(FlowAccess::requestIsAdmin($request), 403);
    }

    /** @return list<int> */
    private function ids(Request $request, string $key): array
    {
        return array_map('intval', explode(',', (string) $request->query($key, '')));
    }
}

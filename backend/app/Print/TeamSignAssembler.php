<?php

declare(strict_types=1);

namespace App\Print;

use App\Services\PdfLayoutService;
use Illuminate\Support\Facades\DB;

/**
 * One sign per team for the team stands (FLOW-1196). No-show teams are left out.
 */
final class TeamSignAssembler
{
    public function __construct(
        private PdfLayoutService $layout,
    ) {}

    /**
     * @param  list<int>  $programIds
     * @return array{
     *     teams: list<array{name:string,number:string,organization:string,location:string,program_name:string}>,
     *     logos: list<string>
     * }
     */
    public function assemble(int $eventId, int $planId, array $programIds): array
    {
        $rows = DB::table('team_plan')
            ->join('team', 'team.id', '=', 'team_plan.team')
            ->join('m_first_program as fp', 'fp.id', '=', 'team.first_program')
            ->where('team_plan.plan', $planId)
            ->where('team.event', $eventId)
            ->whereIn('team.first_program', $programIds)
            ->where(function ($query) {
                $query->whereNull('team_plan.noshow')
                    ->orWhere('team_plan.noshow', '!=', 1);
            })
            ->orderBy('fp.sequence')
            ->orderBy('fp.id')
            ->orderBy('team.name')
            ->get([
                'team.name',
                'team.team_number_hot',
                'team.organization',
                'team.location',
                'fp.name as program_name',
            ]);

        $teams = [];
        foreach ($rows as $row) {
            $teams[] = [
                'name' => trim((string) $row->name),
                'number' => trim((string) ($row->team_number_hot ?? '')),
                'organization' => trim((string) ($row->organization ?? '')),
                'location' => trim((string) ($row->location ?? '')),
                'program_name' => (string) $row->program_name,
            ];
        }

        return [
            'teams' => $teams,
            'logos' => $this->layout->buildFooterLogos($eventId),
        ];
    }
}

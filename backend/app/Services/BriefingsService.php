<?php

namespace App\Services;

use App\Enums\FirstProgram;
use Illuminate\Support\Facades\DB;

/**
 * The openings of a plan with the briefings that belong to each, for the Briefings dialog.
 */
final class BriefingsService
{
    public function __construct(private CeremonyTimesService $ceremonyTimes) {}

    /**
     * @return array<string, mixed>
     */
    public function forPlan(int $planId): array
    {
        $times = $this->ceremonyTimes->forPlan($planId);
        $finale = (int) DB::table('plan')
            ->join('event', 'event.id', '=', 'plan.event')
            ->where('plan.id', $planId)
            ->value('event.level') === 3;

        $openings = [];
        foreach ($times['ceremonies'] as $row) {
            // Finale day 1 keeps its own parameters.
            if ($row['kind'] !== 'opening' || str_ends_with($row['code'], '_day_1')) {
                continue;
            }

            $openings[] = [
                'code' => $row['code'],
                'label' => $row['label'],
                'start' => $row['start'],
                'duration_min' => $row['duration_min'],
                'programs' => $row['programs'],
                'briefings' => $this->briefings($row['code'], $row['programs'], $finale),
            ];
        }

        return [
            'catalog_incomplete' => $times['catalog_incomplete'],
            'error' => $times['error'] ?? null,
            'openings' => $openings,
        ];
    }

    /**
     * @param  list<array{id: int}>  $programs
     * @return list<array{program_id: int, role: string, duration: string, distance: string, can_flip: bool}>
     */
    private function briefings(string $code, array $programs, bool $finale): array
    {
        $exploreGroup = match ($code) {
            'g_opening', 'e1_opening' => 1,
            'e2_opening' => 2,
            default => null,
        };

        $briefings = [];
        foreach ($programs as $program) {
            $id = $program['id'];
            if ($id === FirstProgram::EXPLORE->value) {
                if ($exploreGroup !== null) {
                    $briefings[] = $this->briefing($id, 'coach', "e{$exploreGroup}_duration_briefing_t", "e{$exploreGroup}_briefing_gap_t");
                    $briefings[] = $this->briefing($id, 'judge', "e{$exploreGroup}_duration_briefing_j", "e{$exploreGroup}_briefing_gap_j");
                }

                continue;
            }

            $prefix = match ($id) {
                FirstProgram::CHALLENGE->value => 'c',
                FirstProgram::FUTURE_8->value => 'f8',
                default => null,
            };
            if ($prefix === null) {
                continue;
            }
            // Challenge parameters are named after the role: j_..., r_...; Future after the program: f8_j_..., f8_r_...
            $role = $prefix === 'c' ? '' : 'f8_';

            if (! $finale) {
                $briefings[] = $this->briefing($id, 'coach', "{$prefix}_duration_briefing", "{$prefix}_briefing_gap_c");
            }
            $briefings[] = $this->briefing($id, 'judge', "{$role}j_duration_briefing", "{$prefix}_briefing_gap_j");
            $briefings[] = $this->briefing($id, 'referee', "{$role}r_duration_briefing".($finale ? '_2' : ''), "{$prefix}_briefing_gap_r");
        }

        return $briefings;
    }

    /** @return array{program_id: int, role: string, duration: string, distance: string, can_flip: bool} */
    private function briefing(int $program, string $role, string $duration, string $distance): array
    {
        return [
            'program_id' => $program,
            'role' => $role,
            'duration' => $duration,
            'distance' => $distance,
            'can_flip' => $role !== 'coach',
        ];
    }
}

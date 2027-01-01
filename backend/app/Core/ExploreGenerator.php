<?php

namespace App\Core;

use Illuminate\Support\Facades\Log;
use App\Support\PlanParameter;
use App\Support\UsesPlanParameter;
use App\Support\IntegratedExploreState;
use App\Enums\ExploreMode;


class ExploreGenerator
{
    use PlacesBriefings;

    private ActivityWriter $writer;
    private TimeCursor $eTime;
    private int $eMode;

    // Shared state for integrated Explore mode
    private IntegratedExploreState $integratedExplore;

    use UsesPlanParameter;


    public function __construct(
        ActivityWriter $writer,
        PlanParameter $params,
        IntegratedExploreState $integratedExplore,
        TimeCursor $eTime
    ) {
        $this->writer = $writer;
        $this->params = $params;
        $this->integratedExplore = $integratedExplore;
        $this->eTime = $eTime;

        // Initialize eMode
        $this->eMode = (int) $params->get('e_mode', 0);

        // Derived parameters formerly computed in Core::initialize for Explore
        $e1Teams = (int) ($params->get('e1_teams') ?? 0);
        if ($e1Teams > 0) {
            $e1Lanes = (int) ($params->get('e1_lanes') ?? 1);
            $e1Rounds = (int) ceil($e1Teams / max(1, $e1Lanes));
            $params->add('e1_rounds', $e1Rounds, 'integer');
        }

        $e2Teams = (int) ($params->get('e2_teams') ?? 0);
        if ($e2Teams > 0) {
            $e2Lanes = (int) ($params->get('e2_lanes') ?? 1);
            $e2Rounds = (int) ceil($e2Teams / max(1, $e2Lanes));
            $params->add('e2_rounds', $e2Rounds, 'integer');
        }

        // Calculate integrated Explore duration for Challenge to use
        if ($this->eMode == ExploreMode::INTEGRATED_MORNING->value) {
            // For morning: Explore awards are inserted after RG round 1 (lunch break)
            $this->integratedExplore->duration = 
                $params->get('e_ready_awards') + 
                $params->get('e1_duration_awards') +
                $params->get('e_ready_awards');           // back to challenge
        } elseif ($this->eMode == ExploreMode::INTEGRATED_AFTERNOON->value) {
            // For afternoon: Explore opening is inserted after RG round 1 (lunch break)
            $this->integratedExplore->duration = 
                self::afternoonOpeningLead($params) +
                $params->get('e2_duration_opening') + 
                $params->get('e_ready_action');
        };


    }

    /** Time the afternoon opening keeps before itself: the larger distance of its briefings. */
    public static function afternoonOpeningLead(PlanParameter $params): int
    {
        return max(-(int) $params->get('e2_briefing_gap_t'), -(int) $params->get('e2_briefing_gap_j'));
    }

    public function openingsAndBriefings(int $group): void
    {
        Log::info('ExploreGenerator::openingsAndBriefings', [
            'plan_id' => $this->pp('g_plan'),
            'e_mode' => $this->eMode,
            'e1_teams' => $this->pp('e1_teams'),
            'e1_lanes' => $this->pp('e1_lanes'),
            'e2_teams' => $this->pp('e2_teams'),
            'e2_lanes' => $this->pp('e2_lanes'),
        ]);

        try {
            if ($group == 1 && 
            ($this->eMode == ExploreMode::INTEGRATED_MORNING->value || $this->eMode == ExploreMode::HYBRID_BOTH->value)  ) {

                // ChallengeGenerator has created the opening activity. We only need to set the time cursor
                $this->eTime->setTime($this->pp("g_start_opening"));
                $startOpening = clone $this->eTime;
                $this->eTime->addMinutes($this->pp('g_duration_opening'));

            } else {
                
                if($group == 2 && ($this->eMode == ExploreMode::INTEGRATED_AFTERNOON->value || $this->eMode == ExploreMode::HYBRID_BOTH->value)) {

                    // Time cursor already set before calling this method

                } else {
                
                    // Set the time cursor respectively
                    $this->eTime->setTime($this->pp("e{$group}_start_opening"));

                }
                
                $startOpening = clone $this->eTime;

                $openingCode = "e{$group}_opening";
                $this->writer->withGroup($openingCode, function () use ($group, $openingCode) {
                    $this->writer->insertActivity($openingCode, $this->eTime, $this->pp("e{$group}_duration_opening"));
                }, $group);

                $this->eTime->addMinutes($this->pp("e{$group}_duration_opening"));

            }

            $this->briefings($startOpening->current(), $group);

        } catch (\Throwable $e) {
            Log::error('ExploreGenerator: Error in openings and briefings', [
                'group' => $group,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw new \RuntimeException("Fehler beim Generieren der Explore-Eröffnung und Briefings (Gruppe {$group}): {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * With two Explore groups each has its own briefing entries (e1_/e2_), so that the important times can
     * tell them apart. One group, or a catalog without them, keeps e_briefing_*.
     */
    private function briefingCode(string $kind, int $group): string
    {
        $twoGroups = in_array($this->eMode, [ExploreMode::DECOUPLED_BOTH->value, ExploreMode::HYBRID_BOTH->value], true);
        $own = "e{$group}_briefing_{$kind}";

        return $twoGroups && $this->writer->hasActivityType($own) ? $own : "e_briefing_{$kind}";
    }

    public function briefings(\DateTime $t, int $group): void
    {
        try {
            $coach = $this->briefingCode('coach', $group);
            $this->writer->withGroup($coach, function () use ($t, $group, $coach) {
                $this->placeBriefingBefore($coach, $t, $this->pp("e{$group}_duration_briefing_t"), abs($this->pp("e{$group}_briefing_gap_t")));
            }, $group);

            $judge = $this->briefingCode('judge', $group);
            $this->writer->withGroup($judge, function () use ($t, $group, $judge) {
                $this->placeBriefing($judge, $t, $this->eTime, $this->pp("e{$group}_duration_briefing_j"), $this->pp("e{$group}_briefing_gap_j"));
            }, $group);

            $this->eTime->addMinutes($this->pp("e_ready_action"));

        } catch (\Throwable $e) {
            Log::error('ExploreGenerator: Error in briefings', [
                'group' => $group,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw new \RuntimeException("Fehler beim Generieren der Explore-Briefings (Gruppe {$group}): {$e->getMessage()}", 0, $e);
        }
    }


    public function judgingAndDeliberations(int $group): void
    {

        try {
            // Capture start time of judging (beginning of exhibition)
            $exhibitionStart = clone $this->eTime;
            
            $lanes = $this->pp("e{$group}_lanes");
            $rounds = $this->pp("e{$group}_rounds");
            $teams = $this->pp("e{$group}_teams");

            $teamOffset = ($group === 1) ? 0 : $this->pp("e1_teams");
            $laneOffset = ($group === 1) ? 0 : $this->pp("e1_lanes");

            $this->writer->withGroup('e_judging_package', function () use ($rounds, $lanes, $teams, $teamOffset, $laneOffset) {
                for ($round = 1; $round <= $rounds; $round++) {
                    // WITH team
                    for ($lane = 1; $lane <= $lanes; $lane++) {
                        $team = ceil($teams / $lanes) * ($lane - 1) + $round;
                        if ($team <= $teams) {
                            $this->writer->insertActivity('e_with_team', $this->eTime, $this->pp("e_duration_with_team"), $lane + $laneOffset, $team + $teamOffset);
                        }
                    }
                    $this->eTime->addMinutes($this->pp("e_duration_with_team"));

                    // Scoring
                    for ($lane = 1; $lane <= $lanes; $lane++) {
                        $team = ($lane - 1) * $rounds + $round;
                        if ($team <= $teams) {
                            $this->writer->insertActivity('e_scoring', $this->eTime, $this->pp("e_duration_scoring"), $lane + $laneOffset, $team + $teamOffset);
                        }
                    }
                    $this->eTime->addMinutes($this->pp("e_duration_scoring"));

                    if ($round < $rounds) {
                        $this->eTime->addMinutes($this->pp("e_duration_break"));
                    }
                }
            }, $group);

            // Buffer before all judges meet for deliberations
            $this->eTime->addMinutes($this->pp('e_ready_deliberations'));

            // Deliberations
            $this->writer->withGroup('e_deliberations', function () use ($group) {
                $this->writer->insertActivity('e_deliberations', $this->eTime, $this->pp("e{$group}_duration_deliberations"));
            }, $group);

            $this->eTime->addMinutes($this->pp("e{$group}_duration_deliberations"));
            
            // For INTEGRATED_MORNING mode, store deliberation end time (after e_ready_awards buffer)
            // This is when Explore awards can start (after buffer period)
            if ($group == 1 && $this->eMode == ExploreMode::INTEGRATED_MORNING->value) {
                $this->eTime->addMinutes($this->pp('e_ready_awards'));
                $this->integratedExplore->deliberationsEnd = $this->eTime->current();
                $this->eTime->subMinutes($this->pp('e_ready_awards')); // Restore for exhibition calculation
            }
            
            // For INTEGRATED_AFTERNOON mode, store Explore end time after deliberations + e_ready_awards buffer
            // This is when Explore activities are complete and ready for awards (for joint awards synchronization)
            if ($group == 2 && $this->eMode == ExploreMode::INTEGRATED_AFTERNOON->value) {
                $this->eTime->addMinutes($this->pp('e_ready_awards'));
                $this->integratedExplore->exploreEndTime = $this->eTime->format('H:i');
                $this->eTime->subMinutes($this->pp('e_ready_awards')); // Restore for exhibition calculation
            }
            
            // Capture end time of deliberations (end of exhibition)
            $exhibitionEnd = clone $this->eTime;
            
            // Create exhibition activity group spanning from start of judging to end of deliberations
            $this->writer->withGroup('e_exhibition', function () use ($exhibitionStart, $exhibitionEnd, $group) {
                $duration = $exhibitionEnd->diffInMinutes($exhibitionStart);
                $this->writer->insertActivity('e_exhibition', $exhibitionStart, $duration);
            }, $group);
            
            Log::info('ExploreGenerator: Exhibition activity created', [
                'group' => $group,
                'start_time' => $exhibitionStart->format('H:i'),
                'end_time' => $exhibitionEnd->format('H:i'),
                'duration_minutes' => $exhibitionEnd->diffInMinutes($exhibitionStart)
            ]);

        } catch (\Throwable $e) {
            Log::error('ExploreGenerator: Error in judging and deliberations', [
                'group' => $group,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw new \RuntimeException("Fehler beim Generieren der Explore-Bewertung und Beratungen (Gruppe {$group}): {$e->getMessage()}", 0, $e);
        }
    }

    public function awards(int $group): void
    {
        try {

            $this->eTime->addMinutes($this->pp("e_ready_awards"));
            $awardsCode = "e{$group}_awards";
            $this->writer->withGroup($awardsCode, function () use ($group, $awardsCode) {
                $this->writer->insertActivity($awardsCode, $this->eTime, $this->pp("e{$group}_duration_awards"));
            }, $group);
            $this->eTime->addMinutes($this->pp("e{$group}_duration_awards"));

        } catch (\Throwable $e) {
            Log::error('ExploreGenerator: Error in awards', [
                'eMode' => $this->eMode,
                'group' => $group,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw new \RuntimeException("Fehler beim Generieren der Explore-Preisverleihung (Gruppe {$group}, eMode: {$this->eMode}): {$e->getMessage()}", 0, $e);
        }
    }

}

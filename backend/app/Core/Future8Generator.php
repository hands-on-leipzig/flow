<?php

namespace App\Core;

use App\Enums\ExploreMode;
use App\Enums\FirstProgram;
use App\Support\Finale;
use App\Support\FutureRounds;
use App\Support\IntegratedExploreState;
use App\Support\MatchPlanSpec;
use App\Support\PlanParameter;
use App\Support\UsesPlanParameter;
use Illuminate\Support\Facades\Log;

class Future8Generator implements ChallengeShapedLead
{
    use UsesPlanParameter;

    private ActivityWriter $writer;

    private TimeCursor $rTime;

    private TimeCursor $jTime;

    private TimeCursor $cTime;

    private RobotGameGenerator $robotGame;

    private IntegratedExploreState $integratedExplore;

    private bool $coordinateExplore = true;

    private ?TimeCursor $sharedAfternoonJudgingEarliest = null;

    /** @var array<int, int> judging round (from 1) => game round it runs alongside */
    private array $coupling = [];

    private bool $sharedStageMorning = false;

    private ?\DateTime $lastGameEnd = null;

    public function __construct(
        ActivityWriter $writer,
        PlanParameter $params,
        IntegratedExploreState $integratedExplore
    ) {
        $this->writer = $writer;
        $this->params = $params;
        $this->integratedExplore = $integratedExplore;

        $baseDate = $params->get('g_date');
        $this->cTime = new TimeCursor(clone $baseDate);
        $this->jTime = new TimeCursor(clone $baseDate);
        $this->rTime = new TimeCursor(clone $baseDate);

        $teams = $params->get('f8_teams');
        $lanes = $params->get('f8_lanes');
        $fields = $params->get('f8_fields');

        $params->add('f8_j_rounds', FutureRounds::judgingRounds((int) $teams, (int) $lanes), 'integer');

        $matchesPerRound = (int) ceil($teams / 2);
        $params->add('f8_r_matches_per_round', $matchesPerRound, 'integer');

        $needVolunteer = $matchesPerRound != ($teams / 2);
        $params->add('f8_r_need_volunteer', $needVolunteer, 'boolean');

        $asym = $fields == 4 && (($teams % 4 == 1) || ($teams % 4 == 2));
        $params->add('f8_r_asym', $asym, 'boolean');
    }

    public function judgingOneRound(int $cBlock, int $jT): void
    {
        $jTime = $this->jTime;

        $this->writer->withGroup('f8_j_package', function () use ($cBlock, $jT, $jTime) {
            $activities = [];

            $withTeamStart = $jTime->current()->format('Y-m-d H:i:s');
            $withTeamEndCursor = $jTime->copy();
            $withTeamEndCursor->addMinutes($this->pp('f8_j_duration_with_team'));
            $withTeamEnd = $withTeamEndCursor->current()->format('Y-m-d H:i:s');

            for ($jL = 1; $jL <= $this->pp('f8_lanes'); $jL++) {
                if ($jT + $jL <= $this->pp('f8_teams')) {
                    $activities[] = [
                        'activityTypeCode' => 'f8_j_with_team',
                        'start' => $withTeamStart,
                        'end' => $withTeamEnd,
                        'juryLane' => $jL,
                        'juryTeam' => $jT + $jL,
                    ];
                }
            }
            $jTime->addMinutes($this->pp('f8_j_duration_with_team'));

            $scoringStart = $jTime->current()->format('Y-m-d H:i:s');
            $scoringEndCursor = $jTime->copy();
            $scoringEndCursor->addMinutes($this->pp('f8_j_duration_scoring'));
            $scoringEnd = $scoringEndCursor->current()->format('Y-m-d H:i:s');

            for ($jL = 1; $jL <= $this->pp('f8_lanes'); $jL++) {
                if ($jT + $jL <= $this->pp('f8_teams')) {
                    $activities[] = [
                        'activityTypeCode' => 'f8_j_scoring',
                        'start' => $scoringStart,
                        'end' => $scoringEnd,
                        'juryLane' => $jL,
                        'juryTeam' => $jT + $jL,
                    ];
                }
            }
            $jTime->addMinutes($this->pp('f8_j_duration_scoring'));

            if (! empty($activities)) {
                $this->writer->insertActivitiesBulk($activities);
            }

            if ($cBlock < $this->pp('f8_j_rounds')) {
                // Finale: no lunch for the jury for now; the game rounds keep their rhythm.
                $isLunchRound = ! $this->pp('g_finale') && $this->gameRoundForJudgingBlock($cBlock) === $this->lunchRound();
                $jTime->addMinutes($this->pp($isLunchRound ? 'f8_j_duration_lunch' : 'f8_j_duration_break'));
            }
        });
    }

    public function openingsAndBriefings(string $prefix): void
    {
        try {
            $startParam = "{$prefix}_start_opening";
            $durationParam = "{$prefix}_duration_opening";
            $code = "{$prefix}_opening";

            $this->cTime->setTime($this->pp($startParam));
            $this->jTime->set($this->cTime->current());
            $this->rTime->set($this->cTime->current());

            $this->writer->withGroup($code, function () use ($code, $durationParam) {
                $this->writer->insertActivity($code, $this->cTime, $this->pp($durationParam));
            });

            $this->jTime->addMinutes($this->pp($durationParam));
            $this->rTime->addMinutes($this->pp($durationParam));

            $this->briefings($this->cTime->current());
        } catch (\Throwable $e) {
            Log::error('Future8Generator: Error in openings and briefings', [
                'prefix' => $prefix,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw new \RuntimeException('Fehler beim Generieren der Future 8+ Eröffnung und Briefings: '.$e->getMessage(), 0, $e);
        }
    }

    public function briefings(\DateTime $t): void
    {
        $this->writer->withGroup('f8_briefing', function () use ($t) {
            $cursor = new TimeCursor($t);
            $cursor->subMinutes($this->pp('f8_duration_briefing') + $this->pp('f8_ready_opening_c'));
            $this->writer->insertActivity('f8_briefing', $cursor, $this->pp('f8_duration_briefing'));
        });

        $this->writer->withGroup('f8_j_briefing', function () use ($t) {
            if (! $this->pp('f8_j_briefing_after_opening')) {
                $cursor = new TimeCursor($t);
                $cursor->subMinutes($this->pp('f8_j_duration_briefing') + $this->pp('f8_ready_opening_j'));
                $this->writer->insertActivity('f8_j_briefing', $cursor, $this->pp('f8_j_duration_briefing'));
            } else {
                $cursor = $this->jTime->copy();
                $cursor->addMinutes($this->pp('f8_j_ready_briefing'));
                $this->writer->insertActivity('f8_j_briefing', $cursor, $this->pp('f8_j_duration_briefing'));
                $this->jTime->addMinutes($this->pp('f8_j_ready_briefing') + $this->pp('f8_j_duration_briefing'));
            }
            $this->jTime->addMinutes($this->pp('f8_j_ready_action'));
        });

        $this->writer->withGroup('f8_r_briefing', function () use ($t) {
            $duration = $this->pp('f8_r_duration_briefing');
            if (! $this->pp('f8_r_briefing_after_opening')) {
                $cursor = new TimeCursor($t);
                $cursor->subMinutes($duration + $this->pp('f8_ready_opening_r'));
                $this->writer->insertActivity('f8_r_briefing', $cursor, $duration);
            } else {
                $cursor = $this->rTime->copy();
                $cursor->addMinutes($this->pp('f8_r_ready_briefing'));
                $this->writer->insertActivity('f8_r_briefing', $cursor, $duration);
                $this->rTime->addMinutes($this->pp('f8_r_ready_briefing') + $duration);
            }

            $this->rTime->addMinutes($this->pp('f8_r_ready_action'));
        });
    }

    public function main(bool $explore = false, ?callable $afterRG1Callback = null): void
    {
        Log::info('Future8Generator::main', [
            'plan_id' => $this->pp('g_plan'),
            'f8_teams' => $this->pp('f8_teams'),
            'f8_lanes' => $this->pp('f8_lanes'),
            'f8_j_rounds' => $this->pp('f8_j_rounds'),
            'f8_fields' => $this->pp('f8_fields'),
            'explore' => $explore,
        ]);

        try {
            $this->prepareMain();

            $jTimeEarliest = clone $this->jTime;
            $jT = 0;

            for ($round = 0; $round <= $this->robotGame->matchPlan()->maxRound(); $round++) {
                $block = $this->judgingBlockForGameRound($round);
                if ($block !== null) {
                    $this->runJudgingBlock($block, $jTimeEarliest, $jT);
                }

                $this->writeGameRound($round, false);
                $this->gameRoundFinished($round, $this->rTime->current(), $jTimeEarliest);
                $this->applyPostRoundBreak($round);

                if ($round === 1) {
                    $this->maybeRunAfterRG1Handoff($afterRG1Callback);
                }
            }

            $this->finishMainAfterGames();
        } catch (\Throwable $e) {
            Log::error('Future8Generator: Error in main', [
                'explore' => $explore,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw new \RuntimeException('Fehler beim Generieren der Future 8+ Hauptaktivitäten: '.$e->getMessage(), 0, $e);
        }
    }

    /** Policy C back-room: Future must not own Explore rg1End / hole timing. */
    public function setCoordinateExplore(bool $coordinateExplore): void
    {
        $this->coordinateExplore = $coordinateExplore;
    }

    /** Combined A/B morning: extra catalog rounds wait for Nachmittag; Challenge owns field lunch. */
    public function setSharedStageMorning(bool $sharedStageMorning): void
    {
        $this->sharedStageMorning = $sharedStageMorning;
        $this->robotGame->setSharedStageMorning($sharedStageMorning);
    }

    public function prepareMain(): void
    {
        // Pairings from m_match.
        $spec = MatchPlanSpec::for(FirstProgram::FUTURE_8, $this->params);
        $matchPlan = (new MatchPlanCatalogLoader)->load(
            FirstProgram::FUTURE_8,
            $spec->planId,
            $spec->teams,
            $spec->lanes,
            $spec->tables,
            $spec->gameRounds,
            $spec->finale,
        );
        // Finale: two judging rounds per game round, like Challenge; round 4 has no judging.
        $this->coupling = $spec->finale
            ? Finale::coupling()
            : FutureRounds::coupling($this->judgingRoundCount(), $matchPlan->maxRound());
        $this->robotGame = new RobotGameGenerator(
            $this->writer,
            $this->params,
            $this->rTime,
            $this->integratedExplore,
            $matchPlan,
            RobotGameWriteConfig::future8()
        );
        $this->robotGame->setCoordinateExplore($this->coordinateExplore);
    }

    public function cTime(): TimeCursor
    {
        return $this->cTime;
    }

    public function jTime(): TimeCursor
    {
        return $this->jTime;
    }

    public function rTime(): TimeCursor
    {
        return $this->rTime;
    }

    public function judgingRoundCount(): int
    {
        return (int) $this->pp('f8_j_rounds');
    }

    public function judgingAwayDuration(): mixed
    {
        return $this->pp('f8_j_duration_with_team') + $this->pp('f8_duration_transfer');
    }

    public function gameRoundForJudgingBlock(int $cBlock): ?int
    {
        return $this->coupling[$cBlock] ?? null;
    }

    private function judgingBlockForGameRound(int $round): ?int
    {
        return array_search($round, $this->coupling, true) ?: null;
    }

    /** Game round that the judges' lunch follows. On a shared stage they eat together with Challenge. */
    private function lunchRound(): int
    {
        if ($this->sharedStageMorning) {
            return $this->pp('c_lunch_break_early') ? 0 : 1;
        }

        return FutureRounds::lunchRound($this->robotGame->matchPlan()->maxRound());
    }

    /**
     * After a game round without judging, the next judging waits for all its matches: any team may have played last.
     * After a round with judging, runJudgingBlock has already set $jTimeEarliest.
     */
    public function gameRoundFinished(int $round, \DateTime $end, TimeCursor $jTimeEarliest): void
    {
        $this->lastGameEnd = clone $end;
        if ($this->judgingBlockForGameRound($round) !== null) {
            return;
        }

        $pause = $this->pp('f8_duration_transfer');
        if ($round === $this->lunchRound()) {
            $pause = max($pause, $this->pp('f8_j_duration_lunch'));
        }
        $jTimeEarliest->set($end);
        $jTimeEarliest->addMinutes($pause);
    }

    public function runJudgingBlock(int $cBlock, TimeCursor &$jTimeEarliest, int &$jT, ?array $policyBTiming = null): void
    {
        $this->alignJudgingWithRobotGame($cBlock, $jTimeEarliest, $this->judgingAwayDuration(), $policyBTiming);
        $this->judgingOneRound($cBlock, $jT);
        $jT += (int) $this->pp('f8_lanes');
    }

    /**
     * Match index (0-based) that align protects for this judging block.
     * One game round per judging block — not Challenge compress packing.
     * No builder asym bump; no rMB=0 once every team has had a judging slot.
     */
    public static function catalogProtectedMatchIndex(
        int $cBlock,
        int $judgingRounds,
        int $teams,
        int $lanes,
        int $matchesPerRound,
    ): int {
        if ($cBlock === $judgingRounds && ($teams % $lanes) !== 0) {
            $teamsInLastRound = $teams % $lanes;

            return (int) max(0, $matchesPerRound - $teamsInLastRound);
        }

        return (int) ($matchesPerRound - ceil($lanes / 2));
    }

    public function protectedMatchIndexForBlock(int $cBlock): int
    {
        return self::catalogProtectedMatchIndex(
            $cBlock,
            (int) $this->pp('f8_j_rounds'),
            (int) $this->pp('f8_teams'),
            (int) $this->pp('f8_lanes'),
            (int) $this->pp('f8_r_matches_per_round'),
        );
    }

    /**
     * How many matches at the start of a round can hold the teams who go to the next judging block.
     * Two lanes: those two teams may be in match 1 or 2 of the catalog plan.
     */
    public static function catalogEarlyMatchesForNextJudging(int $lanes, int $matchesPerRound): int
    {
        $cap = max(1, $matchesPerRound);
        if ($lanes === 2) {
            return min(2, $cap);
        }

        return (int) min($cap, ceil($lanes / 2));
    }

    public function earlyMatchesForNextJudging(): int
    {
        return self::catalogEarlyMatchesForNextJudging(
            (int) $this->pp('f8_lanes'),
            (int) $this->pp('f8_r_matches_per_round'),
        );
    }

    public function writeGameRound(int $round, bool $applyPostRoundBreak = true): void
    {
        $this->robotGame->insertOneRound($round, $applyPostRoundBreak);
    }

    public function robotGame(): RobotGameGenerator
    {
        return $this->robotGame;
    }

    public function applyPostRoundBreak(int $round): void
    {
        $this->robotGame->applyPostRoundBreak($round);
    }

    /** Shared-stage Nachmittag: one later game round, with its judging round if it has one. */
    public function emitSharedAfternoonGameRound(int $gameRound): void
    {
        $this->sharedAfternoonJudgingEarliest ??= clone $this->jTime;

        $block = $this->judgingBlockForGameRound($gameRound);
        if ($block !== null) {
            $teamOffset = ($block - 1) * (int) $this->pp('f8_lanes');
            $this->runJudgingBlock($block, $this->sharedAfternoonJudgingEarliest, $teamOffset);
        }
        $this->writeGameRound($gameRound, false);
        $this->gameRoundFinished($gameRound, $this->rTime->current(), $this->sharedAfternoonJudgingEarliest);
    }

    /** After shared-stage morning: next jury block waits for last written games + transfer, not end of judging. */
    public function handoffMorningJudgingEarliest(TimeCursor $earliest): void
    {
        $this->sharedAfternoonJudgingEarliest = clone $earliest;
    }

    public function finishMainAfterGames(): void
    {
        $this->syncCeremonyTimeAfterMain();
        $this->insertDeliberations();
    }

    public function syncCeremonyTimeAfterMain(): void
    {
        $this->cTime->set($this->jTime->current());
        $this->cTime->addMinutes(-$this->pp('f8_j_duration_scoring'));

        if ($this->rTime->current() > $this->cTime->current()) {
            $this->cTime->set($this->rTime->current());
        }
    }

    /**
     * The awards need the results of all game rounds. Deliberations start after judging, but at most
     * f8_j_deliberations_lead minutes before the last round ends. Their length is fixed.
     */
    public function insertDeliberations(): void
    {
        $this->jTime->addMinutes($this->pp('f8_j_ready_deliberations'));
        $duration = (int) $this->pp('f8_j_duration_deliberations');

        if ($this->lastGameEnd !== null) {
            $earliest = (clone $this->lastGameEnd)->modify('-'.(int) $this->pp('f8_j_deliberations_lead').' minutes');
            if ($this->jTime->current() < $earliest) {
                $this->jTime->set($earliest);
            }
        }

        $this->writer->withGroup('f8_j_deliberations', function () use ($duration) {
            $this->writer->insertActivity('f8_j_deliberations', $this->jTime, $duration);
        });
        $this->jTime->addMinutes($duration);
    }

    public function syncClocksFrom(ChallengeGenerator|Future8Generator $other): void
    {
        $this->cTime->set($other->cTime()->current());
        $this->jTime->set($other->jTime()->current());
        $this->rTime->set($other->rTime()->current());
    }

    /**
     * @param  array{rT2MMinutes: int, rA4JMinutes: int}|null  $policyBTiming
     */
    private function alignJudgingWithRobotGame(int $cBlock, TimeCursor &$jTimeEarliest, mixed $jT4J, ?array $policyBTiming = null): void
    {
        if ($this->pp('g_finale') && ! Finale::judgedBeforeGameRound($cBlock)) {
            // Finale, second judging round of a game round: same as Challenge.
            if ($this->jTime->current() < $jTimeEarliest->current()) {
                $this->jTime->set($jTimeEarliest->current());
            }
            $jTimeEarliest = clone $this->jTime;

            return;
        }

        $rDuration = $this->gameRoundForJudgingBlock($cBlock) === 0
            ? $this->pp('f8_r_duration_test_match')
            : $this->robotGame->scoringMatchDuration();

        if ($this->jTime->current() < $jTimeEarliest->current()) {
            $this->jTime->set($jTimeEarliest->current());
        }

        $rMB = $this->protectedMatchIndexForBlock($cBlock);

        if ($policyBTiming !== null) {
            $rT2M = $policyBTiming['rT2MMinutes'];
        } elseif ($this->pp('f8_fields') == 2) {
            $rT2M = $rMB * $rDuration;
        } else {
            // Same 4-field pair-stagger grid as RobotGameGenerator (ns / D-ns).
            if ($rMB % 2 === 0) {
                $rT2M = $rMB / 2 * $rDuration;
            } else {
                $rT2M = ($rMB - 1) / 2 * $rDuration + $this->pp('f8_r_duration_next_start');
            }
        }

        $rStartTarget = clone $this->jTime;
        $rStartTarget->addMinutes($jT4J - $rT2M);

        if ($this->rTime->current() <= $rStartTarget->current()) {
            $this->rTime->set($rStartTarget->current());
        }

        if ($policyBTiming !== null) {
            $rA4J = $policyBTiming['rA4JMinutes'];
        } else {
            // Count of matches whose END plus transfer must pass before next judging.
            // 2 lanes: catalog may put those two teams in either of the first two matches.
            $earlyMatches = $this->earlyMatchesForNextJudging();

            if ($this->pp('f8_fields') == 2) {
                $rA4J = $earlyMatches * $rDuration;
            } else {
                if ($earlyMatches % 2 === 0) {
                    $rA4J = $earlyMatches / 2 * $rDuration + $this->pp('f8_r_duration_next_start');
                } else {
                    $rA4J = ($earlyMatches + 1) / 2 * $rDuration;
                }
            }

            // Alliance meeting shifts everything, but just once.
            if ($this->pp('f8_r_alliance_meeting')) {
                $rA4J += $this->pp('f8_r_duration_alliance_meeting');
            }

            $rA4J += $this->pp('f8_duration_transfer');
        }

        $jTimeEarliest = clone $this->rTime;
        $jTimeEarliest->addMinutes($rA4J);
    }

    private function maybeRunAfterRG1Handoff(?callable $afterRG1Callback): void
    {
        if ($afterRG1Callback !== null && $this->exploreMode() == ExploreMode::INTEGRATED_MORNING->value) {
            $afterRG1Callback($this->rTime);
        }
    }

    public function beginAfternoon(): void
    {
        $this->rTime->set($this->cTime->current());
    }

    /**
     * One activity per presentation, back to back from the start; the team slot stays empty until the
     * Cockpit locks the selection (StagePresentationPlanSync). The 5 minutes for changeovers come last.
     */
    public function presentations(): void
    {
        $count = (int) $this->pp('f8_presentations');
        $each = (int) $this->pp('f8_duration_presentation');
        $changeover = 5;

        $this->writer->withGroup('f8_presentations', function () use ($count, $each, $changeover) {
            if ($count < 1 || $each < 1) {
                $this->writer->insertActivity('f8_presentations', $this->rTime, $changeover);

                return;
            }
            $time = $this->rTime->copy();
            for ($i = 0; $i < $count; $i++) {
                $this->writer->insertActivity('f8_presentations', $time, $each);
                $time->addMinutes($each);
            }
        });

        $this->rTime->addMinutes($count * $each + $changeover);
    }

    public function endAfternoon(int $pause): void
    {
        $this->rTime->addMinutes($pause);
        $this->cTime->set($this->rTime->current());

        // The judges also need to get from deliberations to the awards; the later of both wins.
        $judgesReady = (clone $this->jTime->current())->modify('+'.(int) $this->pp('f8_j_ready_awards').' minutes');
        if ($judgesReady > $this->cTime->current()) {
            $this->cTime->set($judgesReady);
        }
    }

    public function awards(string $prefix): void
    {
        try {
            if ($this->exploreMode() == ExploreMode::HYBRID_BOTH->value) {
                $exploreStartTime = clone $this->cTime;

                $exploreStartTime->subMinutes($this->pp('e_ready_awards'));
                $exploreStartTime->subMinutes($this->pp('e2_duration_deliberations'));
                $exploreStartTime->subMinutes($this->pp('e_ready_deliberations'));

                $e2Rounds = $this->pp('e2_rounds');
                $durationPerRound = $this->pp('e_duration_with_team') + $this->pp('e_duration_scoring');
                $exploreStartTime->subMinutes($e2Rounds * $durationPerRound);
                if ($e2Rounds > 1) {
                    $exploreStartTime->subMinutes(($e2Rounds - 1) * $this->pp('e_duration_break'));
                }

                $exploreStartTime->subMinutes($this->pp('e_ready_action'));
                $exploreStartTime->subMinutes($this->pp('e2_duration_opening'));

                $this->integratedExplore->startTime = $exploreStartTime->current();
            } elseif ($this->exploreMode() == ExploreMode::INTEGRATED_AFTERNOON->value) {
                $exploreEnd = $this->integratedExplore->exploreEndTime;
                if ($exploreEnd !== null) {
                    $baseDate = $this->cTime->current()->format('Y-m-d');
                    $cTime = new \DateTime($baseDate.' '.$this->cTime->format('H:i'));
                    $exploreTime = new \DateTime($baseDate.' '.$exploreEnd);

                    if ($exploreTime > $cTime) {
                        $this->cTime->setTime($exploreEnd);
                    }
                }
            }

            $awardsCode = "{$prefix}_awards";
            $awardsDuration = "{$prefix}_duration_awards";
            $this->writer->withGroup($awardsCode, function () use ($awardsCode, $awardsDuration) {
                $this->writer->insertActivity($awardsCode, $this->cTime, $this->pp($awardsDuration));
            });
            $this->cTime->addMinutes($this->pp($awardsDuration));
        } catch (\Throwable $e) {
            Log::error('Future8Generator: Error in awards', [
                'prefix' => $prefix,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw new \RuntimeException('Fehler beim Generieren der Future 8+ Preisverleihung: '.$e->getMessage(), 0, $e);
        }
    }
}

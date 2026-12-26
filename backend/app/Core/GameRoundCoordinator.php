<?php

namespace App\Core;

use App\Enums\FirstProgram;
use App\Support\Finale;
use App\Support\PlanParameter;
use App\Support\UsesPlanParameter;
use DateTime;
use Illuminate\Support\Facades\Log;

/**
 * Coordinates Challenge + Future 8+ mornings when both are on.
 *
 * Policy A (c+f8_flip_after_round): full round then flip; c+f8_duration_flip_after_round between.
 * Policy B (!c+f8_flip_after_round): zip/drain per match/wave; no flip pause.
 * Robot-check / alliance follow r_robot_check and f8_r_alliance_meeting.
 * Policy B: prefix immediately before the zip match start (match stays on the grid).
 * Test round overlaps when c+f8_tr_parallel is on (default); otherwise it uses Policy A or B like rounds 1–3.
 * Finale day 2: no test round, Policy A with Future first; each program's second judging round of a game
 * round follows its matches (Finale). Game rounds take turns with f_duration_flip between them, also from
 * one round to the next; no lunch. Where a jury needs longer, its align delays the round.
 */
class GameRoundCoordinator
{
    use UsesPlanParameter;

    /** @var array{challenge: int, future: int} */
    private array $nextJudgingBlock = ['challenge' => 1, 'future' => 1];

    /** @var array{challenge: int, future: int} */
    private array $teamOffset = ['challenge' => 0, 'future' => 0];

    /** @var array{challenge: TimeCursor, future: TimeCursor} */
    private array $jEarliest;

    /** @var array<int, DateTime> Finale: first_program => when its teams are free for the Nachmittag */
    private array $finaleTeamsReady = [];

    public function __construct(
        private readonly ChallengeGenerator $challenge,
        private readonly Future8Generator $future,
        PlanParameter $params,
    ) {
        $this->params = $params;
    }

    public function main(bool $explore = false, ?callable $afterRG1Callback = null): void
    {
        $finale = (bool) $this->pp('g_finale', false);
        $policyA = $finale || (bool) $this->pp('c+f8_flip_after_round', true);
        $trParallel = (bool) $this->pp('c+f8_tr_parallel', true);

        Log::info('GameRoundCoordinator::main', [
            'plan_id' => $this->pp('g_plan'),
            'policy' => $policyA ? 'A' : 'B',
            'c+f8_future_first' => (bool) $this->pp('c+f8_future_first', false),
            'c+f8_tr_parallel' => $trParallel,
            'explore' => $explore,
        ]);

        $this->challenge->prepareMain();
        $this->future->prepareMain();
        $this->future->setSharedStageMorning(true);
        // Each program keeps its own jury clock; the shared game field waits for both.
        $this->syncSharedGameClock();

        $this->jEarliest = [
            'challenge' => clone $this->challenge->jTime(),
            'future' => clone $this->future->jTime(),
        ];
        $this->nextJudgingBlock = ['challenge' => 1, 'future' => 1];
        $this->teamOffset = ['challenge' => 0, 'future' => 0];

        $futureFirst = $finale || (bool) $this->pp('c+f8_future_first', false);

        // Finale: the test rounds were on day 1.
        for ($gameRound = $finale ? 1 : 0; $gameRound <= 3; $gameRound++) {
            if ($gameRound === 0 && $trParallel) {
                $this->runJudgingUntilGameRound('challenge', 0);
                $this->runJudgingUntilGameRound('future', 0);
                $this->writeTestRoundParallel();
            } elseif ($policyA) {
                $this->runPolicyAGameRound($gameRound, $futureFirst, $afterRG1Callback);
            } else {
                $this->runPolicyBGameRound($gameRound, $futureFirst, $afterRG1Callback);
            }
        }

        $this->finishRemainingJudging('challenge');
        $this->future->handoffMorningJudgingEarliest($this->jEarliest['future']);

        $this->challenge->finishMainAfterGames();
        $this->future->syncCeremonyTimeAfterMain();
        if ($this->future->robotGame()->matchPlan()->maxRound() <= 3) {
            $this->future->insertDeliberations();
        }

        if ($finale) {
            // Finale: the Nachmittag follows the last game round; each block waits only for its own program.
            $this->finaleTeamsReady = [
                FirstProgram::CHALLENGE->value => clone $this->challenge->cTime()->current(),
                FirstProgram::FUTURE_8->value => clone $this->future->cTime()->current(),
            ];
        }

        // Ceremony clock for awards / afternoon: later of both programs.
        $later = $this->challenge->cTime()->current();
        if ($this->future->cTime()->current() > $later) {
            $later = $this->future->cTime()->current();
        }
        $this->challenge->cTime()->set($later);
        $this->future->cTime()->set($later);
        if ($finale) {
            return;
        }
        $this->challenge->rTime()->advanceToLater($later);
        $this->future->rTime()->advanceToLater($later);
    }

    /** @return array<int, DateTime>  Finale: first_program => when its teams are free for the Nachmittag; empty otherwise */
    public function finaleTeamsReady(): array
    {
        return $this->finaleTeamsReady;
    }

    private function runPolicyAGameRound(int $gameRound, bool $futureFirst, ?callable $afterRG1Callback): void
    {
        $order = $futureFirst ? ['future', 'challenge'] : ['challenge', 'future'];
        $first = true;
        foreach ($order as $key) {
            if (! $first) {
                $this->applyFlipPause();
            }
            $first = false;

            $this->runJudgingUntilGameRound($key, $gameRound);
            $this->syncSharedGameClock();
            // Matches only — post-round break once after both programs finish this round.
            $this->program($key)->writeGameRound($gameRound, false);
            if ($key === 'future') {
                $this->future->gameRoundFinished($gameRound, $this->future->rTime()->current(), $this->jEarliest['future']);
            }
            if ($this->pp('g_finale', false)) {
                // Second judging round of this game round: its teams have just played early.
                $this->runJudgingUntilGameRound($key, $gameRound);
            }
            $this->syncSharedGameClock();
        }

        $this->applyJointPostRoundBreak($gameRound);

        if ($gameRound === 1 && $afterRG1Callback !== null) {
            $afterRG1Callback($this->challenge->rTime());
            $this->future->rTime()->advanceToLater($this->challenge->rTime()->current());
        }
    }

    private function runPolicyBGameRound(int $gameRound, bool $futureFirst, ?callable $afterRG1Callback): void
    {
        $this->syncSharedGameClock();
        $anchor = $this->challenge->rTime()->current();

        $dryRun = $this->planPolicyBRound($gameRound, $anchor);

        $order = $futureFirst ? ['future', 'challenge'] : ['challenge', 'future'];
        foreach ($order as $key) {
            $this->runJudgingUntilGameRound($key, $gameRound, $dryRun['meta'][$key], $anchor);
            $this->syncSharedGameClock();
        }

        // Align may have delayed the shared clock — re-plan from the final anchor.
        $commitAnchor = $this->challenge->rTime()->current();
        $plan = $this->planPolicyBRound($gameRound, $commitAnchor);

        $chGroup = $this->challenge->robotGame()->ensureRoundGroup($gameRound);
        $f8Group = $this->future->robotGame()->ensureRoundGroup($gameRound);

        $roundEnd = $commitAnchor;
        $futureEnd = $commitAnchor;
        foreach ($plan['events'] as $event) {
            $rg = $event['program'] === 'challenge'
                ? $this->challenge->robotGame()
                : $this->future->robotGame();
            $rg->activateGroup($event['program'] === 'challenge' ? $chGroup : $f8Group);
            $rg->writeMatchAt(
                $event['match'],
                $gameRound,
                $event['start'],
                allowRobotCheck: $rg->robotCheckEnabled(),
            );
            if ($event['program'] === 'future' && $event['end'] > $futureEnd) {
                $futureEnd = $event['end'];
            }
            if ($event['end'] > $roundEnd) {
                $roundEnd = clone $event['end'];
            }
        }

        if (! $roundEnd instanceof DateTime) {
            $roundEnd = DateTime::createFromInterface($roundEnd);
        }
        $this->challenge->rTime()->set($roundEnd);
        $this->future->rTime()->set($roundEnd);

        // After zip commit, refresh jEarliest from actual early-match ends.
        $this->refreshPolicyBJudgingEarliest($gameRound, $plan);
        $this->future->gameRoundFinished($gameRound, $futureEnd, $this->jEarliest['future']);

        $this->applyJointPostRoundBreak($gameRound);

        if ($gameRound === 1 && $afterRG1Callback !== null) {
            $afterRG1Callback($this->challenge->rTime());
            $this->future->rTime()->advanceToLater($this->challenge->rTime()->current());
        }
    }

    /**
     * @return array{
     *     events: list<array{program: string, index: int, start: DateTime, end: DateTime, match: array}>,
     *     meta: array<string, array{roundStart: ?DateTime, roundEnd: ?DateTime, starts: list<?DateTime>, protectedMatchStart: ?DateTime}>
     * }
     */
    private function planPolicyBRound(int $gameRound, \DateTimeInterface $anchor): array
    {
        $chMatches = $this->challenge->robotGame()->matchPlan()->entriesForRound($gameRound);
        $f8Matches = $this->future->robotGame()->matchPlan()->entriesForRound($gameRound);

        $scheduler = new PolicyBRoundScheduler;
        $plan = $scheduler->plan(
            $chMatches,
            $f8Matches,
            (int) $this->pp('r_tables'),
            (int) $this->pp('f8_fields'),
            $this->policyBMatchDuration('challenge', $gameRound),
            $this->policyBMatchDuration('future', $gameRound),
            (int) $this->pp('r_duration_next_start'),
            (int) $this->pp('f8_r_duration_next_start'),
            (int) $this->pp('f8_r_duration_next_start'),
            (bool) $this->pp('c+f8_future_first', false),
            $anchor,
        );

        return $plan;
    }

    /**
     * @param  array{roundStart: ?DateTime, roundEnd: ?DateTime, starts: list<?DateTime>, protectedMatchStart: ?DateTime}|null  $roundMeta
     */
    private function runJudgingUntilGameRound(
        string $key,
        int $gameRound,
        ?array $roundMeta = null,
        ?\DateTimeInterface $sharedAnchor = null,
    ): void {
        $prog = $this->program($key);
        $max = $this->judgingRoundCount($key);

        while ($this->nextJudgingBlock[$key] <= $max) {
            $block = $this->nextJudgingBlock[$key];
            $mapped = $prog->gameRoundForJudgingBlock($block);
            if ($mapped > $gameRound) {
                return; // this round has no judging
            }

            $timing = null;
            if ($roundMeta !== null && $sharedAnchor !== null && $mapped === $gameRound) {
                $timing = $this->policyBTimingForBlock($key, $block, $roundMeta, $sharedAnchor, $gameRound);
            }

            $prog->runJudgingBlock(
                $block,
                $this->jEarliest[$key],
                $this->teamOffset[$key],
                $timing
            );
            $this->nextJudgingBlock[$key]++;

            if ($mapped === $gameRound) {
                return;
            }
        }
    }

    /**
     * @param  array{roundStart: ?DateTime, roundEnd: ?DateTime, starts: list<?DateTime>, protectedMatchStart: ?DateTime}  $roundMeta
     * @return array{rT2MMinutes: int, rA4JMinutes: int}
     */
    private function policyBTimingForBlock(
        string $key,
        int $block,
        array $roundMeta,
        \DateTimeInterface $sharedAnchor,
        int $gameRound,
    ): array {
        $prog = $this->program($key);
        $protectedIndex = $prog->protectedMatchIndexForBlock($block);
        $meta = PolicyBRoundScheduler::withProtectedMatch($roundMeta, $protectedIndex);

        $protected = $meta['protectedMatchStart'] ?? $meta['roundStart'] ?? $sharedAnchor;
        $arrive = DateTime::createFromInterface($protected);
        $check = $this->policyBCheckMinutes($key);
        if ($check > 0) {
            $arrive->modify("-{$check} minutes");
        }
        $rT2M = PolicyBRoundScheduler::minutesBetween($sharedAnchor, $arrive);

        $jRounds = $key === 'challenge' ? (int) $this->pp('j_rounds') : (int) $this->pp('f8_j_rounds');
        if (self::policyBChallengeCompressSkipsAlign($key, $block, $jRounds)) {
            return ['rT2MMinutes' => $rT2M, 'rA4JMinutes' => 0];
        }

        $earlyIdx = $prog->earlyMatchesForNextJudging() - 1;
        $duration = $this->policyBMatchDuration($key, $gameRound);
        $transfer = $key === 'challenge'
            ? (int) $this->pp('c_duration_transfer')
            : (int) $this->pp('f8_duration_transfer');

        $earlyStart = $meta['starts'][$earlyIdx] ?? $meta['roundStart'] ?? $sharedAnchor;
        $earlyEnd = DateTime::createFromInterface($earlyStart);
        $earlyEnd->modify("+{$duration} minutes");
        $rA4J = PolicyBRoundScheduler::minutesBetween($sharedAnchor, $earlyEnd) + $transfer;

        return ['rT2MMinutes' => $rT2M, 'rA4JMinutes' => $rA4J];
    }

    /**
     * @param  array{events: list<array{program: string, index: int, start: DateTime, end: DateTime, match: array}>, meta: array<string, mixed>}  $plan
     */
    private function refreshPolicyBJudgingEarliest(int $gameRound, array $plan): void
    {
        foreach (['challenge', 'future'] as $key) {
            $prog = $this->program($key);
            $block = $this->nextJudgingBlock[$key] - 1;
            if ($block < 1) {
                continue;
            }
            if ($prog->gameRoundForJudgingBlock($block) !== $gameRound) {
                continue;
            }

            $jRounds = $key === 'challenge' ? (int) $this->pp('j_rounds') : (int) $this->pp('f8_j_rounds');
            if (self::policyBChallengeCompressSkipsAlign($key, $block, $jRounds)) {
                continue;
            }

            $earlyIdx = $prog->earlyMatchesForNextJudging() - 1;
            $duration = $this->policyBMatchDuration($key, $gameRound);
            $transfer = $key === 'challenge'
                ? (int) $this->pp('c_duration_transfer')
                : (int) $this->pp('f8_duration_transfer');

            $starts = $plan['meta'][$key]['starts'] ?? [];
            $earlyStart = $starts[$earlyIdx] ?? $plan['meta'][$key]['roundStart'] ?? null;
            if ($earlyStart === null) {
                continue;
            }

            $earliest = DateTime::createFromInterface($earlyStart);
            $earliest->modify('+'.($duration + $transfer).' minutes');
            $this->jEarliest[$key]->set($earliest);
        }
    }

    private function program(string $key): ChallengeGenerator|Future8Generator
    {
        return $key === 'challenge' ? $this->challenge : $this->future;
    }

    /** Challenge 5+ judging: block 2 has no robot game. Future has a game round for every judging block — never skip. */
    public static function policyBChallengeCompressSkipsAlign(string $key, int $block, int $judgingRounds): bool
    {
        return $key === 'challenge' && $judgingRounds > 4 && $block === 2;
    }

    private function policyBMatchDuration(string $key, int $gameRound): int
    {
        $isTest = $gameRound === 0;
        if ($key === 'challenge') {
            return (int) $this->pp($isTest ? 'r_duration_test_match' : 'r_duration_match');
        }

        return $isTest
            ? (int) $this->pp('f8_r_duration_test_match')
            : $this->future->robotGame()->scoringMatchDuration();
    }

    private function policyBCheckMinutes(string $key): int
    {
        $rg = $this->program($key)->robotGame();

        return $rg->robotCheckEnabled() ? $rg->checkDuration() : 0;
    }

    private function judgingRoundCount(string $key): int
    {
        return $this->program($key)->judgingRoundCount();
    }

    private function finishRemainingJudging(string $key): void
    {
        $prog = $this->program($key);
        $max = $this->judgingRoundCount($key);

        while ($this->nextJudgingBlock[$key] <= $max) {
            $block = $this->nextJudgingBlock[$key];
            $prog->runJudgingBlock(
                $block,
                $this->jEarliest[$key],
                $this->teamOffset[$key]
            );
            $this->nextJudgingBlock[$key]++;
        }
    }

    private function writeTestRoundParallel(): void
    {
        $chStart = $this->challenge->rTime()->current();
        $f8Start = $this->future->rTime()->current();
        $start = $chStart > $f8Start ? $chStart : $f8Start;

        // jEarliest was computed from each program's rTime at judging block 1.
        // Shared TR start may be later (Challenge/Future align); slide earliest by that delay.
        $this->shiftJudgingEarliestToSharedTrStart('challenge', $chStart, $start);
        $this->shiftJudgingEarliestToSharedTrStart('future', $f8Start, $start);

        $this->challenge->rTime()->set($start);
        $this->future->rTime()->set($start);

        $this->challenge->writeGameRound(0);
        $chEnd = $this->challenge->rTime()->current();

        $this->future->rTime()->set($start);
        $this->future->writeGameRound(0, false);
        $this->future->gameRoundFinished(0, $this->future->rTime()->current(), $this->jEarliest['future']);
        $this->future->applyPostRoundBreak(0);
        $f8End = $this->future->rTime()->current();

        $end = $chEnd > $f8End ? $chEnd : $f8End;
        $this->challenge->rTime()->set($end);
        $this->future->rTime()->set($end);
    }

    private function shiftJudgingEarliestToSharedTrStart(string $key, DateTime $plannedStart, DateTime $sharedStart): void
    {
        $delay = PolicyBRoundScheduler::minutesBetween($plannedStart, $sharedStart);
        if ($delay > 0) {
            $this->jEarliest[$key]->addMinutes($delay);
        }
    }

    private function syncSharedGameClock(): void
    {
        $ch = $this->challenge->rTime()->current();
        $f8 = $this->future->rTime()->current();
        $later = $ch > $f8 ? $ch : $f8;
        $this->challenge->rTime()->set($later);
        $this->future->rTime()->set($later);
    }

    /**
     * Pause on the shared game timeline when Policy A flips from one program’s
     * full round matches to the other’s (c+f8_duration_flip_after_round).
     */
    private function applyFlipPause(): void
    {
        $minutes = (int) ($this->pp('g_finale', false)
            ? $this->pp('f_duration_flip')
            : $this->pp('c+f8_duration_flip_after_round', 0));
        if ($minutes <= 0) {
            return;
        }

        $this->syncSharedGameClock();
        $this->challenge->rTime()->addMinutes($minutes);
        $this->future->rTime()->set($this->challenge->rTime()->current());
    }

    /**
     * One shared pause after both programs' matches for this round.
     * Challenge applies first (sets integrated Explore rg1End / afternoon hole);
     * Future applies from the same match-end so the longer lunch/break wins.
     */
    private function applyJointPostRoundBreak(int $gameRound): void
    {
        $matchEnd = $this->challenge->rTime()->current();
        if ($this->future->rTime()->current() > $matchEnd) {
            $matchEnd = $this->future->rTime()->current();
        }

        if ($this->pp('g_finale', false) && $gameRound < Finale::CHALLENGE_GAME_ROUNDS) {
            // Finale: the next program's round follows after the same short pause as within a round.
            $this->challenge->rTime()->set($matchEnd);
            $this->future->rTime()->set($matchEnd);
            $this->applyFlipPause();

            return;
        }

        $this->challenge->rTime()->set($matchEnd);
        $this->challenge->applyPostRoundBreak($gameRound);
        $chEnd = $this->challenge->rTime()->current();

        $this->future->rTime()->set($matchEnd);
        $this->future->applyPostRoundBreak($gameRound);
        $f8End = $this->future->rTime()->current();

        $end = $chEnd > $f8End ? $chEnd : $f8End;
        $this->challenge->rTime()->set($end);
        $this->future->rTime()->set($end);
    }
}

<?php

namespace App\Scor;

use App\Models\Event;
use App\Models\User;
use App\Services\RoundAutoRelease;
use App\Support\FutureRounds;
use App\Support\PlanParameter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Future Spiel results for the carousel, round by round.
 * Only rounds released in the Cockpit are shown, and only sheets confirmed by referee and team count.
 * With the automatic release on, finished rounds are released when they are read.
 * Every round is listed, so the table keeps its columns; points come with the release.
 * The points of the last round are never shown. Average and rank follow the released rounds; a missing sheet counts as 0.
 */
final class ScorPublicGame
{
    public function __construct(
        private ScorSheetService $sheets,
        private RoundAutoRelease $autoRelease,
    ) {}

    /**
     * @return array{rounds: list<array{round: int, label: string, visible: bool}>}
     */
    public function rounds(int $eventId): array
    {
        $visible = $this->visibleRounds($eventId);

        return [
            'rounds' => array_map(
                fn (array $round) => $round + ['visible' => in_array($round['round'], $visible, true)],
                $this->sheets->scoringRounds($eventId),
            ),
        ];
    }

    /**
     * Rounds the Cockpit in FLOW offers: all but the last one.
     *
     * @return array{rounds: list<array{round: int, label: string, visible: bool}>, only_last: bool}
     */
    public function roundsBeforeLast(int $eventId): array
    {
        $rounds = $this->rounds($eventId)['rounds'];

        return ['rounds' => array_slice($rounds, 0, -1), 'only_last' => count($rounds) === 1];
    }

    /**
     * Releases a round by hand or takes it back. A round taken back is left alone by the automatic release.
     * The last round is not released here.
     *
     * @return array{rounds: list<array{round: int, label: string, visible: bool}>, only_last: bool}
     */
    public function setRound(int $eventId, int $round, bool $visible): array
    {
        if (!$this->isReady()) {
            throw new ScorAccessException('Die Freigabe der Runden ist noch nicht eingerichtet.', 503);
        }

        $offered = array_slice(array_column($this->sheets->scoringRounds($eventId), 'round'), 0, -1);
        if (in_array($round, $offered, true)) {
            $this->change($eventId, fn (array $stored) => array_merge(
                array_filter($stored, fn (int $other) => abs($other) !== $round),
                [$visible ? $round : -$round],
            ));
        }

        return $this->roundsBeforeLast($eventId);
    }

    /**
     * @return array{event: array{id: int, name: mixed}, rounds: list<array{round: int, label: string, visible: bool}>, teams: list<array<string, mixed>>}
     */
    public function game(int $eventId): array
    {
        $user = new User;
        $user->id = 0;
        $results = $this->sheets->results($user, $eventId, public: true);

        $visible = $this->visibleRounds($eventId);
        $planned = $results['rounds'] ?: $this->roundsFromParameters($eventId);
        $last = (int) (end($planned)['round'] ?? 0);
        $rounds = array_map(
            fn (array $round) => $round + [
                'visible' => (int) $round['round'] !== $last && in_array((int) $round['round'], $visible, true),
            ],
            $planned,
        );
        $released = count(array_filter(array_column($rounds, 'visible')));

        $rows = [];
        foreach ($results['teams'] as $team) {
            $byRound = [];
            foreach ($team['rounds'] as $cell) {
                if ($cell !== null && $cell['confirmed']) {
                    $byRound[(int) $cell['round']] = (int) $cell['points'];
                }
            }
            $points = array_map(fn (array $round) => $round['visible'] ? $byRound[(int) $round['round']] ?? null : null, $rounds);
            $rows[] = [
                'id' => (int) $team['id'],
                'number' => $team['number'],
                'name' => $team['name'],
                'points' => $points,
                'average' => $released === 0 ? 0.0 : (float) array_sum(array_filter($points)) / $released,
            ];
        }

        usort($rows, function (array $a, array $b): int {
            if ($a['average'] !== $b['average']) {
                return $b['average'] <=> $a['average'];
            }

            return (int) $a['number'] <=> (int) $b['number'];
        });
        foreach ($rows as $index => &$row) {
            $row['rank'] = $index > 0 && $row['average'] === $rows[$index - 1]['average']
                ? $rows[$index - 1]['rank']
                : $index + 1;
        }
        unset($row);

        return [
            'event' => $results['event'],
            'rounds' => $rounds,
            'teams' => $released === 0 ? [] : $rows,
        ];
    }

    /**
     * Rounds the generator will create, for a plan that has no matches yet.
     *
     * @return list<array{round: int, label: string}>
     */
    private function roundsFromParameters(int $eventId): array
    {
        $planId = DB::table('plan')->where('event', $eventId)->orderByDesc('id')->value('id');
        if (!$planId) {
            return [];
        }

        return array_map(
            fn (int $round) => ['round' => $round, 'label' => 'Runde '.$round],
            range(1, FutureRounds::fromParams(PlanParameter::load((int) $planId))),
        );
    }

    /** Nothing released, nothing hidden by hand. The last round keeps its state. */
    public function resetRoundsBeforeLast(int $eventId): void
    {
        if (!$this->isReady()) {
            return;
        }
        $known = array_column($this->sheets->scoringRounds($eventId), 'round');
        $last = end($known);
        $this->change($eventId, fn (array $stored) => array_filter($stored, fn (int $round) => $round === $last));
    }

    public function forgetHiddenRounds(int $eventId): void
    {
        if ($this->isReady()) {
            $this->change($eventId, fn (array $stored) => array_filter($stored, fn (int $round) => $round > 0));
        }
    }

    /**
     * @return list<int>
     */
    private function visibleRounds(int $eventId): array
    {
        if (!$this->isReady()) {
            return [];
        }
        $stored = $this->decode(DB::table('scor_event')->where('event', $eventId)->value('public_rounds'));
        $event = Event::query()->without('programs')->find($eventId);
        $due = $event
            ? $this->autoRelease->future($event, array_column($this->sheets->scoringRounds($eventId), 'round'))
            : [];
        $open = fn (array $stored) => array_filter($due, fn (int $round) => !in_array($round, array_map('abs', $stored), true));
        if ($open($stored) !== []) {
            $stored = $this->change($eventId, fn (array $stored) => array_merge($stored, $open($stored)));
        }

        return array_values(array_filter($stored, fn (int $round) => $round > 0));
    }

    private function isReady(): bool
    {
        return Schema::hasTable('scor_event') && Schema::hasColumn('scor_event', 'public_rounds');
    }

    /**
     * Stored list: 2 = round 2 is public, -2 = round 2 was taken back by hand.
     *
     * @param  callable(list<int>): array<int>  $change
     * @return list<int>
     */
    private function change(int $eventId, callable $change): array
    {
        return DB::transaction(function () use ($eventId, $change) {
            $row = DB::table('scor_event')->where('event', $eventId)->lockForUpdate()->first(['public_rounds']);
            $before = $this->decode($row?->public_rounds);
            $after = array_values(array_unique($change($before)));
            usort($after, fn (int $a, int $b) => abs($a) <=> abs($b));
            if ($after === $before) {
                return $before;
            }
            if ($row) {
                DB::table('scor_event')->where('event', $eventId)->update(['public_rounds' => json_encode($after)]);
            } else {
                DB::table('scor_event')->insert(['event' => $eventId, 'public_rounds' => json_encode($after)]);
            }

            return $after;
        });
    }

    /**
     * @return list<int>
     */
    private function decode(mixed $raw): array
    {
        $rounds = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($rounds) ? array_values(array_map('intval', $rounds)) : [];
    }
}

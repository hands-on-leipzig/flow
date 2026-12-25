<?php

namespace App\Services;

use App\Models\Event;

/**
 * Which rounds go public by themselves: every team has its score and at least one team
 * has a score in the next round. The last round has no next one and never goes public by itself.
 * A round taken back by hand stays hidden, see the callers.
 */
class RoundAutoRelease
{
    public function __construct(private RoundProgressService $progress) {}

    public function isOn(Event $event): bool
    {
        return (bool) ($event->results_auto_release ?? true);
    }

    /**
     * @param  array<string, array{done: int|null, total: int}>|null  $progress  already loaded numbers
     * @return list<string> keys as in contao_public_rounds
     */
    public function challenge(Event $event, ?array $progress = null): array
    {
        if (! $this->isOn($event)) {
            return [];
        }
        $progress ??= $this->progress->challenge($event);
        $order = array_values(array_filter(
            ['vr1', 'vr2', 'vr3', 'vf', 'hf'],
            fn (string $key) => ($progress[$key]['total'] ?? 0) > 0,
        ));

        return $this->due($order, $progress);
    }

    /**
     * @param  list<int>  $rounds  all scoring rounds in order
     * @return list<int>
     */
    public function future(Event $event, array $rounds): array
    {
        return $this->isOn($event) && count($rounds) > 1
            ? $this->due($rounds, $this->progress->future($event))
            : [];
    }

    /**
     * @template T of int|string
     *
     * @param  list<T>  $order
     * @param  array<T, array{done: int|null, total: int}>  $progress
     * @return list<T>
     */
    private function due(array $order, array $progress): array
    {
        $due = [];
        foreach ($order as $index => $round) {
            $next = $order[$index + 1] ?? null;
            $scores = $progress[$round] ?? null;
            if ($next !== null && isset($scores['done'])
                && $scores['done'] >= $scores['total']
                && ($progress[$next]['done'] ?? 0) > 0) {
                $due[] = $round;
            }
        }

        return $due;
    }
}

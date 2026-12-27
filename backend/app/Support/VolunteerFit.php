<?php

namespace App\Support;

/**
 * How well a team can fill the empty place of a match without being scored (odd team count).
 *
 * All times are minutes on one clock. The empty place counts from the start of its robot check or alliance
 * talk to the end of the match, and so do the matches of the team.
 */
final class VolunteerFit
{
    /** Own scored match of the round is over, enough time to the jury and to own matches. */
    public const OK = 'ok';

    /** Own scored match of the round is over, nothing overlaps, but the time is short. */
    public const TIGHT = 'tight';

    /** Nothing overlaps, but the own match of the round comes later: which one is scored? */
    public const LATER = 'later';

    /** Every team would be somewhere else at the same time. */
    public const NONE = 'none';

    private const ORDER = [self::OK => 0, self::TIGHT => 1, self::LATER => 2, self::NONE => 3];

    /**
     * @param  int  $transfer  minutes to the jury
     * @param  int  $reduced  minutes to own matches
     */
    public function __construct(private readonly int $transfer, private readonly int $reduced) {}

    /**
     * @param  array{0: int, 1: int}  $place  from, to
     * @param  list<array{0: int, 1: int}>  $jury
     * @param  array<int, array{0: int, 1: int}>  $matches  own matches by round, 0 = test round
     * @return array{fit: string, missing: int}  missing minutes
     */
    public function rate(array $place, int $round, array $jury, array $matches): array
    {
        $missing = 0;
        foreach ([[$jury, $this->transfer], [$matches, $this->reduced]] as [$busy, $needed]) {
            foreach ($busy as [$from, $to]) {
                $gap = max($from - $place[1], $place[0] - $to);
                if ($gap < 0) {
                    return ['fit' => self::NONE, 'missing' => $needed - $gap];
                }
                $missing = max($missing, $needed - $gap);
            }
        }

        // Nothing is scored in the test round, so the order does not matter there.
        $own = $matches[$round] ?? null;
        $fit = match (true) {
            $round > 0 && ($own === null || $own[1] > $place[0]) => self::LATER,
            $missing > 0 => self::TIGHT,
            default => self::OK,
        };

        return ['fit' => $fit, 'missing' => $missing];
    }

    /**
     * Smaller is better: the kind of fit first, then the missing minutes.
     *
     * @param  array{fit: string, missing: int}  $rating
     * @return array{0: int, 1: int}
     */
    public static function rank(array $rating): array
    {
        return [self::ORDER[$rating['fit']], $rating['missing']];
    }
}

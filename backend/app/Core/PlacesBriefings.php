<?php

namespace App\Core;

/**
 * A briefing sits at a signed distance to its opening: negative minutes before it, positive minutes after it.
 */
trait PlacesBriefings
{
    /**
     * Before the opening the briefing ends $gap minutes before $opensAt. After it, it starts $gap minutes
     * after the program's clock and moves that clock to its end.
     */
    private function placeBriefing(string $code, \DateTime $opensAt, TimeCursor $clock, int $duration, int $gap): void
    {
        if ($gap <= 0) {
            $this->placeBriefingBefore($code, $opensAt, $duration, -$gap);

            return;
        }

        $cursor = $clock->copy();
        $cursor->addMinutes($gap);
        $this->writer->insertActivity($code, $cursor, $duration);
        $clock->addMinutes($gap + $duration);
    }

    private function placeBriefingBefore(string $code, \DateTime $opensAt, int $duration, int $minutes): void
    {
        $cursor = new TimeCursor($opensAt);
        $cursor->subMinutes($duration + $minutes);
        $this->writer->insertActivity($code, $cursor, $duration);
    }
}

<?php

namespace App\Core;

/**
 * Challenge-shaped program that Core recipes drive (Challenge, or Future 8+ when Challenge is off).
 */
interface ChallengeShapedLead
{
    public function openingsAndBriefings(string $prefix): void;

    public function main(bool $explore = false, ?callable $afterRG1Callback = null): void;

    public function rTime(): TimeCursor;

    public function beginAfternoon(bool $skipResults = false): void;

    public function presentations(bool $skipReadyBefore = false, bool $skipReadyAfter = false): void;

    public function endAfternoon(bool $skipReady = false): void;

    public function awards(string $prefix): void;
}

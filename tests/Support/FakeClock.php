<?php

namespace CasSystem\LaravelClient\Tests\Support;

use CasSystem\LaravelClient\Support\Clock;

/**
 * Only sleeping and the CountingHasher move this clock forward.
 */
class FakeClock extends Clock
{
    public static $now = 0.0;

    public function now(): float
    {
        return self::$now;
    }

    public function sleep(float $seconds)
    {
        self::$now += max(0, $seconds);
    }
}

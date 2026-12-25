<?php

namespace CasSystem\LaravelClient\Support;

/**
 * @internal
 */
class Clock
{
    /**
     * Seconds. Only the difference between two readings means anything.
     */
    public function now(): float
    {
        return microtime(true);
    }

    public function sleep(float $seconds)
    {
        if ($seconds > 0) {
            usleep((int) ($seconds * 1000000));
        }
    }
}

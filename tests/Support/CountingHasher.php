<?php

namespace CasSystem\LaravelClient\Tests\Support;

use Illuminate\Hashing\BcryptHasher;

/**
 * Hashing is slow on purpose. This one moves the FakeClock: by one second for
 * its own cost of 6, by twice as much for each step above that. It also counts
 * the passwords that were checked.
 */
class CountingHasher extends BcryptHasher
{
    public static $checked = 0;

    /** @var callable|null Runs once, while a password is being checked. */
    public static $duringNextCheck;

    public function __construct()
    {
        parent::__construct(['rounds' => 6, 'verify' => true]);
    }

    public function make($value, array $options = [])
    {
        FakeClock::$now += 1;

        return parent::make($value, $options);
    }

    public function check($value, $hashedValue, array $options = [])
    {
        self::$checked++;
        $cost = password_get_info($hashedValue)['options']['cost'] ?? null;
        FakeClock::$now += $cost === null ? 0 : pow(2, $cost - 6);

        if ($callback = self::$duringNextCheck) {
            self::$duringNextCheck = null;
            $callback();
        }

        return parent::check($value, $hashedValue, $options);
    }
}

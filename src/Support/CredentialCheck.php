<?php

namespace CasSystem\LaravelClient\Support;

use Illuminate\Cache\FileStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Tells One System whether a password belongs to an account of this
 * application. Everybody can reach the endpoint, so guessing is slowed down.
 *
 * @internal
 */
class CredentialCheck
{
    /**
     * Every failure takes as long as this many new hashes. A stored hash that
     * costs two steps more than a new one takes four times as long.
     */
    const HASHES_PER_FAILURE = 6;

    private $limiter;
    private $accounts;
    private $clock;
    private $secondsToWait = 0;

    public function __construct(RateLimiter $limiter, LocalAccounts $accounts, Clock $clock)
    {
        $this->limiter = $limiter;
        $this->accounts = $accounts;
        $this->clock = $clock;
    }

    /**
     * The reply says "too often" only because of the name and the address that
     * were sent. If the limits of an account are reached, it looks like a wrong
     * password. Otherwise it would tell who has an account here.
     */
    public function passes(string $username, string $password, string $address): bool
    {
        $start = $this->clock->now();
        $network = $this->network($address);
        $config = config('cas-client.credential_check', []);
        $perName = $config['max_failures'] ?? 5;

        $limits = [
            $this->counter('name', strtolower($username), $network) => $perName,
            $this->counter('address', $network) => $config['max_failures_per_address'] ?? 50,
        ];

        if ($full = $this->count($limits)) {
            $this->secondsToWait = max(1, $this->limiter->availableIn($full));

            return false;
        }

        if ($account = $this->find($username)) {
            $id = $account->getKey();
            $limitsOfAccount = [
                $this->counter('account', $id, $network) => $perName,
                $this->counter('account', $id) => $config['max_failures_per_account'] ?? 20,
            ];

            if (! $this->count($limitsOfAccount) && $this->matches($account, $password)) {
                $this->oneAtATime(function () use ($limits, $limitsOfAccount) {
                    $this->giveBack(array_keys($limits + $limitsOfAccount));
                    $this->limiter->clear(key($limits));
                    $this->limiter->clear(key($limitsOfAccount));
                });

                return true;
            }
        }

        $this->waitUntilFailuresAreOver($start);

        return false;
    }

    /**
     * Seconds until the next attempt, if there have been too many. Otherwise 0.
     */
    public function secondsToWait(): int
    {
        return $this->secondsToWait;
    }

    private function counter(...$about): string
    {
        return 'cas_credentials_' . hash('sha256', implode('|', $about));
    }

    /**
     * Count an attempt before the password is checked, and decide on the value
     * after that. So guesses that are sent at the same time count as well.
     *
     * @param array $limits Counter => attempts that it allows
     * @return string|null The counter that is full. Then none of them has counted.
     */
    private function count(array $limits): ?string
    {
        return $this->oneAtATime(function () use ($limits) {
            $seconds = (int) config('cas-client.credential_check.decay_seconds', 900);
            $counted = [];

            foreach ($limits as $counter => $limit) {
                // tooManyAttempts() also restarts a counter whose time is over.
                if ($this->limiter->tooManyAttempts($counter, $limit) || $this->limiter->hit($counter, $seconds) > $limit) {
                    $this->giveBack($counted);

                    return $counter;
                }

                $counted[] = $counter;
            }

            return null;
        });
    }

    /**
     * The file cache of Laravel reads a number and writes it back in two steps.
     * All other stores count in one step.
     */
    private function oneAtATime(callable $action)
    {
        $store = Cache::store(config('cache.limiter'))->getStore();

        if (! $store instanceof FileStore) {
            return $action();
        }

        @mkdir($store->getDirectory(), 0777, true);
        $file = fopen($store->getDirectory() . '/cas_credentials.lock', 'c');
        flock($file, LOCK_EX);

        try {
            return $action();
        } finally {
            fclose($file);
        }
    }

    private function giveBack(array $counters)
    {
        foreach ($counters as $counter) {
            // If its time is over, lowering it would start one that never ends.
            if ($this->limiter->attempts($counter) > 0) {
                Cache::store(config('cache.limiter'))->decrement($counter);
            }
        }
    }

    private function matches($account, string $password): bool
    {
        try {
            $hash = (string) $account->password;

            return $hash !== '' && Hash::check($password, $hash);
        } catch (\Throwable $e) {
            // Laravel throws if the hash was made with another algorithm.
            EventLog::error('A stored password could not be checked', $e);

            return false;
        }
    }

    /**
     * Otherwise the time would tell who has an account here.
     */
    private function waitUntilFailuresAreOver(float $start)
    {
        $before = $this->clock->now();
        Hash::make('shows how long a hash takes on this server');
        $duration = self::HASHES_PER_FAILURE * ($this->clock->now() - $before);

        // Never longer than that, even if somebody sets the clock back.
        $this->clock->sleep(min($duration, $start + $duration - $this->clock->now()));
    }

    private function find(string $username)
    {
        // A person can call themselves "victim@example.com". Never let a name
        // stand for the address of somebody else.
        if (strpos($username, '@') !== false) {
            return $this->accounts->findByEmail($username);
        }

        if (trim($username) === '') {
            return null;
        }

        $accounts = $this->accounts->query()
            ->where('email', $username)
            ->orWhere('name', $username)
            ->limit(2)
            ->get();

        return $accounts->count() === 1 ? $accounts->first() : null;
    }

    /**
     * An IPv6 connection usually comes with 2^64 addresses, which count as one.
     */
    private function network(string $address): string
    {
        $bytes = (string) @inet_pton($address);

        if (strlen($bytes) !== 16) {
            return $address;
        }

        // ::ffff:192.0.2.1 is the IPv4 address 192.0.2.1.
        if (strpos($bytes, str_repeat("\0", 10) . "\xff\xff") === 0) {
            return inet_ntop(substr($bytes, 12));
        }

        return inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8));
    }
}

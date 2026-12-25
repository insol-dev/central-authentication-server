<?php

namespace CasSystem\LaravelClient\Support;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Remembers for a while whose token it was. Off by default. Entries are named
 * after the SHA-256 of the token; the token itself is not stored.
 *
 * @internal
 */
class UserCache
{
    private $enabled;
    private $ttl;
    private $prefix;
    private $maxEntries;

    public function __construct(array $config)
    {
        // A configuration that was published by an older version always says
        // "enabled", because that was the default and had no effect. It has no
        // max_entries. An update must not switch the cache on.
        $this->enabled = ! empty($config['enabled']) && ! empty($config['max_entries']);

        if ($this->enabled) {
            $this->ttl = (int) ($config['ttl'] ?? 3600);
            $this->prefix = $config['prefix'] ?? 'cas_';
            $this->maxEntries = (int) $config['max_entries'];
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public static function key(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The user of a token that arrived in an Authorization header.
     *
     * A token from anywhere else does not count: it was part of a URL, so
     * others may know it.
     */
    public function userOfBearerToken(string $key): ?array
    {
        $entry = $this->read($key);

        return $entry && $entry['bearer'] ? $entry['user'] : null;
    }

    /**
     * The user of any token that was validated.
     */
    public function user(string $key): ?array
    {
        $entry = $this->read($key);

        return $entry ? $entry['user'] : null;
    }

    public function put(string $key, array $user, bool $bearer = false)
    {
        $this->attempt(function () use ($key, $user, $bearer) {
            $this->updateList(function (array $list) use ($key) {
                unset($list[$key]);

                return $list + [$key => Carbon::now()->getTimestamp() + $this->ttl];
            });

            Cache::put($this->entryName($key), ['user' => $user, 'bearer' => $bearer], $this->ttl);
        });
    }

    public function forget(string $key)
    {
        $this->attempt(function () use ($key) {
            Cache::forget($this->entryName($key));

            $this->updateList(function (array $list) use ($key) {
                unset($list[$key]);

                return $list;
            });
        });
    }

    /**
     * Run $action while no other request runs one with the same name, as far as
     * the cache store is able to do that.
     */
    public function oneAtATime(string $name, callable $action)
    {
        $lock = $this->lock($name);

        try {
            return $action();
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    private function lock(string $name)
    {
        try {
            if ($this->enabled && Cache::getStore() instanceof LockProvider) {
                $lock = Cache::lock($this->prefix . 'lock_' . $name, 10);
                $lock->block(5);

                return $lock;
            }
        } catch (\Throwable $e) {
            // Busy for too long, out of order, or the table for locks is missing.
        }

        return null;
    }

    private function read(string $key): ?array
    {
        return $this->attempt(function () use ($key) {
            return Cache::get($this->entryName($key));
        });
    }

    private function entryName(string $key): string
    {
        return $this->prefix . 'user_' . $key;
    }

    /**
     * A cache that is off or out of order must not stop a sign-in.
     */
    private function attempt(callable $action)
    {
        if (! $this->enabled) {
            return null;
        }

        try {
            return $action();
        } catch (\Throwable $e) {
            EventLog::error('The cache of the CAS client does not work', $e);

            return null;
        }
    }

    /**
     * Some stores keep expired entries on disk and none limits their number, so
     * there is a list of all entries (name => time of expiry, oldest first).
     */
    private function updateList(callable $change)
    {
        $this->oneAtATime('users', function () use ($change) {
            $listName = $this->prefix . 'users';
            $list = $change(Cache::get($listName, []));

            $valid = array_filter($list, function ($expiry) {
                return $expiry > Carbon::now()->getTimestamp();
            });
            $kept = array_slice($valid, -$this->maxEntries, null, true);

            foreach (array_diff_key($list, $kept) as $key => $expiry) {
                Cache::forget($this->entryName($key));
            }

            $kept ? Cache::forever($listName, $kept) : Cache::forget($listName);
        });
    }
}

<?php

namespace CasSystem\LaravelClient\Tests\Support;

use Illuminate\Cache\ArrayStore;

/**
 * A cache whose server is down: every command fails.
 */
class BrokenStore extends ArrayStore
{
    public function get($key)
    {
        $this->fail();
    }

    public function put($key, $value, $seconds)
    {
        $this->fail();
    }

    public function increment($key, $value = 1)
    {
        $this->fail();
    }

    public function forever($key, $value)
    {
        $this->fail();
    }

    public function forget($key)
    {
        $this->fail();
    }

    public function lock($name, $seconds = 0, $owner = null)
    {
        $this->fail();
    }

    private function fail()
    {
        throw new \RuntimeException('Connection refused');
    }
}

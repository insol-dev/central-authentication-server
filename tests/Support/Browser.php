<?php

namespace CasSystem\LaravelClient\Tests\Support;

use CasSystem\LaravelClient\Tests\TestCase;

/**
 * One visitor with their own cookies. Every request runs in a new application,
 * as with PHP-FPM, so only what is really stored survives between requests.
 */
final class Browser
{
    private $test;
    private $cookies = [];
    private $server = [];

    public function __construct(TestCase $test)
    {
        $this->test = $test;
    }

    public function from(string $address): self
    {
        $this->server['REMOTE_ADDR'] = $address;

        return $this;
    }

    public function get(string $uri, array $headers = [])
    {
        return $this->send('GET', $uri, [], $headers);
    }

    public function getJson(string $uri, array $headers = [])
    {
        return $this->send('GET', $uri, [], $headers + ['Accept' => 'application/json']);
    }

    public function post(string $uri, array $data = [], array $headers = [])
    {
        return $this->send('POST', $uri, $data, $headers);
    }

    public function postJson(string $uri, array $data, array $headers = [])
    {
        return $this->send('POST', $uri, [], $headers + ['Content-Type' => 'application/json'], json_encode($data));
    }

    private function send(string $method, string $uri, array $data, array $headers, ?string $content = null)
    {
        $server = $this->server;

        foreach ($headers as $name => $value) {
            $name = strtoupper(str_replace('-', '_', $name));
            $server[$name === 'CONTENT_TYPE' ? $name : 'HTTP_' . $name] = $value;
        }

        $response = $this->test->handleInNewApplication($method, $uri, $data, $this->cookies, $server, $content);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = $cookie->getValue();
            }
        }

        return $response;
    }
}

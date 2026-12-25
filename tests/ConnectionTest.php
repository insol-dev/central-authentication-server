<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Facades\CasClient;
use CasSystem\LaravelClient\Services\CasAuthService;
use CasSystem\LaravelClient\Tests\Support\StubCasServer;
use CasSystem\LaravelClient\Tests\Support\TlsServer;

/**
 * Requests to One System carry the client secret and a token.
 */
class ConnectionTest extends TestCase
{
    /**
     * With http:// in CAS_SERVER_URL, a server that redirects to https:// would
     * get the secret without encryption at every sign-in.
     */
    public function test_a_redirect_is_not_followed()
    {
        $otherHost = str_replace('127.0.0.1', 'localhost', $this->server()->url());

        foreach ([301, 302, 303, 307, 308] as $status) {
            $token = $this->server()->issueTokenWithReply($status, '', ['Location: ' . $otherHost . '/elsewhere?token=plugh']);

            $this->assertNull(CasClient::validateToken($token), (string) $status);
        }

        $this->assertCount(0, $this->server()->requests('/elsewhere'));
        $this->assertSame(5, substr_count($this->log(), 'CAS_SERVER_URL'));
        $this->assertSame(5, substr_count($this->log(), '"target":"' . $otherHost . '"'));
        $this->assertStringNotContainsString('elsewhere', $this->log());
        $this->assertStringNotContainsString('plugh', $this->log());
    }

    public function test_the_log_names_the_target_of_every_kind_of_redirect()
    {
        $targets = [
            '/login?next=plugh' => $this->server()->url(),
            '//sso.example.com/plugh' => 'http://sso.example.com',
            'https://user:plugh@sso.example.com/' => 'https://sso.example.com',
            'https:///plugh' => 'unknown',
            '' => 'unknown',
        ];

        foreach ($targets as $location => $target) {
            file_put_contents($this->basePath . '/storage/logs/laravel.log', '');
            CasClient::validateToken($this->server()->issueTokenWithReply(302, '', ['Location: ' . $location]));

            $this->assertStringContainsString('"target":"' . $target . '"', $this->log(), $location);
            $this->assertStringNotContainsString('plugh', $this->log());
        }
    }

    public function test_the_certificate_of_the_server_is_checked()
    {
        if (! extension_loaded('openssl')) {
            $this->markTestSkipped('Needs the openssl extension.');
        }

        $server = new TlsServer();

        try {
            $this->configure(['cas-client.server_url' => $server->url()]);
            $this->assertNull(CasClient::validateToken('a.b.c'));

            // The certificate is the only thing wrong with this server.
            $this->configure(['cas-client.verify_ssl' => false]);
            $this->assertSame('jane', CasClient::validateToken('a.b.c')['username']);
        } finally {
            $server->stop();
        }
    }

    public function test_every_request_has_a_time_limit()
    {
        // The second comes from "CAS_TIMEOUT=" in .env. Zero would mean no limit.
        $limits = [[null, 30], ['', 30], [0, 30], ['0', 30], [-1, 30], ['soon', 30], ['5', 5], [2.5, 2.5]];

        foreach ($limits as list($setting, $limit)) {
            $service = new class(['timeout' => $setting] + config('cas-client')) extends CasAuthService {
                public function timeLimit()
                {
                    return $this->httpClient->getConfig('timeout');
                }
            };

            $this->assertEquals($limit, $service->timeLimit(), var_export($setting, true));
        }
    }

    public function test_a_server_that_does_not_answer_is_given_up()
    {
        // Accepts connections and never says anything.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->configure(['cas-client.server_url' => 'http://' . stream_socket_get_name($server, false), 'cas-client.timeout' => 0.3]);

        $start = microtime(true);

        $this->assertNull(CasClient::validateToken('a.b.c'));
        $this->assertNull(CasClient::generateSSOToken('jane'));
        $this->assertFalse(CasClient::logout());
        $this->assertLessThan(10, microtime(true) - $start);
    }
}

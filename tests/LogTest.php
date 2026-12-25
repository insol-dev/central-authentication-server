<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Facades\CasClient;
use CasSystem\LaravelClient\Tests\Support\StubCasServer;
use Illuminate\Support\Facades\Schema;

class LogTest extends TestCase
{
    public function test_a_sign_in_leaves_no_personal_data_in_the_log()
    {
        $token = $this->server()->issueToken();
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $token);
        $browser->get('/cas/callback?token=' . $token);
        $browser->get('/private');
        $browser->post('/cas/logout');

        $this->assertLogIsClean($token);
    }

    public function test_failures_leave_a_status_code_and_nothing_else()
    {
        $token = $this->server()->issueTokenWithReply(500, '{"error":"Boom","user":{"username":"jane","email":"jane@example.com"}}');
        CasClient::validateToken($token);

        $this->assertStringContainsString('500', $this->log());
        $this->assertStringNotContainsString('Boom', $this->log());
        $this->assertLogIsClean($token);
    }

    public function test_a_server_that_cannot_be_reached_is_logged_by_error_class()
    {
        $this->configure(['cas-client.server_url' => StubCasServer::unreachableUrl()]);

        $this->assertNull(CasClient::validateToken('eyJhbGciOiJIUzI1NiJ9.payload.signature'));
        $this->assertNull(CasClient::generateSSOToken('jane'));
        $this->assertFalse(CasClient::logout('eyJhbGciOiJIUzI1NiJ9.payload.signature'));

        $this->assertStringContainsString('ConnectException', $this->log());
        $this->assertLogIsClean('eyJhbGciOiJIUzI1NiJ9.payload.signature');
    }

    public function test_a_wrong_client_secret_does_not_reach_the_log()
    {
        $this->configure(['cas-client.client_secret' => 'another-secret-plugh']);
        $token = $this->server()->issueToken();

        CasClient::validateToken($token);
        CasClient::generateSSOToken('jane');

        $this->assertStringContainsString('401', $this->log());
        $this->assertStringNotContainsString('plugh', $this->log());
        $this->assertLogIsClean($token);
    }

    public function test_a_failed_local_login_leaves_the_error_class_only()
    {
        Schema::drop('users');
        $token = $this->server()->issueToken();

        $this->browser()->get('/cas/callback?token=' . $token);
        $this->browser()->postJson('/auth/validate', ['username' => 'jane@example.com', 'password' => 'correct horse']);

        $this->assertStringContainsString('QueryException', $this->log());
        $this->assertStringNotContainsString('correct horse', $this->log());
        $this->assertStringNotContainsString('select *', $this->log());
        $this->assertLogIsClean($token);
    }

    public function test_logging_can_be_switched_off()
    {
        $this->configure(['cas-client.logging.enabled' => false]);

        $this->browser()->get('/cas/callback?token=' . $this->server()->issueToken());
        $this->browser()->get('/cas/callback?token=used');
        $this->browser()->get('/private?token=a.b.c');
        Schema::drop('users');
        $this->browser()->get('/cas/callback?token=' . $this->server()->issueToken());

        $this->assertSame('', $this->log());
    }

    private function assertLogIsClean(string $token)
    {
        $log = $this->log();

        $this->assertStringNotContainsString($token, $log);
        $this->assertStringNotContainsString(substr($token, 0, 10), $log, 'Part of the token');
        $this->assertStringNotContainsString(StubCasServer::CLIENT_SECRET, $log);
        $this->assertStringNotContainsString('jane', $log);
        $this->assertStringNotContainsString('#0 ', $log, 'A stack trace');
    }
}

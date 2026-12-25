<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Facades\CasClient;
use CasSystem\LaravelClient\Tests\Support\StubCasServer;

/**
 * A config/cas-client.php that was published by an older version stays in place
 * after an update. It has none of the new options and turns the cache on.
 */
class OldConfigTest extends TestCase
{
    protected $published = 'config-published-by-1.0.5.php';
    protected $defaultModel = 'App\Models\User';

    protected function setUp(): void
    {
        parent::setUp();

        $published = require __DIR__ . '/Fixtures/' . $this->published;

        $this->configure([
            'cas-client' => array_merge(require __DIR__ . '/../config/cas-client.php', $published, [
                'server_url' => $this->server()->url(),
                'client_id' => StubCasServer::CLIENT_ID,
                'client_secret' => StubCasServer::CLIENT_SECRET,
                'callback_url' => 'http://localhost/cas/callback',
            ]),
        ]);
    }

    public function test_it_is_the_old_configuration()
    {
        $this->assertTrue(config('cas-client.cache.enabled'));
        $this->assertSame('default-signature-secret', config('cas-client.signature_secret'));
        $this->assertSame($this->defaultModel, config('cas-client.user.model'));
        $this->assertNull(config('cas-client.cache.max_entries'));
    }

    public function test_signing_in_and_out_works_and_leaves_nothing_behind()
    {
        $token = $this->server()->issueToken();
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $token)->assertRedirect('http://localhost/dashboard');
        $this->assertSignedIn($browser);

        $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(401);
        $this->assertNotOnDisk($token);
        $this->assertSame([], $this->cachedValues());

        $browser->post('/cas/logout');
        $this->assertSignedOut($browser);
    }

    /**
     * Nobody chose "enabled": it was the default and had no effect.
     */
    public function test_an_update_does_not_switch_the_cache_on()
    {
        $token = $this->server()->issueToken();

        $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(200);
        $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(401);

        $this->assertNotNull(CasClient::validateToken($token = $this->server()->issueToken()));
        $this->assertNull(CasClient::getUserFromToken($token));
    }

    public function test_the_known_secret_is_not_used()
    {
        $this->browser()->get('/cas/callback?token=' . $this->server()->issueToken());

        $this->assertArrayNotHasKey('x-signature', $this->server()->requests('/api/sso/validate')[0]['headers']);
    }

    public function test_tokens_on_other_pages_are_ignored()
    {
        $this->browser()->getJson('/private?token=' . $this->server()->issueToken())->assertStatus(401);
    }

    public function test_the_credential_check_is_throttled()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->browser()->postJson('/auth/validate', ['username' => 'jane@example.com', 'password' => 'wrong'])->assertStatus(401);
        }

        $this->browser()->postJson('/auth/validate', ['username' => 'jane@example.com', 'password' => 'wrong'])->assertStatus(429);
    }
}

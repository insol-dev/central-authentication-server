<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Facades\CasClient;
use CasSystem\LaravelClient\Services\CasAuthService;
use CasSystem\LaravelClient\Tests\Support\Browser;
use CasSystem\LaravelClient\Tests\Support\StubCasServer;
use CasSystem\LaravelClient\Tests\Support\User;
use Illuminate\Support\Facades\Auth;

class LogoutTest extends TestCase
{
    private function signedInBrowser(): Browser
    {
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken());
        $this->assertSignedIn($browser);

        return $browser;
    }

    public function test_logout_ends_the_session()
    {
        $browser = $this->signedInBrowser();
        $before = $this->sessionId();

        $browser->post('/cas/logout')->assertRedirect('http://localhost');

        $this->assertNotSame($before, $this->sessionId());
        $this->assertFalse(is_file($this->basePath . '/storage/framework/sessions/' . $before));
        $this->assertSignedOut($browser);
    }

    public function test_an_api_client_gets_json()
    {
        $browser = $this->signedInBrowser();

        $browser->postJson('/cas/logout', [], ['Accept' => 'application/json'])->assertStatus(200)->assertJson(['success' => true]);

        $this->assertSignedOut($browser);
    }

    public function test_a_link_cannot_sign_anybody_out()
    {
        $browser = $this->signedInBrowser();

        $browser->get('/cas/logout')->assertStatus(405);

        $this->assertSignedIn($browser);
    }

    public function test_logout_works_while_one_system_is_down()
    {
        $browser = $this->signedInBrowser();
        $this->configure(['cas-client.server_url' => StubCasServer::unreachableUrl()]);

        $browser->post('/cas/logout')->assertRedirect('http://localhost');

        $this->assertSignedOut($browser);
    }

    /**
     * One System can take its time, and nobody waits for a page that signs them
     * out.
     */
    public function test_the_session_is_over_before_one_system_hears_of_it()
    {
        $browser = $this->signedInBrowser();
        WitnessOfLogout::$sessionFile = $this->basePath . '/storage/framework/sessions/' . $this->sessionId();
        $this->assertTrue(is_file(WitnessOfLogout::$sessionFile));
        $this->beforeEachRequest(function ($app) {
            $app->extend(CasAuthService::class, function ($service, $app) {
                return new WitnessOfLogout($app['config']['cas-client']);
            });
        });

        $browser->post('/cas/logout');

        $this->assertFalse(WitnessOfLogout::$sessionExisted);
    }

    public function test_logout_also_ends_a_login_that_is_remembered()
    {
        $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com', 'password' => 'x']);
        $this->beforeEachRequest(function ($app) use ($user) {
            $app['router']->get('/own-login', function () use ($user) {
                Auth::login($user, true);
            })->middleware('web');
        });

        $browser = $this->browser();
        $browser->get('/own-login');
        $this->assertSame('jane@example.com', $browser->getJson('/')->json('laravel_user'));

        $browser->post('/cas/logout');

        $this->assertSignedOut($browser);
    }

    public function test_logout_works_with_a_guard_that_has_no_session()
    {
        $this->configure([
            'cas-client.local_login' => false,
            'auth.defaults.guard' => 'api',
            'auth.guards.api' => ['driver' => 'token', 'provider' => 'users'],
        ]);
        $browser = $this->signedInBrowser();

        $browser->post('/cas/logout')->assertRedirect('http://localhost');

        $this->assertSignedOut($browser);
    }

    public function test_logout_removes_a_cached_user()
    {
        $this->configure(['cas-client.cache.enabled' => true]);
        $token = $this->server()->issueToken();
        CasClient::validateToken($token);
        $this->assertSame('jane', CasClient::getUserFromToken($token)['username']);

        $this->assertTrue(CasClient::logout($token));

        $this->assertNull(CasClient::getUserFromToken($token));
        $this->assertNotOnDisk('jane');
    }

    public function test_the_user_endpoint_follows_the_session()
    {
        $browser = $this->signedInBrowser();
        $this->travelSeconds(2 * 3600 - 60);

        // A cached user expires after an hour, the session does not.
        $browser->getJson('/cas/user')->assertStatus(200)->assertJson(['authenticated' => true, 'user' => ['username' => 'jane']]);

        $browser->post('/cas/logout');
        $browser->getJson('/cas/user')->assertStatus(401);
    }
}

class WitnessOfLogout extends CasAuthService
{
    public static $sessionFile;
    public static $sessionExisted;

    public function logout(?string $token = null): bool
    {
        self::$sessionExisted = is_file(self::$sessionFile);

        return parent::logout($token);
    }
}

<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Facades\CasClient;
use CasSystem\LaravelClient\Middleware\CasAuthentication;
use CasSystem\LaravelClient\Tests\Support\User;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class MiddlewareTest extends TestCase
{
    public function test_other_pages_do_not_accept_a_token_from_the_url()
    {
        $token = $this->server()->issueToken();
        $browser = $this->browser();

        $login = $browser->get('/private?token=' . $token)->assertStatus(302)->headers->get('Location');
        $this->assertStringStartsWith($this->server()->url() . '/sso/login?', $login);
        $this->assertStringNotContainsString($token, $login);

        $browser->getJson('/private?token=' . $token)->assertStatus(401);
        $browser->getJson('/api/private?token=' . $token)->assertStatus(401);

        $this->assertCount(0, $this->server()->requests('/api/sso/validate'));
        $this->assertSignedOut($browser);
    }

    /**
     * Nobody has used this token yet, and Laravel keeps the address of the last
     * page in the session.
     */
    public function test_a_token_that_was_ignored_is_not_kept()
    {
        $guest = $this->browser();
        $guest->get('/private?lang=en&token=' . $forGuest = $this->server()->issueToken())->assertStatus(302);

        $jane = $this->browser();
        $jane->get('/cas/callback?token=' . $this->server()->issueToken());
        $jane->get('/private?lang=en&token=' . $forJane = $this->server()->issueToken())->assertStatus(200);

        $this->assertNotOnDisk($forGuest);
        $this->assertNotOnDisk($forJane);
        $this->assertStringContainsString('/private?lang=en"', implode($this->filesOnDisk()));
    }

    public function test_the_log_says_why_a_token_was_ignored()
    {
        $token = $this->server()->issueToken();

        $this->browser()->get('/private?token=' . $token);
        $this->browser()->getJson('/api/private?token=' . $token);

        $this->assertSame(2, substr_count($this->log(), 'CAS_ACCEPT_TOKEN_ON_ANY_URL'));
        $this->assertStringNotContainsString($token, $this->log());
    }

    public function test_a_page_may_use_a_token_parameter_of_its_own()
    {
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken());

        $this->configure(['cas-client.accept_token_on_any_url' => true]);
        $browser->get('/private?token=invitation-42')->assertStatus(200);

        $this->assertCount(1, $this->server()->requests('/api/sso/validate'));
        $this->assertStringNotContainsString('CAS_ACCEPT_TOKEN_ON_ANY_URL', $this->log());
        $this->assertStringContainsString('/private?token=invitation-42"', implode($this->filesOnDisk()));
    }

    /**
     * For example an address that Laravel has signed.
     */
    public function test_a_page_sees_its_address_unchanged()
    {
        $this->beforeEachRequest(function ($app) {
            $app['router']->get('/invitation', function (Request $request) {
                return $request->fullUrl();
            })->middleware(['web', 'cas.auth']);
        });
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken());

        $browser->get('/invitation?token=own.jwt.token')->assertSee('http://localhost/invitation?token=own.jwt.token');
    }

    public function test_old_integrations_can_switch_tokens_on_any_url_back_on()
    {
        $this->configure(['cas-client.accept_token_on_any_url' => true]);

        $this->assertTokenSignsInAt('/private');
    }

    public function test_a_callback_page_of_the_customer_accepts_a_token()
    {
        $this->configure(['cas-client.callback_url' => 'https://www.example.com/other-callback/']);

        $this->assertTokenSignsInAt('/other-callback');
    }

    public function test_a_token_is_not_kept_when_the_visitor_is_signed_in_already()
    {
        $this->configure(['cas-client.callback_url' => 'http://localhost/other-callback']);
        $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com', 'password' => 'x']);
        $this->beforeEachRequest(function ($app) use ($user) {
            $app['router']->get('/own-login', function () use ($user) {
                Auth::login($user);
            })->middleware('web');
        });

        $browser = $this->browser();
        $browser->get('/own-login');
        $browser->get('/other-callback?lang=en&token=' . $token = $this->server()->issueToken())->assertStatus(200);

        $this->assertNotOnDisk($token);
        $this->assertStringContainsString('/other-callback?lang=en"', implode($this->filesOnDisk()));
    }

    private function assertTokenSignsInAt(string $path)
    {
        $token = $this->server()->issueToken();
        $jane = $this->browser();
        $jane->get('/');
        $before = $this->sessionId();

        $jane->get($path . '?token=' . $token)->assertStatus(200)->assertJsonPath('cas_user.username', 'jane');

        $this->assertNotSame($before, $this->sessionId());
        $this->assertSignedIn($jane);
        $this->assertNotOnDisk($token);

        // For Jane, who reloads the page, the used token changes nothing.
        $jane->get($path . '?token=' . $token)->assertStatus(200)->assertJsonPath('cas_user.username', 'jane');

        $attacker = $this->browser();
        $this->assertRefused($attacker->get($path . '?token=' . $token), 401, 'Invalid or expired authentication token');
        $attacker->getJson($path . '?token=' . $token)->assertStatus(401);
        $this->assertStringNotContainsString('CAS_ACCEPT_TOKEN_ON_ANY_URL', $this->log());
        $attacker->get('/api/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(302);
        $this->assertSignedOut($attacker);
    }

    public function test_api_routes_accept_a_bearer_token_once()
    {
        $token = ['Authorization' => 'Bearer ' . $this->server()->issueToken()];

        $this->browser()->getJson('/api/private', $token)
            ->assertStatus(200)
            ->assertJsonPath('cas_user_of_request.username', 'jane');

        $this->browser()->getJson('/api/private', $token)->assertStatus(401);
    }

    /**
     * One System would refuse the token of Laravel Sanctum, and it is none of
     * its business.
     */
    public function test_bearer_tokens_of_others_are_left_alone()
    {
        $this->configure(['cas-client.local_login' => false]);
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken());

        foreach (['1|laravel_sanctum_Zk3', 'a.b', 'a.b.c.d', 'a..c', 'a.b c.d'] as $token) {
            $browser->getJson('/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(200);
            $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(401);
        }

        $this->assertCount(1, $this->server()->requests('/api/sso/validate'));
    }

    /**
     * The reply would be about somebody else than the caller thinks.
     */
    public function test_a_bad_bearer_token_does_not_fall_back_to_the_session()
    {
        $this->configure(['cas-client.local_login' => false]);
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken());
        $used = $this->bearerToken(['username' => 'kate']);
        $this->browser()->getJson('/api/private', $used)->assertStatus(200);

        $browser->getJson('/private', $used)->assertStatus(401);

        $this->assertSignedIn($browser);
    }

    public function test_with_the_cache_on_a_bearer_token_works_until_it_expires()
    {
        $this->configure(['cas-client.cache.enabled' => true, 'cas-client.cache.ttl' => 600]);
        $token = $this->server()->issueToken();

        foreach ([1, 2, 3] as $call) {
            $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $token])
                ->assertStatus(200)
                ->assertJsonPath('cas_user_of_request.username', 'jane');
        }

        $this->assertCount(1, $this->server()->requests('/api/sso/validate'));
        $this->assertNotOnDisk($token);

        $this->travelSeconds(601);
        $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(401);
    }

    /**
     * An app that starts several API calls at once sends them all with the same
     * new token, but the server accepts it from only one of them.
     */
    public function test_with_the_cache_on_requests_at_the_same_time_share_a_token()
    {
        $this->configure(['cas-client.cache.enabled' => true]);
        $header = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->server()->issueToken()];

        // The moment one request finds nothing in the cache, another one with
        // the same token is faster.
        $this->beforeEachRequest(function ($app) use ($header) {
            $app['events']->listen(CacheMissed::class, function () use ($app, $header) {
                static $done = false;

                if (! $done) {
                    $done = true;
                    $response = $app->make(CasAuthentication::class)->handle(
                        Request::create('/api/private', 'GET', [], [], [], $header),
                        function () {
                            return new Response('passed');
                        }
                    );
                    $this->assertSame('passed', $response->getContent());
                }
            });
        });

        $this->browser()->getJson('/api/private', ['Authorization' => $header['HTTP_AUTHORIZATION']])->assertStatus(200);
        $this->assertCount(1, $this->server()->requests('/api/sso/validate'));
    }

    public function test_with_the_cache_on_only_one_request_at_a_time_asks_about_a_token()
    {
        if (! $this->app['cache']->getStore() instanceof LockProvider) {
            $this->markTestSkipped('The file cache of Laravel 7 has no locks.');
        }

        $this->configure(['cas-client.cache.enabled' => true]);
        $token = $this->server()->issueToken();

        // The package looks into the cache, waits for its turn, looks again and
        // then asks the server.
        $free = [];
        $this->beforeEachRequest(function ($app) use ($token, &$free) {
            $app['events']->listen(CacheMissed::class, function ($event) use ($app, $token, &$free) {
                if ($event->key === 'cas_user_' . hash('sha256', $token)) {
                    $lock = $app['cache']->lock('cas_lock_' . hash('sha256', $token));
                    $free[] = $lock->get() && $lock->release() !== null;
                }
            });
        });
        $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(200);

        $this->assertSame([true, false], $free);
    }

    public function test_a_token_that_was_used_elsewhere_is_no_bearer_token()
    {
        $this->configure(['cas-client.cache.enabled' => true]);

        $usedInUrl = $this->server()->issueToken();
        $this->browser()->get('/cas/callback?token=' . $usedInUrl);

        $usedByOwnCode = $this->server()->issueToken();
        $this->assertNotNull(CasClient::validateToken($usedByOwnCode));

        foreach ([$usedInUrl, $usedByOwnCode] as $token) {
            $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $token])->assertStatus(401);
        }
    }

    public function test_the_cache_stays_small_and_keeps_nothing_that_expired()
    {
        $this->configure(['cas-client.cache.enabled' => true, 'cas-client.cache.ttl' => 600, 'cas-client.cache.max_entries' => 3]);
        $tokens = [];

        foreach (['ann', 'bob', 'cleo', 'dan', 'eve'] as $username) {
            $tokens[$username] = $this->server()->issueToken(['username' => $username]);
            $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $tokens[$username]])->assertStatus(200);
        }

        $this->assertSame(['cleo', 'dan', 'eve'], $this->usersOnDisk(array_keys($tokens)));
        $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $tokens['ann']])->assertStatus(401);
        $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $tokens['eve']])->assertStatus(200);

        $this->travelSeconds(601);
        $this->browser()->getJson('/api/private', ['Authorization' => 'Bearer ' . $this->server()->issueToken(['username' => 'fay'])]);

        $this->assertSame(['fay'], $this->usersOnDisk(['ann', 'bob', 'cleo', 'dan', 'eve', 'fay']));
    }

    private function usersOnDisk(array $usernames): array
    {
        $contents = implode("\n", $this->filesOnDisk());

        return array_values(array_filter($usernames, function ($username) use ($contents) {
            return strpos($contents, '"' . $username . '"') !== false;
        }));
    }

    public function test_people_can_sign_in_while_the_cache_is_down()
    {
        $this->configure(['cas-client.cache.enabled' => true]);
        $this->breakTheCache();

        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken())->assertRedirect('http://localhost/dashboard');
        $this->assertSignedIn($browser);
        $browser->post('/cas/logout')->assertRedirect('http://localhost');
        $this->assertSignedOut($browser);

        $token = ['Authorization' => 'Bearer ' . $this->server()->issueToken()];
        $this->browser()->getJson('/private', $token)->assertStatus(200);
        $this->browser()->getJson('/private', $token)->assertStatus(401);
    }

    public function test_a_bearer_session_gets_a_new_id_and_ends_at_logout()
    {
        $this->configure(['cas-client.cache.enabled' => true]);
        $token = ['Authorization' => 'Bearer ' . $this->server()->issueToken()];

        $browser = $this->browser();
        $browser->get('/');
        $before = $this->sessionId();

        $browser->get('/private', $token)->assertStatus(200);
        $this->assertNotSame($before, $this->sessionId());
        $this->assertSignedIn($browser);

        $browser->post('/cas/logout')->assertStatus(302);

        $this->assertSignedOut($browser);
        $browser->getJson('/api/private', $token)->assertStatus(401);
    }

    public function test_people_without_a_local_account_stay_out_when_accounts_are_not_created()
    {
        $this->configure([
            'cas-client.user.create_local_users' => false,
            'cas-client.accept_token_on_any_url' => true,
        ]);

        $browser = $this->browser();
        $browser->getJson('/private', $this->bearerToken())->assertStatus(403);
        $browser->getJson('/api/private', $this->bearerToken())->assertStatus(403);
        $this->assertRefused(
            $browser->get('/private?token=' . $this->server()->issueToken()),
            403,
            'There is no account on this site for your e-mail address.'
        );
        $this->assertSignedOut($browser);

        User::create(['name' => 'Jane', 'email' => 'jane@example.com', 'password' => 'x']);
        $browser->getJson('/api/private', $this->bearerToken())->assertStatus(200);
        $browser->get('/private?token=' . $this->server()->issueToken())->assertStatus(200);
        $this->assertSignedIn($browser);
    }

    public function test_when_accounts_are_created_a_token_works_without_one()
    {
        $this->browser()->getJson('/api/private', $this->bearerToken())->assertStatus(200);

        $browser = $this->browser();
        $browser->get('/private', $this->bearerToken())->assertStatus(200);
        $this->assertSignedIn($browser);

        // Only the callback creates one.
        $this->assertSame(0, User::count());
    }

    public function test_the_session_of_a_token_ends_with_the_local_account()
    {
        foreach ([true, false] as $createAccounts) {
            $this->configure(['cas-client.user.create_local_users' => $createAccounts]);
            $jane = User::create(['name' => 'Jane', 'email' => 'jane@example.com', 'password' => 'x']);
            $browser = $this->browser();
            $browser->get('/private', $this->bearerToken())->assertStatus(200);
            $this->assertSignedIn($browser);

            $jane->delete();

            $this->assertSignedOut($browser);
        }
    }

    public function test_a_wrong_model_stops_tokens_too()
    {
        foreach ([true, false] as $createAccounts) {
            $this->configure(['cas-client.user.create_local_users' => $createAccounts, 'cas-client.user.model' => \stdClass::class]);

            $this->browser()->getJson('/api/private', $this->bearerToken())
                ->assertStatus(500)
                ->assertJson(['message' => 'You could not be signed in because of a problem on this site.']);
        }

        $this->assertSame(2, substr_count($this->log(), 'Leave CAS_USER_MODEL empty'));
    }

    public function test_roles_are_checked_on_api_routes_too()
    {
        $admin = $this->server()->issueToken(['roles' => ['admin']]);
        $other = $this->server()->issueToken();

        $this->browser()->getJson('/api/admin', ['Authorization' => 'Bearer ' . $admin])->assertStatus(200);
        $this->browser()->getJson('/api/admin', ['Authorization' => 'Bearer ' . $other])->assertStatus(403);
        $this->browser()->getJson('/api/admin')->assertStatus(401);
    }

    /**
     * One System sends no roles. This is the way the README shows.
     */
    public function test_an_application_can_add_roles_of_its_own()
    {
        User::create(['name' => 'admin', 'email' => 'jane@example.com', 'password' => 'x']);
        $this->beforeEachRequest(function ($app) {
            $app['router']->get('/admin', function () {
                return 'secret';
            })->middleware(['web', 'cas.auth', AddRoles::class, 'cas.role:admin,manager']);
        });

        $jane = $this->browser();
        $jane->get('/cas/callback?token=' . $this->server()->issueToken());
        $jane->get('/admin')->assertStatus(200);

        $bob = $this->browser();
        $bob->get('/cas/callback?token=' . $this->server()->issueToken(['username' => 'bob', 'email' => 'bob@example.com']));
        $bob->get('/admin')->assertStatus(403);
    }
}

class AddRoles
{
    public function handle(Request $request, \Closure $next)
    {
        $user = $request->attributes->get('cas_user') ?: $request->session()->get('cas_user');
        $user['roles'] = $request->user()->name === 'admin' ? ['admin'] : [];
        $request->attributes->set('cas_user', $user);

        return $next($request);
    }
}

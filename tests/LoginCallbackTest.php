<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Facades\CasClient;
use CasSystem\LaravelClient\Tests\Support\Browser;
use CasSystem\LaravelClient\Tests\Support\StubCasServer;
use CasSystem\LaravelClient\Tests\Support\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Schema;

class LoginCallbackTest extends TestCase
{
    public function test_a_fresh_token_signs_the_visitor_in()
    {
        $jane = $this->browser();

        $jane->get('/cas/callback?token=' . $this->server()->issueToken())
            ->assertRedirect('http://localhost/dashboard');

        $jane->get('/private')->assertStatus(200)->assertJson([
            'cas_user' => ['id' => 7, 'username' => 'jane', 'email' => 'jane@example.com'],
            'laravel_user' => 'jane@example.com',
        ]);
    }

    public function test_an_api_client_gets_json()
    {
        $token = $this->server()->issueToken();

        $this->browser()->getJson('/cas/callback?token=' . $token)
            ->assertStatus(200)
            ->assertJson(['success' => true, 'user' => ['username' => 'jane'], 'token' => $token]);

        $this->browser()->getJson('/cas/callback?token=' . $token)
            ->assertStatus(401)
            ->assertJson(['success' => false]);
    }

    public function test_a_token_copied_from_a_url_signs_nobody_in()
    {
        foreach ([false, true] as $cacheEnabled) {
            $this->configure(['cas-client.cache.enabled' => $cacheEnabled]);
            $token = $this->server()->issueToken();

            $jane = $this->browser();
            $jane->get('/cas/callback?token=' . $token);
            $this->assertSignedIn($jane);

            $attacker = $this->browser();
            $this->assertRefused($attacker->get('/cas/callback?token=' . $token), 401, 'Invalid or expired authentication token');
            $this->assertSignedOut($attacker);
        }
    }

    public function test_only_a_clear_yes_from_one_system_counts()
    {
        $user = '{"id":7,"username":"jane","email":"jane@example.com"}';

        $replies = [
            'valid is missing' => [200, '{"user":' . $user . '}'],
            'valid is false' => [200, '{"valid":false,"user":' . $user . '}'],
            'valid is a string' => [200, '{"valid":"true","user":' . $user . '}'],
            'valid is a number' => [200, '{"valid":1,"user":' . $user . '}'],
            'user is missing' => [200, '{"valid":true}'],
            'user is null' => [200, '{"valid":true,"user":null}'],
            'user is text' => [200, '{"valid":true,"user":"jane"}'],
            'user is a list' => [200, '{"valid":true,"user":["jane","jane@example.com"]}'],
            'user is empty' => [200, '{"valid":true,"user":{}}'],
            'user is something else' => [200, '{"valid":true,"user":{"error":"x"}}'],
            'id is missing' => [200, '{"valid":true,"user":{"username":"jane","email":"jane@example.com"}}'],
            'id is null' => [200, '{"valid":true,"user":{"id":null,"username":"jane","email":"jane@example.com"}}'],
            'id is empty' => [200, '{"valid":true,"user":{"id":"","username":"jane","email":"jane@example.com"}}'],
            'id is false' => [200, '{"valid":true,"user":{"id":false,"username":"jane","email":"jane@example.com"}}'],
            'id is a list' => [200, '{"valid":true,"user":{"id":[7],"username":"jane","email":"jane@example.com"}}'],
            'user name is missing' => [200, '{"valid":true,"user":{"id":7,"email":"jane@example.com"}}'],
            'user name is null' => [200, '{"valid":true,"user":{"id":7,"username":null,"email":"jane@example.com"}}'],
            'user name is empty' => [200, '{"valid":true,"user":{"id":7,"username":" ","email":"jane@example.com"}}'],
            'user name is a number' => [200, '{"valid":true,"user":{"id":7,"username":7,"email":"jane@example.com"}}'],
            'not JSON' => [200, '<html>Login</html>'],
            'nothing' => [200, ''],
            'client error' => [401, '{"valid":true,"user":' . $user . '}'],
            'server error' => [500, '{"valid":true,"user":' . $user . '}'],
        ];

        foreach ($replies as $case => list($status, $body)) {
            $browser = $this->browser();
            $response = $browser->get('/cas/callback?token=' . $this->server()->issueTokenWithReply($status, $body));

            $this->assertSame(401, $response->getStatusCode(), $case);
            $this->assertNull($browser->getJson('/')->json('cas_user'), $case);
            $this->assertNull(CasClient::validateToken($this->server()->issueTokenWithReply($status, $body)), $case);
        }

        $this->assertSame(0, User::count());
    }

    public function test_sign_in_fails_when_one_system_cannot_be_reached()
    {
        $this->configure(['cas-client.server_url' => StubCasServer::unreachableUrl()]);

        $browser = $this->browser();
        $response = $browser->get('/cas/callback?token=a.b.c');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSignedOut($browser);
    }

    public function test_an_id_can_be_text()
    {
        $this->assertSame('0f8a-77', CasClient::validateToken($this->server()->issueToken(['id' => '0f8a-77']))['id']);
    }

    public function test_a_token_that_is_not_text_is_refused()
    {
        foreach (['?token[]=a.b.c', '?token=', ''] as $query) {
            $this->assertRefused($this->browser()->get('/cas/callback' . $query), 401, 'No authentication token provided');
        }

        $this->assertCount(0, $this->server()->requests('/api/sso/validate'));
    }

    public function test_nobody_is_signed_in_when_there_is_no_users_table()
    {
        Schema::drop('users');

        $this->assertSignInFails();
    }

    public function test_nobody_is_signed_in_when_the_user_model_cannot_be_used()
    {
        $this->configure(['cas-client.user.model' => \stdClass::class]);

        $this->assertSignInFails();
    }

    public function test_nobody_is_signed_in_when_the_customers_code_stops_the_login()
    {
        $this->stopLoginsWith(new \RuntimeException('This account is suspended'));

        $this->assertSignInFails();
    }

    private function assertSignInFails()
    {
        $browser = $this->browser();
        $this->assertRefused(
            $browser->get('/cas/callback?token=' . $this->server()->issueToken()),
            500,
            'You could not be signed in because of a problem on this site.'
        );
        $this->assertSignedOut($browser);

        $browser->getJson('/cas/callback?token=' . $this->server()->issueToken())
            ->assertStatus(500)
            ->assertJson(['success' => false]);
        $this->assertSignedOut($browser);
    }

    private function stopLoginsWith(\Exception $exception)
    {
        $this->beforeEachRequest(function ($app) use ($exception) {
            $app['events']->listen(Login::class, function () use ($exception) {
                throw $exception;
            });
        });
    }

    public function test_the_session_id_changes_at_sign_in()
    {
        foreach ([true, false] as $localLogin) {
            $this->configure(['cas-client.local_login' => $localLogin]);

            $browser = $this->browser();
            $browser->get('/');
            $before = $this->sessionId();
            $browser->get('/');
            $this->assertSame($before, $this->sessionId(), 'The test needs a visitor who keeps their session.');

            $browser->get('/cas/callback?token=' . $this->server()->issueToken());

            $this->assertNotSame($before, $this->sessionId());
            $this->assertFalse(is_file($this->basePath . '/storage/framework/sessions/' . $before));
            $this->assertSignedIn($browser);
        }
    }

    public function test_a_login_link_cannot_name_another_site()
    {
        $foreign = [
            'https://evil.example/',
            'http://localhost.evil.example/',
            'http://localhost@evil.example/',
            '//evil.example/',
            '/\\evil.example/',
            "/\t/evil.example/",
            "/\n/evil.example/",
            "/rep\norts",
            'javascript:alert(1)',
        ];

        foreach ($foreign as $returnUrl) {
            $this->assertSame('http://localhost/dashboard', $this->pageAfterLoginWith('return_url=' . urlencode($returnUrl)), $returnUrl);
        }

        $own = [
            '/reports?year=2026' => 'http://localhost/reports?year=2026',
            'http://localhost/reports' => 'http://localhost/reports',
            'http://localhost' => 'http://localhost',
        ];

        foreach ($own as $returnUrl => $page) {
            $this->assertSame($page, $this->pageAfterLoginWith('return_url=' . urlencode($returnUrl)));
        }

        $this->assertSame('http://localhost/dashboard', $this->pageAfterLoginWith(''));
        $this->assertSame('http://localhost/dashboard', $this->pageAfterLoginWith('return_url[]=/reports'));
    }

    private function pageAfterLoginWith(string $query): string
    {
        $browser = $this->browser();
        $login = $browser->get('/cas/login?' . $query)->assertStatus(302)->headers->get('Location');
        $this->assertStringStartsWith($this->server()->url() . '/sso/login?client_id=test-client&', $login);

        return $this->pageAfterSignIn($browser);
    }

    private function pageAfterSignIn(Browser $browser): string
    {
        return $browser->get('/cas/callback?token=' . $this->server()->issueToken())->assertStatus(302)->headers->get('Location');
    }

    /**
     * Versions up to 1.0.5 passed return_url on to One System as the callback.
     */
    public function test_a_login_link_may_name_the_callback()
    {
        $this->configure(['cas-client.routes.user_dashboard' => '/private']);

        $link = '/cas/login?return_url=' . urlencode('http://localhost/cas/callback');

        $this->assertSame([200, '"username":"jane"'], $this->endOfTheRoad($link, '"username":"jane"'));
    }

    public function test_people_return_to_the_page_they_asked_for()
    {
        $browser = $this->browser();
        $browser->get('/private?page=2&sort=name')->assertStatus(302);

        $this->assertSame('http://localhost/private?page=2&sort=name', $this->pageAfterSignIn($browser));
        $this->assertSame('http://localhost/dashboard', $this->pageAfterSignIn($browser), 'Once is enough.');
    }

    public function test_a_page_asked_for_with_a_token_is_remembered_without_it()
    {
        $token = $this->server()->issueToken();
        $browser = $this->browser();
        $browser->get('/private?page=2&token=' . $token)->assertStatus(302);

        $this->assertNotOnDisk($token);
        $this->assertSame('http://localhost/private?page=2', $this->pageAfterSignIn($browser));
    }

    /**
     * A form on another site can name itself in the Referer header.
     */
    public function test_only_pages_are_remembered()
    {
        $this->beforeEachRequest(function ($app) {
            $app['router']->post('/private-form', function () {
            })->middleware(['web', 'cas.auth']);
        });

        $browser = $this->browser();
        $browser->post('/private-form', [], ['Referer' => 'https://evil.example/'])->assertStatus(302);
        $this->assertSame('http://localhost/dashboard', $this->pageAfterSignIn($browser));

        $browser = $this->browser();
        $browser->getJson('/private')->assertStatus(401);
        $this->assertSame('http://localhost/dashboard', $this->pageAfterSignIn($browser));
    }

    /**
     * One System keeps its own session, so its login page answers with the next
     * token at once.
     */
    public function test_nobody_is_sent_round_in_circles()
    {
        $this->configure(['cas-client.routes.user_dashboard' => '/private']);
        $this->beforeEachRequest(function ($app) {
            $app->booted(function ($app) {
                $app['router']->redirect('/', '/private')->middleware('web');
            });
        });
        $wrongSecret = ['cas-client.client_secret' => 'another-secret'];

        $this->configure(['cas-client.user.create_local_users' => false]);
        $this->assertSame([403, 'There is no account on this site'], $this->endOfTheRoad('/private', 'There is no account on this site'));

        $this->configure(['cas-client.user.create_local_users' => true] + $wrongSecret);
        $this->assertSame([401, 'Invalid or expired'], $this->endOfTheRoad('/private', 'Invalid or expired'));

        // The callback is a page of the customer behind cas.auth.
        $this->configure(['cas-client.callback_url' => 'http://localhost/other-callback'] + $wrongSecret);
        $this->assertSame([401, 'Invalid or expired'], $this->endOfTheRoad('/other-callback', 'Invalid or expired'));
    }

    private function endOfTheRoad(string $uri, string $text): array
    {
        $browser = $this->browser();
        $callback = parse_url(config('cas-client.callback_url'), PHP_URL_PATH);

        for ($i = 0; $i < 10; $i++) {
            $response = $browser->get($uri);
            $location = (string) $response->headers->get('Location');

            if ($response->getStatusCode() !== 302) {
                return [$response->getStatusCode(), strpos($response->getContent(), $text) === false ? $response->getContent() : $text];
            }

            $uri = strpos($location, '/sso/login?') === false
                ? $location
                : $callback . '?token=' . $this->server()->issueToken();
        }

        return [302, $location];
    }

    /**
     * The first request has signed this visitor in and used up the token.
     */
    public function test_a_browser_may_send_the_same_address_twice()
    {
        $token = $this->server()->issueToken();
        $jane = $this->browser();
        $jane->get('/cas/callback?token=' . $token)->assertRedirect('http://localhost/dashboard');

        $jane->get('/cas/callback?token=' . $token)->assertRedirect('http://localhost/dashboard');
        $jane->getJson('/cas/callback?token=' . $token)->assertStatus(401);
        $this->assertSignedIn($jane);

        User::query()->delete();
        $this->assertRefused($jane->get('/cas/callback?token=' . $token), 401, 'Invalid or expired authentication token');
    }

    public function test_the_page_for_refused_visitors_can_be_replaced()
    {
        $folder = $this->basePath . '/resources/views/vendor/cas-client';
        mkdir($folder, 0700, true);
        file_put_contents($folder . '/refused.blade.php', 'Our own page: {{ $message }} {{ $retryUrl }}');
        $this->configure(['view.paths' => [$this->basePath . '/resources/views']]);

        $response = $this->browser()->get('/cas/callback');

        $response->assertStatus(401);
        $this->assertStringStartsWith('Our own page: No authentication token provided http://', $response->getContent());
    }

    /**
     * The address of this page can hold a token that One System never saw.
     */
    public function test_the_page_for_refused_visitors_does_not_pass_its_address_on()
    {
        $response = $this->browser()->get('/cas/callback?token=a.b.c');

        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertStringNotContainsString('a.b.c', $response->getContent());
    }
}

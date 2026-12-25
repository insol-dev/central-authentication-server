<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Tests\Support\Browser;
use CasSystem\LaravelClient\Tests\Support\User;
use Illuminate\Support\Facades\Auth;

/**
 * After a sign-in to a local account, the user of One System counts as long as
 * that account is signed in, and no longer.
 */
class LocalLoginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->beforeEachRequest(function ($app) {
            $app['router']->middleware('web')->group(function ($router) {
                $router->post('/own-logout', function () {
                    Auth::logout();
                });
                $router->post('/own-login', function () {
                    Auth::login(User::where('email', 'bob@example.com')->first());
                });
                $router->get('/admin', function () {
                    return 'secret';
                })->middleware('cas.role:admin');
            });
        });
    }

    private function browserOfJane(): Browser
    {
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken(['roles' => ['admin']]));

        $this->assertSignedIn($browser);
        $browser->get('/admin')->assertStatus(200);
        $browser->getJson('/cas/user')->assertStatus(200);

        return $browser;
    }

    /**
     * One session for each place that has to notice the end of the login: the
     * first one that does cleans up for the others.
     *
     * @return Browser[]
     */
    private function browsersOfJane(): array
    {
        return [$this->browserOfJane(), $this->browserOfJane(), $this->browserOfJane()];
    }

    private function assertJaneIsGone(array $browsers)
    {
        $browsers[0]->get('/admin')->assertStatus(401);
        $browsers[1]->getJson('/cas/user')->assertStatus(401);
        $browsers[2]->get('/private')->assertStatus(302);

        foreach ($browsers as $browser) {
            $this->assertSignedOut($browser);
            $this->assertNull($this->app['session']->get('authenticated'));
        }
    }

    public function test_a_deleted_account_is_signed_out()
    {
        foreach ([true, false] as $createAccounts) {
            $this->configure(['cas-client.user.create_local_users' => true]);
            $browsers = $this->browsersOfJane();
            $this->configure(['cas-client.user.create_local_users' => $createAccounts]);

            User::query()->delete();

            $this->assertJaneIsGone($browsers);
        }
    }

    public function test_a_logout_by_the_application_counts()
    {
        $browsers = $this->browsersOfJane();

        foreach ($browsers as $browser) {
            $browser->post('/own-logout');
        }

        $this->assertJaneIsGone($browsers);
    }

    public function test_somebody_else_at_the_same_computer_does_not_become_jane()
    {
        User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x']);
        $browsers = $this->browsersOfJane();

        foreach ($browsers as $browser) {
            $browser->post('/own-login');
        }

        $browsers[0]->get('/private')->assertStatus(200)->assertJson(['cas_user' => null, 'laravel_user' => 'bob@example.com']);
        $browsers[1]->get('/admin')->assertStatus(401);
        $browsers[2]->getJson('/cas/user')->assertStatus(401);
    }

    /**
     * The session knows the guard by its name, which the application can change.
     */
    public function test_a_guard_that_is_gone_ends_the_login()
    {
        $browsers = $this->browsersOfJane();
        $this->configure([
            'auth.defaults.guard' => 'members',
            'auth.guards' => ['members' => ['driver' => 'session', 'provider' => 'users']],
        ]);

        $this->assertJaneIsGone($browsers);
    }

    public function test_a_second_sign_in_replaces_the_first()
    {
        $browser = $this->browserOfJane();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken(['id' => 8, 'username' => 'kate', 'email' => 'kate@example.com']));

        $this->assertSignedIn($browser, 'kate');
    }

    public function test_without_local_accounts_the_session_is_all_there_is()
    {
        $this->configure(['cas-client.local_login' => false]);

        $browser = $this->browserOfJane();
        User::query()->delete();
        $browser->post('/own-logout');

        $this->assertSignedIn($browser);
    }

    /**
     * A token that the middleware accepts signs nobody in to a local account, so
     * there is no login that could end.
     */
    public function test_a_user_from_a_token_does_not_depend_on_an_earlier_login()
    {
        $browser = $this->browserOfJane();
        $browser->post('/own-logout');
        $browser->get('/private', ['Authorization' => 'Bearer ' . $this->server()->issueToken(['username' => 'kate'])])->assertStatus(200);

        $this->assertSignedIn($browser, 'kate');
    }
}

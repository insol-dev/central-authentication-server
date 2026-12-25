<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Tests\Support\Browser;
use CasSystem\LaravelClient\Tests\Support\Customer;
use CasSystem\LaravelClient\Tests\Support\User;
use CasSystem\LaravelClient\Tests\Support\UserWithConfirmedAddress;
use Illuminate\Auth\DatabaseUserProvider;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Which row of the customer's users table a One System user gets.
 */
class LocalAccountTest extends TestCase
{
    private function addUser(?string $email, string $name = 'Local account'): User
    {
        return User::create(['name' => $name, 'email' => $email, 'password' => 'x']);
    }

    /**
     * Who is signed in after One System sent this user?
     */
    private function signInWith(array $casUser): ?string
    {
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken($casUser));

        return $browser->getJson('/')->json('laravel_user');
    }

    public function test_a_person_with_a_local_account_uses_it()
    {
        $this->addUser('other@example.com');
        $jane = $this->addUser('jane@example.com', 'Jane from accounting');
        $before = (array) DB::table('users')->find($jane->id);

        $this->assertSame('jane@example.com', $this->signInWith([]));

        $this->assertSame(2, User::count());
        $this->assertSame($before, (array) DB::table('users')->find($jane->id));
    }

    public function test_capitals_do_not_matter()
    {
        $this->addUser('Jane.Doe@Example.com');

        $this->assertSame('Jane.Doe@Example.com', $this->signInWith(['email' => 'jane.doe@example.COM']));
        $this->assertSame(1, User::count());
    }

    public function test_the_same_spelling_wins_over_another_one()
    {
        $this->addUser('JANE@example.com');
        $this->addUser('jane@example.com');

        $this->assertSame('jane@example.com', $this->signInWith(['email' => 'jane@example.com']));
        $this->assertSame('JANE@example.com', $this->signInWith(['email' => 'JANE@example.com']));
    }

    public function test_without_an_email_address_nobody_is_matched_and_nothing_is_stored()
    {
        $this->addUser(null, 'null');
        $this->addUser('', 'empty');
        $this->addUser('jane', 'jane');
        $this->addUser('7', '7');

        $values = [
            'null' => null,
            'empty' => '',
            'space' => ' ',
            // What One System sends for an account that was linked by user name.
            'user name' => 'bob',
            'number' => 7,
            'true' => true,
            'list' => ['jane@example.com'],
            'at sign only' => '@',
            'two addresses' => 'jane@example.com,evil@example.com x',
        ];

        foreach ($values as $case => $email) {
            $browser = $this->browser();
            $response = $browser->get('/cas/callback?token=' . $this->server()->issueToken(['email' => $email]));

            $this->assertSame(403, $response->getStatusCode(), $case);
            $this->assertRefused($response, 403, 'One System sent no e-mail address for you');
            $this->assertSignedOut($browser);
        }

        $token = $this->server()->issueTokenWithReply(200, '{"valid":true,"user":{"id":7,"username":"jane"}}');
        $browser = $this->browser();
        $this->assertRefused($browser->get('/cas/callback?token=' . $token), 403, 'One System sent no e-mail address for you');
        $this->assertSignedOut($browser);

        $this->assertSame(4, User::count());
    }

    /**
     * Versions up to 1.0.5 stored people who were linked by user name with that
     * name in both columns.
     */
    public function test_people_linked_by_user_name_keep_the_account_they_have()
    {
        $this->addUser('jane', 'jane');
        $this->addUser('bob', 'Bob Miller'); // has changed the name since then

        $this->assertSame('jane', $this->signInWith(['username' => 'jane', 'email' => 'jane']));
        $this->assertSame('bob', $this->signInWith(['username' => 'bob', 'email' => 'bob']));
        $this->assertSame(2, User::count());
    }

    public function test_a_user_name_does_not_open_the_account_of_somebody_else()
    {
        $this->createUsersTableLikeMySql();
        $this->addUser('boss@example.com', 'jane'); // everybody can call themselves "jane"
        $this->addUser('kate', 'kate');

        foreach (['jane', 'Kate', "\u{212A}ate"] as $userName) {
            $this->assertNull($this->signInWith(['username' => $userName, 'email' => $userName]), $userName);
        }

        $this->assertSame(2, User::count());
    }

    /**
     * MySQL's default collation says "jané" = "jane", so the database answers
     * with a row that belongs to somebody else.
     */
    public function test_a_similar_address_is_not_the_same_address()
    {
        $this->createUsersTableLikeMySql();
        $this->addUser('jane@example.com');
        $this->addUser('kate@example.com');

        $this->assertSame('jané@example.com', $this->signInWith(['email' => 'jané@example.com']));
        // K is the Kelvin sign. Unicode-aware functions make a "k" of it.
        $this->assertSame("\u{212A}ate@example.com", $this->signInWith(['email' => "\u{212A}ate@example.com"]));

        $this->assertSame('jane@example.com', $this->signInWith(['email' => 'JANE@example.com']));
        $this->assertSame(4, User::count());
    }

    private function createUsersTableLikeMySql()
    {
        $this->beforeEachRequest(function ($app) {
            $fold = function (string $text): string {
                return strtolower(strtr($text, ['é' => 'e', "\u{212A}" => 'k']));
            };

            $app['db']->connection()->getPdo()->sqliteCreateCollation('like_mysql', function ($a, $b) use ($fold) {
                return strcmp($fold($a), $fold($b));
            });
        });

        $this->createUsersTable('collate like_mysql');
    }

    public function test_with_creation_off_only_people_with_an_account_get_in()
    {
        $this->configure(['cas-client.user.create_local_users' => false]);
        $this->addUser('jane@example.com');

        $this->assertSame('jane@example.com', $this->signInWith([]));

        $stranger = $this->browser();
        $this->assertRefused(
            $stranger->get('/cas/callback?token=' . $this->server()->issueToken(['email' => 'new@example.com'])),
            403,
            'There is no account on this site for your e-mail address.'
        );
        $this->assertSignedOut($stranger);

        $reply = $stranger->getJson('/cas/callback?token=' . $this->server()->issueToken(['email' => 'new@example.com']));
        $reply->assertStatus(403)->assertJson(['success' => false]);
        $this->assertNotEmpty($reply->json('message'));

        $this->assertSame(1, User::count());
    }

    public function test_a_site_without_users_table_can_do_without_local_accounts()
    {
        $this->configure(['cas-client.local_login' => false]);
        Schema::drop('users');

        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken(['email' => null]))
            ->assertRedirect('http://localhost/dashboard');

        $browser->get('/private')->assertStatus(200)->assertJson(['cas_user' => ['username' => 'jane'], 'laravel_user' => null]);
        $this->browser()->getJson('/api/private', $this->bearerToken())->assertStatus(200);

        // Local accounts that cannot be looked up are no reason to let people in.
        $this->configure(['cas-client.local_login' => true]);
        $this->browser()->getJson('/api/private', $this->bearerToken())->assertStatus(500);
        $this->assertStringContainsString('the search for the local account failed', $this->log());
    }

    public function test_user_names_in_the_email_column_can_be_allowed()
    {
        $this->configure(['cas-client.allow_username_as_email' => true]);
        $this->addUser(null, 'null');
        $this->addUser('', 'empty');
        $this->addUser('jane');

        $this->assertSame('jane', $this->signInWith(['email' => 'jane']));
        $this->assertSame('bob', $this->signInWith(['email' => 'bob']));
        $this->assertSame(4, User::count());

        foreach ([null, '', ' '] as $empty) {
            $this->assertNull($this->signInWith(['email' => $empty]));
        }

        $this->assertSame(4, User::count());
    }

    /**
     * Auth::login() passes on nothing but an id. In another table that id
     * belongs to somebody else.
     */
    public function test_the_account_comes_from_the_table_of_the_default_guard()
    {
        $this->openShop();

        // The second is the default, the third that of versions up to 1.0.3. Here neither class exists.
        foreach ([null, 'App\Models\User', 'App\Models\Auth\User', Customer::class] as $number => $model) {
            $this->configure(['cas-client.user.model' => $model]);

            $this->assertSame('jane@example.com', $this->signInWith([]));
            $this->assertSame("new$number@example.com", $this->signInWith(['email' => "new$number@example.com"]));
        }

        $this->assertSame(6, Customer::count());
        $this->assertSame(0, User::count());
    }

    public function test_a_model_that_reads_other_rows_than_the_default_guard_is_refused()
    {
        $this->openShop();
        $this->configure(['database.connections.archive' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $this->addUser('jane@example.com');

        foreach ([User::class, ArchivedCustomer::class, CustomerWithNumber::class, Order::class, GenericUser::class] as $model) {
            $this->configure(['cas-client.user.model' => $model]);
            file_put_contents($this->basePath . '/storage/logs/laravel.log', '');

            foreach ([[], ['email' => 'new@example.com']] as $casUser) {
                $browser = $this->browser();
                $response = $browser->get('/cas/callback?token=' . $this->server()->issueToken($casUser));

                $this->assertRefused($response, 500, 'You could not be signed in because of a problem on this site.');
                $this->assertSignedOut($browser);
            }

            $this->assertStringContainsString('CAS_USER_MODEL', $this->log(), $model);
            $this->assertStringContainsString(json_encode($model), $this->log());
            $this->assertStringNotContainsString('example.com', $this->log());
        }

        $this->assertSame(2, Customer::count());
        $this->assertSame(1, User::count());
    }

    public function test_another_class_for_the_same_rows_is_fine()
    {
        $this->addUser('jane@example.com');
        $this->configure([
            'auth.providers.users.model' => User::class,
            'cas-client.user.model' => UserWithExplicitConnection::class,
        ]);

        $this->assertSame('jane@example.com', $this->signInWith([]));
        $this->assertSame('new@example.com', $this->signInWith(['email' => 'new@example.com']));
        $this->assertSame(2, User::count());
    }

    public function test_a_guard_without_a_model_needs_one_for_the_same_table()
    {
        $this->openShop();
        $this->configure(['auth.providers.customers' => ['driver' => 'database', 'table' => 'customers']]);
        $this->addUser('jane@example.com');

        $this->configure(['cas-client.user.model' => Customer::class]);
        $this->assertSame('jane@example.com', $this->signInWith([]));

        foreach ([User::class, null] as $model) {
            $this->configure(['cas-client.user.model' => $model]);

            $this->assertNull($this->signInWith([]));
            $this->assertNull($this->signInWith(['email' => 'new@example.com']));
            $this->assertStringContainsString('CAS_USER_MODEL', $this->log());
        }

        $this->assertSame(2, Customer::count());
        $this->assertSame(1, User::count());
    }

    /**
     * Nobody can tell from the configuration which rows such a provider reads.
     */
    public function test_a_provider_of_the_application_has_the_last_word()
    {
        $this->openShop();
        $this->addUser('jane@example.com');
        $this->configure(['auth.providers.customers' => ['driver' => 'own'], 'cas-client.user.model' => User::class]);
        $this->beforeEachRequest(function ($app) {
            $app['auth']->provider('own', function ($app) {
                return new DatabaseUserProvider($app['db']->connection(), $app['hash'], 'customers');
            });
        });

        $browser = $this->browser();
        $this->assertRefused(
            $browser->get('/cas/callback?token=' . $this->server()->issueToken()),
            403,
            'Your account on this site cannot be used.'
        );
        $this->assertSignedOut($browser);
        $this->assertStringContainsString('CAS_USER_MODEL', $this->log());

        $this->configure(['cas-client.user.model' => Customer::class]);
        $this->assertSame('jane@example.com', $this->signInWith([]));
    }

    /**
     * Without a login that lasts, the next page would start the sign-in again.
     */
    public function test_an_account_that_the_application_has_closed_is_refused()
    {
        $this->addUser('jane@example.com');
        $this->addProviderOfOpenAccounts();

        // Closed by the provider, then by a listener.
        foreach ([['driver' => 'open accounts'], ['driver' => 'eloquent', 'model' => User::class]] as $provider) {
            $this->configure(['auth.providers.users' => $provider]);

            $browser = $this->browser();
            $response = $browser->get('/cas/callback?token=' . $this->server()->issueToken());
            $this->assertRefused($response, 403, 'Your account on this site cannot be used.');
            $this->assertSignedOut($browser);
            $this->assertSame(1, User::count());

            $this->beforeEachRequest(function ($app) {
                $app['events']->listen(\Illuminate\Auth\Events\Login::class, function () {
                    Auth::logout();
                });
            });
        }
    }

    /**
     * The middleware signs nobody in to an account, so nothing else would ask
     * whether it is closed.
     */
    public function test_a_token_does_not_open_a_closed_account_either()
    {
        $jane = $this->addUser('Jane@example.com');
        $this->addProviderOfOpenAccounts();

        foreach ([true, false] as $createAccounts) {
            $this->configure([
                'auth.providers.users' => ['driver' => 'open accounts'],
                'cas-client.user.create_local_users' => $createAccounts,
            ]);
            $this->assertTokensOpenNothing();

            OpenAccounts::$open = [$jane->id];

            try {
                $browsers = $this->browsersWithTokens();
            } finally {
                OpenAccounts::$open = [];
            }

            foreach ($browsers as $browser) {
                $this->assertSignedOut($browser);
            }
        }

        $this->assertSame(1, User::count());
    }

    /**
     * Their account may exist, and it may be closed. Nobody can find it.
     */
    public function test_a_token_of_somebody_linked_by_user_name_is_refused_as_at_sign_in()
    {
        $this->addUser('robert@example.com', 'bob');
        $bob = ['username' => 'bob', 'email' => 'bob', 'is_linked' => true];
        $reason = 'One System sent no e-mail address for you';

        foreach ([true, false] as $createAccounts) {
            $this->configure(['cas-client.user.create_local_users' => $createAccounts]);

            $response = $this->browser()->getJson('/api/private', $this->bearerToken($bob))->assertStatus(403);
            $this->assertStringContainsString($reason, $response->json('message'));

            $browser = $this->browser();
            $this->assertRefused($browser->get('/private', $this->bearerToken($bob)), 403, $reason);
            $this->assertSignedOut($browser);
        }

        // An application that keeps user names in its email column can find them.
        $this->configure(['cas-client.allow_username_as_email' => true, 'cas-client.user.create_local_users' => true]);
        $this->browser()->getJson('/api/private', $this->bearerToken($bob))->assertStatus(200);
    }

    /**
     * The row of such an account is still there, but its model does not show it.
     */
    public function test_an_account_that_is_marked_as_deleted_stays_closed()
    {
        // The second is what MySQL makes of a unique column: capitals do not count.
        foreach (['', 'collate nocase unique'] as $constraint) {
            $this->markDeletedAccounts($constraint);
            $jane = $this->addUserWithSoftDeletes();
            $jane->delete();
            $before = (array) DB::table('users')->find($jane->id);

            foreach ([true, false] as $createAccounts) {
                $this->configure(['cas-client.user.create_local_users' => $createAccounts]);

                $browser = $this->browser();
                $response = $browser->get('/cas/callback?token=' . $this->server()->issueToken());
                $this->assertRefused($response, 403, 'Your account on this site cannot be used.');
                $this->assertSignedOut($browser);
                $this->assertTokensOpenNothing();
            }

            $this->assertSame([$before], DB::table('users')->get()->map(function ($row) {
                return (array) $row;
            })->all());
        }
    }

    public function test_people_whose_account_was_deleted_can_come_back_with_a_new_one()
    {
        $this->markDeletedAccounts();
        $this->addUserWithSoftDeletes()->delete();
        $account = $this->addUserWithSoftDeletes();

        $this->assertSame($account->email, $this->signInWith([]));
        $browsers = $this->browsersWithTokens();
        $this->assertSame(2, DB::table('users')->count());

        $account->delete();

        foreach ($browsers as $browser) {
            $this->assertSignedOut($browser);
        }
    }

    private function markDeletedAccounts(string $constraint = '')
    {
        $this->createUsersTable($constraint);
        DB::statement('alter table users add column deleted_at datetime null');
        $this->configure(['auth.providers.users.model' => UserWithSoftDeletes::class, 'cas-client.user.model' => null]);
    }

    private function addUserWithSoftDeletes(): UserWithSoftDeletes
    {
        return UserWithSoftDeletes::create(['name' => 'Jane', 'email' => 'Jane@example.com', 'password' => 'x']);
    }

    private function assertTokensOpenNothing()
    {
        $this->configure(['cas-client.accept_token_on_any_url' => true]);
        $reason = 'Your account on this site cannot be used.';

        $this->browser()->getJson('/api/private', $this->bearerToken())->assertStatus(403)->assertJson(['message' => $reason]);

        foreach ([['/private', $this->bearerToken()], ['/private?token=' . $this->server()->issueToken(), []]] as list($page, $headers)) {
            $browser = $this->browser();
            $this->assertRefused($browser->get($page, $headers), 403, $reason);
            $this->assertSignedOut($browser);
        }
    }

    /**
     * Jane, signed in by a token in a header and by one in a URL.
     *
     * @return Browser[]
     */
    private function browsersWithTokens(): array
    {
        $this->configure(['cas-client.accept_token_on_any_url' => true]);
        $this->browser()->getJson('/api/private', $this->bearerToken())->assertStatus(200);

        $browsers = [$this->browser(), $this->browser()];
        $browsers[0]->get('/private', $this->bearerToken())->assertStatus(200);
        $browsers[1]->get('/private?token=' . $this->server()->issueToken())->assertStatus(200);

        foreach ($browsers as $browser) {
            $this->assertSignedIn($browser);
        }

        return $browsers;
    }

    private function addProviderOfOpenAccounts()
    {
        $this->beforeEachRequest(function ($app) {
            $app['auth']->provider('open accounts', function ($app) {
                return new OpenAccounts($app['hash'], User::class);
            });
        });
    }

    /**
     * Everybody can register with the address of somebody else and wait for
     * the owner.
     */
    public function test_an_account_that_somebody_else_prepared_is_taken_from_them()
    {
        $this->configure(['auth.providers.users.model' => UserWithConfirmedAddress::class, 'cas-client.user.model' => null]);
        $this->keepSessionsInTheDatabase();
        $account = $this->addUser('jane@example.com', 'Attacker');
        $account->forceFill(['password' => Hash::make('known to the attacker')])->save();

        $attacker = $this->browserSignedInTo($account);
        $another = $this->browserSignedInTo($this->addUser('kate@example.com'), false);
        $rememberToken = $account->fresh()->remember_token;
        $this->assertNotEmpty($rememberToken);

        $this->assertSame('jane@example.com', $this->signInWith([]));

        // Neither the session nor the cookie that remembers the login.
        $this->assertNull($attacker->getJson('/')->json('laravel_user'));
        $this->assertFalse(Hash::check('known to the attacker', $account->fresh()->password));
        // Older versions of Laravel compare nothing else in that cookie.
        $this->assertNotSame($rememberToken, $account->fresh()->remember_token);
        $this->assertNull($account->fresh()->email_verified_at);
        $this->assertSame('kate@example.com', $another->getJson('/')->json('laravel_user'));
    }

    public function test_an_account_with_a_confirmed_address_stays_as_it_is()
    {
        $this->configure(['auth.providers.users.model' => UserWithConfirmedAddress::class, 'cas-client.user.model' => null]);
        $this->keepSessionsInTheDatabase();
        $account = $this->addUser('jane@example.com');
        $account->forceFill(['email_verified_at' => '2026-01-02 03:04:05'])->save();
        $phone = $this->browserSignedInTo($account);
        $before = (array) DB::table('users')->find($account->id);

        $this->assertSame('jane@example.com', $this->signInWith([]));

        $this->assertSame($before, (array) DB::table('users')->find($account->id));
        $this->assertSame('jane@example.com', $phone->getJson('/')->json('laravel_user'));
    }

    public function test_an_unconfirmed_account_works_without_a_column_for_remembered_logins()
    {
        $this->configure(['auth.providers.users.model' => UserWithConfirmedAddress::class, 'cas-client.user.model' => null]);
        Schema::drop('users');
        DB::statement('create table users (id integer primary key, name varchar, email varchar, email_verified_at datetime null, password varchar, created_at datetime, updated_at datetime)');
        $account = $this->addUser('jane@example.com');

        $this->assertSame('jane@example.com', $this->signInWith([]));
        $this->assertNotSame('x', $account->fresh()->password);
    }

    private function keepSessionsInTheDatabase()
    {
        DB::statement('create table sessions (id varchar primary key, user_id integer null, ip_address varchar null, user_agent text null, payload text, last_activity integer)');
        $this->configure(['session.driver' => 'database']);
    }

    private function browserSignedInTo(User $account, bool $remember = true): Browser
    {
        $this->beforeEachRequest(function ($app) use ($remember) {
            $app['router']->get('/own-login/{id}', function ($id) use ($remember) {
                Auth::login(User::find($id), $remember);
            })->middleware('web');
        });

        $browser = $this->browser();
        $browser->get('/own-login/' . $account->id);
        $this->assertSame($account->email, $browser->getJson('/')->json('laravel_user'));

        return $browser;
    }
}

class ArchivedCustomer extends Customer
{
    protected $connection = 'archive';
}

class Order extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'customers';
}

class CustomerWithNumber extends Customer
{
    protected $primaryKey = 'number';
}

class UserWithExplicitConnection extends User
{
    protected $connection = 'app';
}

class UserWithSoftDeletes extends User
{
    use SoftDeletes;
}

class OpenAccounts extends EloquentUserProvider
{
    public static $open = [];

    public function retrieveById($identifier)
    {
        return in_array($identifier, self::$open) ? parent::retrieveById($identifier) : null;
    }
}

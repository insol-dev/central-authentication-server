<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Controllers\CasController;
use CasSystem\LaravelClient\Support\Clock;
use CasSystem\LaravelClient\Support\CredentialCheck;
use CasSystem\LaravelClient\Tests\Support\CountingHasher;
use CasSystem\LaravelClient\Tests\Support\Customer;
use CasSystem\LaravelClient\Tests\Support\FakeClock;
use CasSystem\LaravelClient\Tests\Support\User;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Hash;

/**
 * One System calls this endpoint when a person links their local account. It
 * accepts a link only for a 2xx reply with "valid": true.
 */
class CredentialCheckTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->addUser('Jane', 'jane@example.com', 'correct horse');
    }

    private function addUser(string $name, string $email, string $password)
    {
        User::create(['name' => $name, 'email' => $email, 'password' => Hash::make($password)]);
    }

    private function check($username, $password, string $address = '192.0.2.1', array $more = ['validation_only' => true])
    {
        return $this->browser()->from($address)->postJson('/auth/validate', compact('username', 'password') + $more);
    }

    public function test_the_contract_with_one_system()
    {
        // Laravel leaves the check of CSRF tokens out in tests, and only there.
        $this->beforeEachRequest(function ($app) {
            $app['env'] = 'production';
        });

        foreach (['jane@example.com', 'Jane'] as $username) {
            $response = $this->check($username, 'correct horse')->assertStatus(200);
            $this->assertTrue($response->json('valid'));
        }

        $response = $this->check('jane@example.com', 'wrong')->assertStatus(401);
        $this->assertFalse($response->json('valid'));

        // With the CSRF check of the web middleware, One System could not use it there.
        $this->browser()->postJson('/cas/auth/validate', ['username' => 'jane@example.com', 'password' => 'correct horse'])
            ->assertStatus(404);
    }

    public function test_the_reply_holds_no_personal_data()
    {
        foreach ([['validation_only' => true], ['validation_only' => false], []] as $more) {
            $this->check('jane@example.com', 'correct horse', '192.0.2.1', $more)->assertExactJson([
                'valid' => true,
                'authenticated' => true,
                'message' => 'Credentials validated successfully',
            ]);
        }
    }

    public function test_nobody_is_signed_in_by_this_endpoint()
    {
        foreach ([['validation_only' => true], ['validation_only' => false], []] as $more) {
            $browser = $this->browser();
            $browser->postJson('/auth/validate', ['username' => 'jane@example.com', 'password' => 'correct horse'] + $more)->assertStatus(200);

            $this->assertSignedOut($browser);
        }
    }

    public function test_every_failure_gets_the_same_reply()
    {
        $this->addUser('Twin', 'one@example.com', 'twin password');
        $this->addUser('Twin', 'two@example.com', 'twin password');
        User::create(['name' => 'No password', 'email' => 'none@example.com', 'password' => '']);
        User::create(['name' => 'Broken hash', 'email' => 'broken@example.com', 'password' => 'not a hash']);

        $attempts = [
            'wrong password' => ['jane@example.com', 'wrong'],
            'unknown e-mail address' => ['nobody@example.com', 'wrong'],
            'unknown name' => ['nobody', 'wrong'],
            'a name two people have' => ['Twin', 'twin password'],
            'account without password' => ['none@example.com', ''],
            'account with a broken hash' => ['broken@example.com', 'not a hash'],
            'no password' => ['jane@example.com', null],
            'no user name' => [null, 'wrong'],
            'user name is a list' => [['jane@example.com'], 'correct horse'],
            'password is a list' => ['jane@example.com', ['correct horse']],
            'password is a number' => ['jane@example.com', 0],
            'user name is true' => [true, 'correct horse'],
        ];

        foreach ($attempts as $case => list($username, $password)) {
            $response = $this->check($username, $password);

            $this->assertSame(401, $response->getStatusCode(), $case);
            $this->assertSame(
                ['valid' => false, 'authenticated' => false, 'message' => 'Invalid credentials'],
                $response->json(),
                $case
            );
        }
    }

    public function test_a_failure_of_the_database_looks_like_any_other_failure()
    {
        \Illuminate\Support\Facades\Schema::drop('users');

        $this->check('jane@example.com', 'correct horse')->assertStatus(401)->assertExactJson([
            'valid' => false, 'authenticated' => false, 'message' => 'Invalid credentials',
        ]);
    }

    /**
     * Otherwise this attacker could link Jane's account to their own One
     * System user and come back signed in as Jane.
     */
    public function test_a_name_that_looks_like_an_address_of_somebody_else_is_not_accepted()
    {
        $this->addUser('victim@example.com', 'attacker@example.com', 'attackers password');

        $this->check('victim@example.com', 'attackers password')->assertStatus(401);
    }

    /**
     * One System links the account it is told about, and the sign-in uses the
     * accounts of the default guard.
     */
    public function test_a_password_is_compared_with_the_accounts_of_the_default_guard()
    {
        $this->openShop();
        Customer::where('email', 'jane@example.com')->update(['password' => Hash::make('of the customer')]);

        foreach ([null, 'App\\Models\\Auth\\User', Customer::class] as $model) {
            $this->configure(['cas-client.user.model' => $model]);

            $this->check('jane@example.com', 'of the customer')->assertStatus(200);
            $this->check('jane@example.com', 'correct horse')->assertStatus(401);
        }

        $this->configure(['cas-client.user.model' => User::class]);
        $this->check('jane@example.com', 'correct horse')->assertStatus(401);
        $this->assertStringContainsString('CAS_USER_MODEL', $this->log());

        // Without a local login, the application decides whose account counts.
        $this->configure(['cas-client.local_login' => false]);
        $this->check('jane@example.com', 'correct horse')->assertStatus(200);
    }

    private function countHashes()
    {
        $this->configure(['hashing.driver' => 'counting']);
        $this->beforeEachRequest(function ($app) {
            $app->instance(Clock::class, new FakeClock());
            $app['hash']->extend('counting', function () {
                return new CountingHasher();
            });
        });
    }

    public function test_the_time_of_a_reply_does_not_tell_who_has_an_account()
    {
        $hashes = [
            'Cheaper' => password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]),
            'Standard' => password_hash('x', PASSWORD_BCRYPT, ['cost' => 6]),
            'Dearer' => password_hash('x', PASSWORD_BCRYPT, ['cost' => 8]),
            'Other algorithm' => md5('x'),
            'No password' => '',
        ];

        foreach ($hashes as $name => $hash) {
            User::create(['name' => $name, 'email' => md5($name) . '@example.com', 'password' => $hash]);
        }

        $this->addUser('Twin', 'one@example.com', 'twin password');
        $this->addUser('Twin', 'two@example.com', 'twin password');
        $this->countHashes();

        $times = [];

        foreach (array_merge(array_keys($hashes), ['nobody@example.com', 'nobody', 'Twin', '']) as $username) {
            FakeClock::$now = 0.0;
            $this->check($username, 'wrong')->assertStatus(401);
            $times[$username] = round(FakeClock::$now, 3);
        }

        $this->assertSame(array_fill_keys(array_keys($times), $times['nobody']), $times);

        // One System waits ten seconds, and a person should not have to wait at all.
        $this->assertLessThan(10, $times['nobody']);
        FakeClock::$now = 0.0;
        $this->check('Standard', 'x')->assertStatus(200);
        $this->assertEquals(1, FakeClock::$now);
    }

    public function test_nobody_waits_longer_when_the_clock_is_set_back()
    {
        $this->countHashes();
        FakeClock::$now = 3600.0;
        CountingHasher::$duringNextCheck = function () {
            FakeClock::$now = 0.0;
        };

        $this->check('jane@example.com', 'wrong')->assertStatus(401);

        $this->assertLessThan(10, FakeClock::$now);
    }

    public function test_guessing_one_password_is_stopped()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->check('jane@example.com', 'wrong')->assertStatus(401);
        }

        $refused = $this->check('jane@example.com', 'correct horse')->assertStatus(429);
        $refused->assertExactJson(['valid' => false, 'authenticated' => false, 'message' => 'Invalid credentials']);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));

        // Neither capitals, nor the other name of the account, nor leaving out
        // a parameter helps.
        $this->check('JANE@example.com', 'correct horse')->assertStatus(429);
        $this->check('Jane', 'correct horse')->assertStatus(401);
        $this->check('jane@example.com', 'correct horse', '192.0.2.1', [])->assertStatus(429);

        // Others are not locked out.
        $this->check('jane@example.com', 'correct horse', '192.0.2.2')->assertStatus(200);
        $this->check('nobody@example.com', 'wrong')->assertStatus(401);

        $this->travelSeconds(901);
        $this->check('jane@example.com', 'correct horse')->assertStatus(200);
    }

    public function test_unknown_users_are_stopped_in_the_same_way()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->check($i % 2 ? 'nobody@example.com' : ' Nobody@example.com', 'wrong')->assertStatus(401);
        }

        $this->check('nobody@example.com', 'wrong')->assertStatus(429);
    }

    /**
     * Whoever asks learns that they asked too often, but not that two names
     * belong to one account, or that there is an account at all.
     */
    public function test_a_refusal_does_not_tell_who_has_an_account()
    {
        $this->configure(['cas-client.credential_check.max_failures_per_account' => 4]);

        $askAbout = function (string $name) {
            $statuses = [];
            $names = array_merge(array_fill(0, 5, strtoupper($name) . '@example.com'), [
                $name . '@example.com', ucfirst($name), ucfirst($name), $name . '@example.com',
            ]);

            foreach (['192.0.2.1', '192.0.2.2', '192.0.2.3'] as $address) {
                foreach ($names as $username) {
                    $statuses[] = $this->check($username, 'wrong', $address)->getStatusCode();
                }
            }

            return $statuses;
        };

        $this->assertSame($askAbout('nobody'), $askAbout('jane'));

        // The limit of the account was reached on the way.
        $this->check('jane@example.com', 'correct horse', '192.0.2.4')->assertStatus(401);
    }

    /**
     * An IPv6 connection usually comes with 2^64 addresses. An IPv4 address can
     * be written as IPv6, and there all of them look alike at the start.
     */
    public function test_an_ipv6_connection_counts_as_one_address()
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->check('jane@example.com', 'wrong', '2001:db8:1:2::' . $i)->assertStatus(401);
        }

        $this->check('jane@example.com', 'correct horse', '2001:db8:1:2:ffff:ffff:ffff:ffff')->assertStatus(429);
        $this->check('jane@example.com', 'correct horse', '2001:db8:1:3::1')->assertStatus(200);

        for ($i = 1; $i <= 5; $i++) {
            $this->check('jane@example.com', 'wrong', '::ffff:192.0.2.1')->assertStatus(401);
        }

        $this->check('jane@example.com', 'correct horse', '192.0.2.1')->assertStatus(429);
        $this->check('jane@example.com', 'correct horse', '::ffff:192.0.2.2')->assertStatus(200);
    }

    public function test_guessing_from_many_addresses_is_stopped()
    {
        $this->addUser('Kate', 'kate@example.com', 'battery staple');

        // Laravel does not add missing options to a block of a published file.
        foreach ([[], ['cas-client.credential_check' => ['enabled' => true]]] as $config) {
            $this->configure($config);

            for ($i = 1; $i <= 20; $i++) {
                $this->check('jane@example.com', 'wrong', '192.0.2.' . $i)->assertStatus(401);
            }

            $this->check('jane@example.com', 'correct horse', '192.0.2.99')->assertStatus(401);
            $this->check('kate@example.com', 'battery staple', '192.0.2.99')->assertStatus(200);

            $this->travelSeconds(901);
            $this->check('jane@example.com', 'correct horse', '192.0.2.99')->assertStatus(200);
        }
    }

    public function test_correct_passwords_are_not_counted()
    {
        $this->configure(['cas-client.credential_check.max_failures_per_address' => 3, 'cas-client.credential_check.max_failures_per_account' => 3]);

        for ($i = 0; $i < 5; $i++) {
            $this->check('jane@example.com', 'correct horse')->assertStatus(200);
        }

        $this->check('jane@example.com', 'wrong')->assertStatus(401);
    }

    /**
     * Otherwise one address could lock everybody out of an account, and one
     * name could lock an address out of all others.
     */
    public function test_an_attempt_that_was_refused_does_not_use_up_other_limits()
    {
        $this->configure(['cas-client.credential_check.max_failures_per_account' => 6]);

        foreach (['jane@example.com', 'Jane'] as $username) {
            for ($i = 0; $i < 5; $i++) {
                $this->check($username, 'wrong', '192.0.2.1')->assertStatus(401);
            }
        }

        $this->check('jane@example.com', 'correct horse', '192.0.2.2')->assertStatus(200);

        $this->configure(['cas-client.credential_check.max_failures_per_address' => 6]);

        for ($i = 0; $i < 10; $i++) {
            $this->check('nobody', 'wrong', '192.0.2.3')->assertStatus($i < 5 ? 401 : 429);
        }

        $this->check('jane@example.com', 'correct horse', '192.0.2.3')->assertStatus(200);

        for ($i = 0; $i < 6; $i++) {
            $this->check('nobody' . $i, 'wrong', '192.0.2.4')->assertStatus(401);
        }

        $this->travelSeconds(600);

        for ($i = 0; $i < 6; $i++) {
            $this->check('jane@example.com', 'wrong', '192.0.2.4')->assertStatus(429);
        }

        // Now the first failures are 15 minutes old.
        $this->travelSeconds(301);
        $this->check('jane@example.com', 'correct horse', '192.0.2.4')->assertStatus(200);
    }

    /**
     * Lowering a counter that is gone would start one that never ends and
     * allows one failure more.
     */
    public function test_a_counter_whose_time_is_over_is_left_alone()
    {
        $this->configure(['cas-client.credential_check.max_failures_per_address' => 3]);
        $this->countHashes();
        CountingHasher::$duringNextCheck = function () {
            $this->travelSeconds(901);
        };
        $this->check('jane@example.com', 'correct horse')->assertStatus(200);

        for ($i = 0; $i < 3; $i++) {
            $this->check('nobody' . $i, 'wrong')->assertStatus(401);
        }

        $this->check('nobody', 'wrong')->assertStatus(429);
    }

    public function test_guesses_sent_at_the_same_time_are_all_counted()
    {
        foreach (['jane@example.com', 'Jane'] as $number => $nameOfSecond) {
            $address = '192.0.2.' . $number;

            for ($i = 0; $i < 4; $i++) {
                $this->check('jane@example.com', 'wrong', $address)->assertStatus(401);
            }

            $checked = [];
            $this->countHashes();
            CountingHasher::$duringNextCheck = function () use ($nameOfSecond, $address, &$checked) {
                CountingHasher::$checked = 0;
                $checked[] = $this->app->make(CredentialCheck::class)->passes($nameOfSecond, 'correct horse', $address);
                $checked[] = CountingHasher::$checked;
            };

            $this->check('jane@example.com', 'correct horse', $address)->assertStatus(200);

            $this->assertSame([false, 0], $checked, $nameOfSecond);
            $this->configure(['hashing.driver' => 'bcrypt']);
        }
    }

    /**
     * Another request can be counted at any moment, also right after this one
     * has looked at the counter.
     */
    public function test_the_counter_has_the_last_word()
    {
        foreach (['jane@example.com' => 429, 'Jane' => 401] as $username => $status) {
            $address = '192.0.2.' . $status % 256;

            for ($i = 0; $i < 4; $i++) {
                $this->check('jane@example.com', 'wrong', $address)->assertStatus(401);
            }

            $this->beforeEachRequest(function ($app) {
                $app['events']->listen(CacheHit::class, function ($event) use ($app) {
                    static $done = [];

                    if ($event->value == 4 && ! isset($done[$event->key])) {
                        $done[$event->key] = true;
                        $app['cache']->increment($event->key);
                    }
                });
            });

            $this->check($username, 'correct horse', $address)->assertStatus($status);
            $this->beforeEachRequest(function () {
            });
        }
    }

    /**
     * The file cache reads a number and writes it back in two steps. Another
     * request must not get in between, or two guesses count as one.
     */
    public function test_with_the_file_cache_only_one_request_at_a_time_counts()
    {
        $folder = $this->basePath . '/storage/framework/cache/data';
        rmdir($folder); // as on a new server
        $free = [];
        $this->beforeEachRequest(function ($app) use ($folder, &$free) {
            $app['events']->listen([CacheHit::class, KeyWritten::class], function ($event) use ($folder, &$free) {
                if (strpos($event->key, 'cas_credentials_') === 0) {
                    $free[] = flock(fopen($folder . '/cas_credentials.lock', 'c'), LOCK_EX | LOCK_NB);
                }
            });
        });

        $this->check('jane@example.com', 'wrong')->assertStatus(401);
        $this->check('jane@example.com', 'correct horse')->assertStatus(200);

        $this->assertNotEmpty($free);
        $this->assertNotContains(true, $free);
        $this->assertTrue(flock(fopen($folder . '/cas_credentials.lock', 'c'), LOCK_EX | LOCK_NB));
    }

    /**
     * Some cache stores can keep a counter for longer than its time.
     */
    public function test_a_counter_without_an_end_does_not_lock_anybody_out_for_ever()
    {
        $this->beforeEachRequest(function ($app) {
            $app['events']->listen(KeyWritten::class, function ($event) use ($app) {
                if (strpos($event->key, 'cas_credentials_') === 0 && substr($event->key, -6) !== ':timer') {
                    $app['cache']->getStore()->forever($event->key, 60);
                }
            });
        });
        $this->check('jane@example.com', 'wrong');
        $this->beforeEachRequest(function () {
        });

        $this->travelSeconds(901);

        $this->check('jane@example.com', 'correct horse')->assertStatus(200);
    }

    public function test_a_correct_password_starts_the_count_again()
    {
        for ($round = 0; $round < 3; $round++) {
            for ($i = 0; $i < 4; $i++) {
                $this->check('jane@example.com', 'wrong')->assertStatus(401);
            }

            $this->check('jane@example.com', 'correct horse')->assertStatus(200);
        }
    }

    public function test_trying_one_password_on_many_accounts_is_stopped()
    {
        $this->configure(['cas-client.credential_check.max_failures_per_address' => 10]);

        for ($i = 0; $i < 10; $i++) {
            $this->check('user' . $i . '@example.com', 'wrong')->assertStatus(401);

            // A success in between must not start the count again.
            if ($i < 9) {
                $this->check('jane@example.com', 'correct horse')->assertStatus(200);
            }
        }

        $this->check('jane@example.com', 'correct horse')->assertStatus(429);
        $this->check('jane@example.com', 'correct horse', '192.0.2.2')->assertStatus(200);
    }

    public function test_no_password_is_confirmed_when_failures_cannot_be_counted()
    {
        $this->breakTheCache(function ($app) {
            // Without the api middleware, which needs the cache itself.
            $app['router']->post('/check', [CasController::class, 'validateCredentials']);
        });

        $this->browser()->postJson('/check', ['username' => 'jane@example.com', 'password' => 'correct horse'])->assertStatus(401);
        $this->assertStringContainsString('The credential check failed', $this->log());
    }

    public function test_the_counters_hold_no_user_names_or_addresses()
    {
        $this->check('nobody@example.com', 'wrong', '203.0.113.77');

        $this->assertNotOnDisk('nobody@example.com');
        $this->assertNotOnDisk('203.0.113.77');
    }

    public function test_the_endpoint_can_be_switched_off()
    {
        $this->configure(['cas-client.credential_check.enabled' => false]);

        $this->check('jane@example.com', 'correct horse')->assertStatus(404);
    }

    public function test_a_published_copy_of_the_old_routes_cannot_switch_it_on_again()
    {
        $this->configure(['cas-client.credential_check.enabled' => false]);
        $this->beforeEachRequest(function ($app) {
            $app['router']->post('/old-route', [CasController::class, 'validateCredentials']);
        });

        $this->browser()->postJson('/old-route', ['username' => 'jane@example.com', 'password' => 'correct horse'])->assertStatus(404);
    }
}

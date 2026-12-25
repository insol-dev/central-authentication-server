<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Facades\CasClient;
use CasSystem\LaravelClient\Tests\Support\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * What the package leaves behind on the customer's systems.
 */
class StoredDataTest extends TestCase
{
    public function test_the_token_is_never_written_to_disk()
    {
        foreach ([false, true] as $cacheEnabled) {
            $this->configure(['cas-client.cache.enabled' => $cacheEnabled]);
            $token = $this->server()->issueToken();
            $browser = $this->browser();

            $browser->get('/cas/callback?token=' . $token);
            $this->assertNotOnDisk($token);

            $browser->get('/private')->assertStatus(200);
            $browser->get('/cas/user')->assertStatus(200);
            $browser->get('/api/private', ['Authorization' => 'Bearer ' . $this->server()->issueToken()])->assertStatus(200);
            $this->assertNotOnDisk($token);

            $browser->post('/cas/logout');
            $this->assertNotOnDisk($token);
            $this->assertNotOnDisk('cas_token');
        }
    }

    /**
     * Laravel keeps the address of the last page in the session. Nobody who
     * writes a callback of their own thinks of that.
     */
    public function test_the_token_is_not_kept_by_a_callback_of_the_customer()
    {
        $this->beforeEachRequest(function ($app) {
            $app['router']->get('/own-callback', function (Request $request) {
                return ['user' => CasClient::validateToken($request->query('token'))];
            })->middleware('web');
        });
        $token = $this->server()->issueToken();

        $this->browser()->get('/own-callback?lang=en&token=' . $token)->assertJsonPath('user.username', 'jane');

        $this->assertNotOnDisk($token);
        $this->assertCount(1, $this->filesContaining('/own-callback?lang=en"'));
    }

    public function test_other_tokens_in_an_address_are_left_alone()
    {
        $this->beforeEachRequest(function ($app) {
            $app['router']->get('/reset-password', function () {
                CasClient::validateToken('a.b.c');
            })->middleware('web');
        });

        $this->browser()->get('/reset-password?token=of-the-customer')->assertStatus(200);

        $this->assertCount(1, $this->filesContaining('/reset-password?token=of-the-customer'));
    }

    public function test_a_token_kept_by_an_older_version_is_removed()
    {
        foreach (['/private', '/cas/callback?token=' . $this->server()->issueToken()] as $page) {
            $browser = $this->browser();
            $browser->get('/session-of-older-version');
            $this->assertCount(1, $this->filesContaining('old.jwt.token'));

            $browser->get($page);

            $this->assertNotOnDisk('old.jwt.token');
            $this->assertSignedIn($browser);
        }
    }

    public function test_nothing_is_cached_by_default()
    {
        $token = $this->server()->issueToken();
        $this->browser()->get('/cas/callback?token=' . $token);
        $this->browser()->get('/api/private', ['Authorization' => 'Bearer ' . $this->server()->issueToken()])->assertStatus(200);
        $this->assertNotNull(CasClient::validateToken($other = $this->server()->issueToken()));

        $this->assertNull(CasClient::getUserFromToken($token));
        $this->assertNull(CasClient::getUserFromToken($other));
        $this->assertSame([], $this->cachedValues());
    }

    public function test_the_cache_settings_are_followed()
    {
        $this->configure([
            'cas-client.cache.enabled' => true,
            'cas-client.cache.ttl' => 120,
            'cas-client.cache.prefix' => 'acme_sso_',
        ]);

        $token = $this->server()->issueToken();
        CasClient::validateToken($token);
        $this->assertSame('jane', CasClient::getUserFromToken($token)['username']);

        $this->travelSeconds(119);
        $this->assertSame('jane', CasClient::getUserFromToken($token)['username']);

        $this->travelSeconds(2);
        $this->assertNull(CasClient::getUserFromToken($token));

        // MD5 names were guessable enough to be a habit worth ending; the
        // configured prefix is used and no name contains the token itself.
        $this->assertNull(cache('cas_user_' . md5($token)));
    }

    public function test_the_package_adds_no_tables_columns_or_files()
    {
        Artisan::call('migrate', ['--force' => true]);
        $schema = $this->schema();

        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken());
        $this->assertSignedIn($browser);
        $browser->post('/cas/logout');

        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame($schema, $this->schema());
        $this->assertSame(['migrations', 'users'], array_keys($schema));
        $this->assertStringNotContainsString('cas_', implode(' ', $schema));
        $this->assertSame(0, DB::table('migrations')->count());
        // The database and Laravel's sessions are all there is.
        $this->assertSame([], preg_grep(
            '#^(database/database\.sqlite|storage/framework/sessions/\w+)$#',
            array_keys($this->filesOnDisk()),
            PREG_GREP_INVERT
        ));
    }

    public function test_one_row_is_stored_per_new_person_and_this_is_all_it_holds()
    {
        foreach ([1, 2] as $visit) {
            $this->browser()->get('/cas/callback?token=' . $this->server()->issueToken(['role' => 'admin', 'phone' => '555-0100']));
        }

        $rows = DB::table('users')->get();
        $this->assertCount(1, $rows);

        $row = (array) $rows[0];
        $this->assertSame('jane', $row['name']);
        $this->assertSame('jane@example.com', $row['email']);
        $this->assertNotEmpty($row['created_at']);
        $this->assertNotEmpty($row['updated_at']);
        $this->assertNull($row['remember_token']);

        // The password is random and hashed: nobody can sign in with it.
        $this->assertSame('bcrypt', password_get_info($row['password'])['algoName']);
        $this->assertFalse(password_verify('', $row['password']));
        $this->assertSame(1, User::count());
    }

    private function schema(): array
    {
        return DB::table('sqlite_master')->where('type', 'table')->where('name', 'not like', 'sqlite_%')
            ->orderBy('name')->pluck('sql', 'name')->all();
    }

    private function filesContaining(string $needle): array
    {
        return array_filter($this->filesOnDisk(), function ($contents) use ($needle) {
            return strpos($contents, $needle) !== false;
        });
    }
}

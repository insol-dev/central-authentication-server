<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\Tests\Support\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A database that versions up to 1.0.5 have worked with: their migration added
 * four columns to the users table, and they marked the accounts they created.
 */
class UpgradeTest extends TestCase
{
    const OLD_MIGRATION = '2025_01_10_130000_add_cas_fields_to_users_table';
    const OLD_COLUMNS = ['cas_user', 'cas_username', 'cas_token', 'cas_token_expires_at'];

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:install');
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('cas_user')->default(false);
            $table->string('cas_username')->nullable();
            $table->string('cas_token')->nullable();
            $table->timestamp('cas_token_expires_at')->nullable();
        });
        DB::table('migrations')->insert(['migration' => self::OLD_MIGRATION, 'batch' => 1]);
    }

    private function addUser(string $email, bool $createdByPackage): int
    {
        return User::create([
            'name' => 'Somebody', 'email' => $email, 'password' => 'x', 'cas_user' => $createdByPackage,
        ])->id;
    }

    private function signIn(string $email)
    {
        $browser = $this->browser();
        $browser->get('/cas/callback?token=' . $this->server()->issueToken(['username' => 'jane', 'email' => $email]))
            ->assertRedirect('http://localhost/dashboard');

        return $browser->getJson('/')->json('laravel_user');
    }

    public function test_people_get_the_accounts_they_had()
    {
        $this->addUser('created@example.com', true);
        $this->addUser('Registered@Example.com', false);
        $this->addUser('linked-by-name', true);
        $before = DB::table('users')->get()->toArray();

        foreach (['created@example.com', 'Registered@Example.com', 'linked-by-name'] as $email) {
            $this->assertSame($email, $this->signIn($email));
        }

        $this->assertEquals($before, DB::table('users')->get()->toArray());
    }

    public function test_new_people_can_still_be_stored()
    {
        $this->assertSame('new@example.com', $this->signIn('new@example.com'));

        $row = DB::table('users')->first();

        foreach (self::OLD_COLUMNS as $column) {
            $this->assertEmpty($row->$column, $column);
        }
    }

    public function test_no_command_for_migrations_touches_the_columns()
    {
        $this->addUser('created@example.com', true);

        // The package no longer has the file of the old migration.
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('migrate:rollback', ['--force' => true]);

        $this->assertTrue(Schema::hasColumns('users', self::OLD_COLUMNS));
        $this->assertEquals(1, DB::table('users')->where('cas_user', true)->count());
    }
}

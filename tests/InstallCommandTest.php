<?php

namespace CasSystem\LaravelClient\Tests;

use Illuminate\Support\Facades\Artisan;

class InstallCommandTest extends TestCase
{
    const OVERWRITE = 'config/cas-client.php already exists. Overwrite it?';
    const ADD_KEYS = 'Add these keys to .env: CAS_SERVER_URL, CAS_CREATE_LOCAL_USERS, CAS_USER_DASHBOARD?';

    const ENV = "APP_NAME=Shop\nCAS_CLIENT_ID=shop\nCAS_CLIENT_SECRET=s3cret-of-the-shop";

    private function write(string $path, string $contents)
    {
        @mkdir(dirname($this->basePath . '/' . $path), 0700, true);
        file_put_contents($this->basePath . '/' . $path, $contents);
    }

    private function contents(string $path): string
    {
        return file_get_contents($this->basePath . '/' . $path);
    }

    public function test_a_first_installation()
    {
        $this->artisan('cas:install')->assertExitCode(0)->run();

        $this->assertFileEquals(__DIR__ . '/../config/cas-client.php', $this->basePath . '/config/cas-client.php');
        $this->assertFalse(is_file($this->basePath . '/.env'));
    }

    public function test_an_existing_configuration_is_only_replaced_after_a_yes()
    {
        $this->write('config/cas-client.php', '<?php return ["edited" => true];');

        $this->artisan('cas:install')->expectsQuestion(self::OVERWRITE, false)->assertExitCode(0)->run();
        $this->assertSame('<?php return ["edited" => true];', $this->contents('config/cas-client.php'));

        $this->artisan('cas:install')->expectsQuestion(self::OVERWRITE, true)->assertExitCode(0)->run();
        $this->assertFileEquals(__DIR__ . '/../config/cas-client.php', $this->basePath . '/config/cas-client.php');
    }

    public function test_an_unattended_run_replaces_nothing()
    {
        $this->write('config/cas-client.php', '<?php return ["edited" => true];');
        $this->write('.env', self::ENV);

        Artisan::call('cas:install', ['--no-interaction' => true]);

        $this->assertSame('<?php return ["edited" => true];', $this->contents('config/cas-client.php'));
        $this->assertStringStartsWith(self::ENV . "\n", $this->contents('.env'));
        $this->assertStringContainsString("\nCAS_SERVER_URL=", $this->contents('.env'));
    }

    public function test_the_env_file_is_only_changed_after_a_yes()
    {
        $this->write('.env', self::ENV);

        $this->artisan('cas:install')->expectsQuestion(self::ADD_KEYS, false)->assertExitCode(0)->run();
        $this->assertSame(self::ENV, $this->contents('.env'));

        $this->artisan('cas:install')
            ->expectsQuestion(self::OVERWRITE, false)
            ->expectsQuestion(self::ADD_KEYS, true)
            ->assertExitCode(0)->run();
        $this->assertStringStartsWith(self::ENV . "\n", $this->contents('.env'));
        $this->assertStringContainsString("\nCAS_SERVER_URL=", $this->contents('.env'));
        $this->assertSame(1, substr_count($this->contents('.env'), 'CAS_CLIENT_SECRET='));
    }

    public function test_the_secret_is_never_printed_and_no_other_file_is_touched()
    {
        $this->write('.env', self::ENV);
        $this->write('app/Models/User.php', '<?php namespace App\Models; class User {}');
        $before = $this->filesOnDisk();

        Artisan::call('cas:install', ['--no-interaction' => true]);

        $this->assertStringNotContainsString('s3cret-of-the-shop', Artisan::output());
        $this->assertStringStartsWith(self::ENV . "\nCAS_SERVER_URL=", $this->contents('.env'));

        $after = $this->filesOnDisk();
        unset($after['config/cas-client.php'], $after['.env'], $before['.env']);
        $this->assertSame($before, $after);
    }
}

<?php

namespace CasSystem\LaravelClient\Tests;

class ConfigTest extends TestCase
{
    /**
     * @dataProvider switches
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('switches')]
    public function test_each_switch_has_a_safe_default_and_follows_the_environment(string $variable, string $key, bool $default)
    {
        $this->assertSame($default, $this->configWith([])[$key]);
        $this->assertSame(! $default, $this->configWith([$variable => $default ? 'false' : 'true'])[$key]);
    }

    public static function switches(): array
    {
        return [
            ['CAS_CACHE_ENABLED', 'cache.enabled', false],
            ['CAS_ACCEPT_TOKEN_ON_ANY_URL', 'accept_token_on_any_url', false],
            ['CAS_ALLOW_USERNAME_AS_EMAIL', 'allow_username_as_email', false],
            ['CAS_CREATE_LOCAL_USERS', 'user.create_local_users', true],
            ['CAS_LOCAL_LOGIN', 'local_login', true],
            ['CAS_CREDENTIAL_CHECK_ENABLED', 'credential_check.enabled', true],
            ['CAS_LOGGING_ENABLED', 'logging.enabled', true],
            ['CAS_VERIFY_SSL', 'verify_ssl', true],
        ];
    }

    /**
     * cas:install publishes the configuration, so most customers have a file of
     * an older version. Laravel only adds what is missing on its top level: a
     * new option inside "user" would never reach them.
     */
    public function test_the_new_switches_work_with_a_config_file_of_an_older_version()
    {
        foreach (glob(__DIR__ . '/Fixtures/config-published-by-*.php') as $file) {
            $published = require $file;

            foreach (self::switches() as list($variable, $key, $default)) {
                if (! \Illuminate\Support\Arr::has($published, $key)) {
                    $this->assertSame($default, $this->configWith([], $published)[$key] ?? null, $variable);
                    $this->assertSame(! $default, $this->configWith([$variable => $default ? 'false' : 'true'], $published)[$key]);
                }
            }
        }
    }

    public function test_the_default_model_is_that_of_a_new_laravel_application()
    {
        $this->assertSame('App\Models\User', $this->configWith([])['user.model']);
        $this->assertSame('', $this->configWith(['CAS_USER_MODEL' => ''])['user.model']);
        $this->assertSame('App\User', $this->configWith(['CAS_USER_MODEL' => 'App\User'])['user.model']);
    }

    private function configWith(array $environment, array $published = []): array
    {
        $before = $_SERVER;
        $_SERVER = $environment + $_SERVER;

        try {
            // As in Illuminate\Support\ServiceProvider::mergeConfigFrom().
            return \Illuminate\Support\Arr::dot(array_merge(require __DIR__ . '/../config/cas-client.php', $published));
        } finally {
            $_SERVER = $before;
        }
    }
}

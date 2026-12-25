<?php

namespace CasSystem\LaravelClient\Tests;

use CasSystem\LaravelClient\CasClientServiceProvider;
use CasSystem\LaravelClient\Tests\Support\BrokenStore;
use CasSystem\LaravelClient\Tests\Support\Browser;
use CasSystem\LaravelClient\Tests\Support\Customer;
use CasSystem\LaravelClient\Tests\Support\Files;
use CasSystem\LaravelClient\Tests\Support\StubCasServer;
use CasSystem\LaravelClient\Tests\Support\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Testbench;

/**
 * Runs the package in an application that lives in its own temporary folder:
 * database, sessions, cache and logs are real files there, so a test can look
 * at what is left behind on the customer's disk.
 */
abstract class TestCase extends Testbench
{
    /** @var StubCasServer */
    private static $server;

    /** @var string */
    protected $basePath;

    /** @var array */
    private $settings = [];

    /** @var callable|null */
    private $beforeEachRequest;

    protected function setUp(): void
    {
        self::$server = self::$server ?: StubCasServer::start();
        self::$server->reset();

        $this->basePath = Files::makeTempDir('cas-app');

        foreach (['app', 'bootstrap/cache', 'config', 'database', 'routes', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views'] as $folder) {
            mkdir($this->basePath . '/' . $folder, 0700, true);
        }

        touch($this->basePath . '/database/database.sqlite');

        parent::setUp();

        $this->createUsersTable();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            Files::remove($this->basePath);
        }
    }

    protected function getPackageProviders($app)
    {
        return [CasClientServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app->setBasePath($this->basePath);

        $config = $app['config'];
        $config->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $config->set('app.url', 'http://localhost');
        $config->set('app.debug', false);
        $config->set('database.default', 'app');
        $config->set('database.connections.app', [
            'driver' => 'sqlite',
            'database' => $this->basePath . '/database/database.sqlite',
            'prefix' => '',
        ]);
        $config->set('session.driver', 'file');
        $config->set('session.files', $this->basePath . '/storage/framework/sessions');
        $config->set('session.lottery', [0, 100]);
        $config->set('cache.default', 'file');
        $config->set('cache.stores.file', ['driver' => 'file', 'path' => $this->basePath . '/storage/framework/cache/data']);
        $config->set('logging.default', 'single');
        $config->set('logging.channels.single', ['driver' => 'single', 'path' => $this->basePath . '/storage/logs/laravel.log', 'level' => 'debug']);
        $config->set('view.compiled', $this->basePath . '/storage/framework/views');
        $config->set('hashing.driver', 'bcrypt');
        $config->set('hashing.bcrypt.rounds', 4);
        $config->set('auth.providers.users.model', User::class);

        $config->set('cas-client.server_url', self::$server->url());
        $config->set('cas-client.client_id', StubCasServer::CLIENT_ID);
        $config->set('cas-client.client_secret', StubCasServer::CLIENT_SECRET);
        $config->set('cas-client.callback_url', 'http://localhost/cas/callback');
        $config->set('cas-client.user.model', User::class);

        foreach ($this->settings as $key => $value) {
            $config->set($key, $value);
        }

        $this->registerCustomerRoutes($app['router']);

        if ($this->beforeEachRequest) {
            ($this->beforeEachRequest)($app);
        }
    }

    /**
     * Pages of the customer's own site.
     */
    private function registerCustomerRoutes($router)
    {
        $whoAmI = function (Request $request) {
            return response()->json([
                'cas_user' => $request->hasSession() ? $request->session()->get('cas_user') : null,
                'cas_user_of_request' => $request->attributes->get('cas_user'),
                'laravel_user' => optional(Auth::user())->email,
            ]);
        };

        // What versions up to 1.0.5 put in the session.
        $router->get('/session-of-older-version', function (Request $request) {
            $request->session()->put([
                'cas_token' => 'old.jwt.token',
                'cas_user' => ['id' => 7, 'username' => 'jane', 'email' => 'jane@example.com'],
                'authenticated' => true,
            ]);
        })->middleware('web');

        $router->get('/', $whoAmI)->middleware('web');
        $router->get('/private', $whoAmI)->middleware(['web', 'cas.auth']);
        $router->get('/other-callback', $whoAmI)->middleware(['web', 'cas.auth']);
        $router->get('/api/private', $whoAmI)->middleware(['api', 'cas.auth']);
        $router->get('/api/admin', $whoAmI)->middleware(['api', 'cas.auth', 'cas.role:admin']);
    }

    protected function createUsersTable(string $emailConstraint = '', string $table = 'users')
    {
        Schema::dropIfExists($table);
        Schema::getConnection()->statement(
            'create table ' . $table . ' (
                id integer primary key autoincrement,
                name varchar not null,
                email varchar ' . $emailConstraint . ',
                email_verified_at datetime null,
                password varchar not null,
                remember_token varchar null,
                created_at datetime null,
                updated_at datetime null
            )'
        );
    }

    /**
     * A shop: the default guard signs customers in, and the users table holds
     * the staff.
     */
    protected function openShop()
    {
        $this->configure([
            'auth.providers.customers' => ['driver' => 'eloquent', 'model' => Customer::class],
            'auth.guards.web' => ['driver' => 'session', 'provider' => 'customers'],
        ]);
        $this->createUsersTable('', 'customers');

        foreach (['victim@example.com', 'jane@example.com'] as $email) {
            Customer::create(['name' => 'Customer', 'email' => $email, 'password' => 'x']);
        }
    }

    /**
     * Change the customer's configuration for the requests that follow.
     */
    protected function configure(array $settings)
    {
        $this->settings = $settings + $this->settings;
        $this->refreshApplication();
    }

    /**
     * Code of the customer that runs while their application starts.
     */
    protected function beforeEachRequest(callable $callback)
    {
        $this->beforeEachRequest = $callback;
        $this->refreshApplication();
    }

    /**
     * As if the customer's Redis server were down. Up to Laravel 10, this also
     * stops every request of the api middleware group.
     */
    protected function breakTheCache(?callable $more = null)
    {
        $this->beforeEachRequest(function ($app) use ($more) {
            $app['cache']->extend('broken', function ($app) {
                return $app['cache']->repository(new BrokenStore());
            });
            $app['config']->set('cache.stores.broken', ['driver' => 'broken']);
            $app['config']->set('cache.default', 'broken');

            if ($more) {
                $more($app);
            }
        });
    }

    protected function travelSeconds(int $seconds)
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    protected function sessionId(): string
    {
        return $this->app['session']->getId();
    }

    protected function server(): StubCasServer
    {
        return self::$server;
    }

    protected function browser(): Browser
    {
        return new Browser($this);
    }

    /**
     * @internal Used by Browser.
     */
    public function handleInNewApplication(string $method, string $uri, array $data, array $cookies, array $server, ?string $content)
    {
        $this->refreshApplication();

        return $this->call($method, $uri, $data, $cookies, [], $server, $content);
    }

    /**
     * Everything that is on the customer's disk, database included.
     */
    protected function filesOnDisk(): array
    {
        return Files::read($this->basePath);
    }

    protected function assertNotOnDisk(string $needle)
    {
        foreach ($this->filesOnDisk() as $path => $contents) {
            $this->assertStringNotContainsString($needle, $contents, 'Found in ' . $path);
        }
    }

    /**
     * What the cache holds, except for numbers: up to Laravel 10, the api
     * middleware counts all requests there.
     */
    protected function cachedValues(): array
    {
        $values = [];

        foreach ($this->filesOnDisk() as $path => $contents) {
            if (strpos($path, 'storage/framework/cache/') === 0) {
                // The first ten characters are the time of expiry.
                $values[$path] = unserialize(substr($contents, 10));
            }
        }

        return array_filter($values, function ($value) {
            return ! is_int($value);
        });
    }

    protected function log(): string
    {
        $file = $this->basePath . '/storage/logs/laravel.log';

        return is_file($file) ? file_get_contents($file) : '';
    }

    protected function bearerToken(array $casUser = []): array
    {
        return ['Authorization' => 'Bearer ' . $this->server()->issueToken($casUser)];
    }

    /**
     * A refused visitor reads why. Nothing sends them on by itself: every page
     * may start the sign-in again.
     */
    protected function assertRefused($response, int $status, string $reason)
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertStringContainsString($reason, $response->getContent());
        $this->assertStringContainsString('href="' . $this->server()->url() . '/sso/login?client_id=', $response->getContent());
    }

    protected function assertSignedIn(Browser $browser, string $username = 'jane')
    {
        $browser->get('/private')->assertStatus(200)->assertJsonPath('cas_user.username', $username);
    }

    protected function assertSignedOut(Browser $browser)
    {
        $browser->getJson('/private')->assertStatus(401);
        $browser->getJson('/')->assertStatus(200)->assertJson(['cas_user' => null, 'laravel_user' => null]);
    }
}

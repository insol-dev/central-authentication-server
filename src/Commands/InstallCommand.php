<?php

namespace CasSystem\LaravelClient\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class InstallCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'cas:install';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Install the Laravel CAS Client package';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Installing Laravel CAS Client...');

        // 1. Publish Configuration
        $this->publishConfig();

        // 2. Update .env. The package needs no tables or columns of its own and
        // does not change the User model.
        $this->updateEnvFile();

        $this->info('CAS Client installed successfully!');
    }

    protected function publishConfig()
    {
        $exists = File::exists(config_path('cas-client.php'));

        if ($exists && ! $this->confirm('config/cas-client.php already exists. Overwrite it?')) {
            $this->info('Kept your config/cas-client.php.');

            return;
        }

        $this->info('Publishing configuration...');
        $this->call('vendor:publish', [
            '--tag' => 'cas-client-config',
            '--force' => $exists,
        ]);
    }

    /**
     * Add missing keys at the end of .env. Existing values are never changed or
     * printed.
     */
    protected function updateEnvFile()
    {
        $envPath = base_path('.env');
        if (!File::exists($envPath)) {
            return;
        }

        $content = File::get($envPath);
        $newVars = [
            'CAS_SERVER_URL' => 'http://127.0.0.1:8001',
            'CAS_CLIENT_ID' => 'your_client_id',
            'CAS_CLIENT_SECRET' => 'your_client_secret',
            'CAS_CREATE_LOCAL_USERS' => 'true',
            'CAS_USER_DASHBOARD' => '/dashboard',
        ];

        $missing = array_filter($newVars, function ($key) use ($content) {
            return strpos($content, $key) === false;
        }, ARRAY_FILTER_USE_KEY);

        if (! $missing || ! $this->confirm('Add these keys to .env: ' . implode(', ', array_keys($missing)) . '?', true)) {
            return;
        }

        foreach ($missing as $key => $value) {
            File::append($envPath, "\n{$key}={$value}");
            $this->info("Added {$key} to .env");
        }
    }
}

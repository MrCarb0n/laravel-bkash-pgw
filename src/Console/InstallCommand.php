<?php

namespace Tiash\LaravelBkash\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'bkash:install';
    protected $description = 'Publish bKash config and show onboarding checklist';

    public function handle(): int
    {
        // No --force: never overwrite config/routes/views the user may have edited.
        $this->call('vendor:publish', ['--tag' => 'bkash-config']);
        $this->call('vendor:publish', ['--tag' => 'bkash-routes']);
        $this->call('vendor:publish', ['--tag' => 'bkash-views']);

        $this->info('bKash config, routes, and views published.');
        $this->newLine();

        $this->info('✅ Onboarding Checklist:');
        $this->line('  1. Edit config/bkash.php with your bKash credentials');
        $this->line('  2. Set BKASH_SANDBOX=true in .env for testing');
        $this->line('  3. Add sandbox credentials from developer.bka.sh:');
        $this->line('     - BKASH_APP_KEY');
        $this->line('     - BKASH_APP_SECRET');
        $this->line('     - BKASH_USERNAME');
        $this->line('     - BKASH_PASSWORD');
        $this->line('  4. Set BKASH_CALLBACK_URL to your public HTTPS endpoint');
        $this->line('  5. Set BKASH_WEBHOOK_TOPIC_ARN to your SNS topic ARN (required in production)');
        $this->line('  6. For production: IP whitelist your server with bKash');
        $this->line('  7. Run: php artisan bkash:test-sandbox to verify connectivity');
        $this->newLine();

        $this->warn('⚠️  Production requires:');
        $this->line('  - Static public IP whitelisted with bKash');
        $this->line('  - Public HTTPS callback URL (no localhost)');
        $this->line('  - Production credentials (different from sandbox)');

        return self::SUCCESS;
    }
}

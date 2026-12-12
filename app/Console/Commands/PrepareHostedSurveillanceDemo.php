<?php

namespace App\Console\Commands;

use Database\Seeders\SurveillanceDemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

class PrepareHostedSurveillanceDemo extends Command
{
    protected $signature = 'surveillance:prepare-hosted-demo';

    protected $description = 'Prepare fresh fictional scenarios in an explicitly isolated staging database; never sends notifications';

    public function handle(): int
    {
        if (! app()->environment(['staging', 'testing']) || ! config('surveillance.demo') || ! config('surveillance.test_mode')
            || ! str_starts_with((string) DB::connection()->getDatabaseName(), 'ahc_surveillance_demo_')) {
            $this->error('Requires staging, SURVEILLANCE_DEMO=true, SURVEILLANCE_TEST_MODE=true and a separate ahc_surveillance_demo_ database.');

            return self::FAILURE;
        }
        if (DB::getSchemaBuilder()->getTables() !== []) {
            $this->error('The target database must be completely empty. Attach a fresh demo database; existing data is never reset.');

            return self::FAILURE;
        }
        if (strlen((string) config('surveillance.demo_password')) < 12 || config('surveillance.demo_password') === SurveillanceDemoSeeder::PASSWORD) {
            $this->error('Configure a unique SURVEILLANCE_DEMO_PASSWORD of at least 12 characters.');

            return self::FAILURE;
        }
        try {
            if (Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
                $this->error('Demo migration failed. Inspect the command output.');

                return self::FAILURE;
            }
            app(SurveillanceDemoSeeder::class)->run();
            $this->info('Prepared fresh demo scenarios without sending notifications. Sign in as Admin: admin@surveillance-demo.test using SURVEILLANCE_DEMO_PASSWORD.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Demo preparation failed. Existing data was not reset. Check application logs.');

            return self::FAILURE;
        }
    }
}

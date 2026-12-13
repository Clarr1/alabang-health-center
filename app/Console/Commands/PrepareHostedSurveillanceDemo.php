<?php

namespace App\Console\Commands;

use App\Services\DemoSafety;
use Database\Seeders\SurveillanceDemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class PrepareHostedSurveillanceDemo extends Command
{
    protected $signature = 'surveillance:prepare-hosted-demo';

    protected $description = 'Prepare fresh fictional scenarios in an explicitly isolated staging database; never sends notifications';

    public function handle(): int
    {
        $phase = 'preflight';
        try {
            if (! app()->environment(['staging', 'testing']) || ! config('surveillance.demo') || ! config('surveillance.test_mode')
                || ! DemoSafety::isolatedDatabase()) {
                $this->error('Requires staging, SURVEILLANCE_DEMO=true, SURVEILLANCE_TEST_MODE=true and a separate ahc_surveillance_demo_ database.');

                return self::FAILURE;
            }
            if (DB::getSchemaBuilder()->getTables() !== []) {
                $this->error('The target database must be completely empty. Attach a fresh demo database; existing data is never reset.');

                return self::FAILURE;
            }
            if (! DemoSafety::strongPassword((string) config('surveillance.demo_password')) || config('surveillance.demo_password') === SurveillanceDemoSeeder::PASSWORD) {
                $this->error('Configure a unique SURVEILLANCE_DEMO_PASSWORD of at least 16 characters with upper/lowercase letters, numbers and symbols.');

                return self::FAILURE;
            }

            return app(DemoSafety::class)->withoutOutbound(function () use (&$phase): int {
                $phase = 'migrations';
                if (Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
                    throw new RuntimeException('Migration command failed.');
                }
                $phase = 'seeding';
                app(SurveillanceDemoSeeder::class)->run();
                $this->info('Prepared fresh demo scenarios without sending notifications. Sign in as Admin: admin@surveillance-demo.test using SURVEILLANCE_DEMO_PASSWORD.');

                return self::SUCCESS;
            });
        } catch (Throwable $exception) {
            report(new RuntimeException('Hosted demo preparation failed during '.$phase.' ('.$exception::class.').'));
            $this->error('Demo preparation failed during '.$phase.'. The target may contain partial schema; seeder data is transactional. Nothing was reset. Inspect the target using its dedicated credentials and provision a fresh empty demo database before retrying.');

            return self::FAILURE;
        }
    }
}

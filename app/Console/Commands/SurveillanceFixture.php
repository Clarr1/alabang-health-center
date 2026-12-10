<?php

namespace App\Console\Commands;

use App\Services\SurveillanceTestDataset;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Throwable;

class SurveillanceFixture extends Command
{
    protected $signature = 'surveillance:fixture {action=inspect : inspect, prepare, add-four, graph-samples, record-samples, verify, stage, live, accounts, cleanup, or recover-lock} {--dashboard : Verify server-rendered overview and chart payloads} {--mixed : Generate mixed 9/9/12/15/18 counts with family records and historical replays} {--batch= : Dataset batch token} {--category= : Existing category ID for a live consultation} {--execute : Apply a reviewed cleanup plan or recover a confirmed abandoned lock} {--legacy : Inspect or clean the strictly marked old SEW TEST fixture} {--keep-accounts : Preserve temporary test accounts when replacing a patient fixture batch}';

    protected $description = 'Prepare and verify marked local surveillance fixtures using existing approved rules; cleanup defaults to a dry run';

    public function handle(SurveillanceTestDataset $dataset): int
    {
        try {
            $result = match ($this->argument('action')) {
                'inspect' => $dataset->inspect(),
                'prepare' => $dataset->prepare((bool) $this->option('mixed')),
                'add-four' => $dataset->addFourSyndromeCases(),
                'graph-samples' => $dataset->addGraphSamples(),
                'record-samples' => $dataset->addSampleRecords(),
                'verify' => $dataset->verify((string) $this->option('batch')),
                'stage' => $dataset->live((string) $this->option('batch'), (int) $this->option('category'), stage: true),
                'accounts' => $dataset->browserAccounts((string) $this->option('batch')),
                'live' => $dataset->live((string) $this->option('batch'), (int) $this->option('category')),
                'cleanup' => $dataset->cleanup((string) $this->option('batch'), (bool) $this->option('execute'), (bool) $this->option('legacy'), (bool) $this->option('keep-accounts')),
                'recover-lock' => $dataset->recoverLock((bool) $this->option('execute')),
                default => throw new \InvalidArgumentException('Choose inspect, prepare, add-four, graph-samples, record-samples, verify, stage, live, accounts, cleanup, or recover-lock.'),
            };
            if ($this->option('dashboard')) {
                $result['dashboard'] = $dataset->dashboard();
            }
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception instanceof QueryException
                ? 'Database operation failed; transaction rolled back. See the application log. Driver code: '.($exception->errorInfo[1] ?? 'unknown')
                : $exception->getMessage());

            return self::FAILURE;
        }
    }
}

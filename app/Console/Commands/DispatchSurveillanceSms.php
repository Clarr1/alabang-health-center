<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class DispatchSurveillanceSms extends Command
{
    protected $signature = 'surveillance:sms {--check}';

    protected $description = 'Retired SEW SMS dispatcher (never sends)';

    public function handle(): int
    {
        $this->warn('SEW SMS is retired. Send email manually from the alert investigation.');

        return self::SUCCESS;
    }
}

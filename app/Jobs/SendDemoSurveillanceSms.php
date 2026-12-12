<?php

namespace App\Jobs;

use App\Models\SurveillanceAlert;
use App\Services\DemoSurveillanceSms;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendDemoSurveillanceSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $alertId, public string $token)
    {
        $this->onConnection('database');
        $this->onQueue('surveillance-sms');
    }

    public function handle(DemoSurveillanceSms $sms): void
    {
        $sms->send($this->alertId, $this->token);
    }

    public function failed(?Throwable $exception): void
    {
        $attempt = SurveillanceAlert::find($this->alertId)?->sms_notification['demo'] ?? [];
        if (! in_array($attempt['status'] ?? '', ['Pending', 'Processing'], true)) {
            return;
        }
        app(DemoSurveillanceSms::class)->update($this->alertId, $this->token, [
            'status' => 'Uncertain', 'outcome' => 'Worker stopped. Reconcile TextBee history before resending.',
        ]);
    }
}

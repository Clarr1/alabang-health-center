<?php

namespace App\Jobs;

use App\Models\SurveillanceAlert;
use App\Services\SurveillanceSms;
use App\Services\TextBee;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class RefreshSurveillanceSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $alertId)
    {
        $this->onConnection('database');
        $this->onQueue('surveillance-sms');
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(TextBee $textBee, SurveillanceSms $service): void
    {
        DB::transaction(function () use ($textBee, $service): void {
            $alert = SurveillanceAlert::lockForUpdate()->find($this->alertId);
            if (! $alert || ! in_array($alert->sms_status, ['Submitted', 'Sent'], true) || $alert->sms_due_at === null || $alert->sms_due_at->isFuture()) {
                return;
            }
            $sms = $alert->sms_notification;
            if (empty($sms['batch_id']) || $sms['provider'] !== $service->providerFingerprint() || ! $textBee->configured()) {
                return;
            }
            $result = $textBee->delivery($sms['device_id'], $sms['batch_id'], $sms['recipient'], true);
            $status = $result['status'] ?? $alert->sms_status;
            if ($alert->sms_status === 'Sent' && $status !== 'Delivered') {
                $status = 'Sent';
            }
            if (in_array($status, ['Sent', 'Delivered'], true)) {
                $sms['sent_at'] ??= now('UTC')->toIso8601String();
            }
            if ($status === 'Delivered') {
                $sms['delivered_at'] ??= now('UTC')->toIso8601String();
            }
            if ($status !== $alert->sms_status) {
                $sms['history'][] = ['at' => now('UTC')->toIso8601String(), 'status' => $status, 'outcome' => $result['outcome']];
            }
            $sms['checked_at'] = now('UTC')->toIso8601String();
            $sms['checks'] = ($sms['checks'] ?? 0) + 1;
            $sms['outcome'] = $result['outcome'] ?? 'Delivery check unavailable. No resend will be attempted.';
            $alert->update(['sms_status' => $status, 'sms_due_at' => $sms['checks'] >= 576 ? null : now('UTC')->addMinutes(5), 'sms_notification' => $sms]);
        });
    }
}

<?php

namespace App\Jobs;

use App\Models\SurveillanceAlert;
use App\Services\SurveillanceSms;
use App\Services\TextBee;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendSurveillanceSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public int $alertId)
    {
        $this->onConnection('database');
        $this->onQueue('surveillance-sms');
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(TextBee $textBee, SurveillanceSms $service): void
    {
        $notification = DB::transaction(function () use ($textBee, $service): ?array {
            $alert = SurveillanceAlert::lockForUpdate()->find($this->alertId);
            if (! $alert || $alert->sms_status !== 'Pending' || $alert->sms_due_at->isFuture()) {
                return null;
            }
            $sms = $alert->sms_notification;
            $settings = $service->settings();
            $recipient = $settings['mode'] === 'Test' ? $settings['test'] : $settings['cho'];
            if (! $settings['enabled'] || config('surveillance.demo') || ! $textBee->configured()
                || ($settings['mode'] === 'Operational' && ($settings['verified_provider'] ?? null) !== $service->providerFingerprint())
                || ! preg_match('/^\+639\d{9}$/D', $recipient) || ($settings['mode'] === 'Test' && $recipient === $settings['cho'])
                || $recipient !== $sms['recipient'] || $settings['mode'] !== $sms['mode'] || $sms['provider'] !== $service->providerFingerprint()) {
                $alert->update(['sms_status' => 'Failed', 'sms_notification' => [...$sms, 'outcome' => 'Suppressed: SMS configuration changed or is unavailable. Admin review required.']]);

                return null;
            }
            if ($sms['attempts'] >= 3) {
                $alert->update(['sms_status' => 'Failed', 'sms_notification' => [...$sms, 'outcome' => 'Automatic retry limit reached.']]);

                return null;
            }
            $sms = [...$sms, 'attempts' => $sms['attempts'] + 1, 'attempted_at' => now('UTC')->toIso8601String(),
                'device_id' => config('textbee.device_id'), 'outcome' => 'Claimed for sending. Do not resend until the outcome is known.'];
            $alert->update(['sms_status' => 'Processing', 'sms_due_at' => now('UTC')->addMinutes(5), 'sms_notification' => $sms]);

            return $sms;
        });
        if ($notification === null) {
            return;
        }
        try {
            $result = $textBee->send($notification['recipient'], $notification['body']);
        } catch (Throwable) {
            $result = ['status' => 'Uncertain', 'outcome' => 'Provider request interrupted. Review TextBee history; automatic resend is disabled.'];
        }
        if ($result['status'] === 'Pending' && $notification['attempts'] >= 3) {
            $result = ['status' => 'Failed', 'outcome' => 'Temporary provider failure persisted after three attempts.'];
        }
        $notification['history'][] = ['at' => now('UTC')->toIso8601String(), ...$result];
        DB::transaction(function () use ($notification, $result): void {
            $alert = SurveillanceAlert::lockForUpdate()->findOrFail($this->alertId);
            if ($alert->sms_status === 'Processing') {
                $alert->update([
                    'sms_status' => $result['status'],
                    'sms_due_at' => now('UTC')->addSeconds($this->backoff()[$notification['attempts'] - 1]),
                    'sms_notification' => [...$notification, ...$result],
                ]);
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            $alert = SurveillanceAlert::lockForUpdate()->find($this->alertId);
            if ($alert && $alert->sms_status === 'Processing') {
                $alert->update(['sms_status' => 'Uncertain', 'sms_notification' => [
                    ...$alert->sms_notification, 'outcome' => 'Worker stopped after claiming the SMS. Check provider history before any resend.',
                ]]);
            }
        });
    }
}

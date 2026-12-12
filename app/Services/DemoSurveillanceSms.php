<?php

namespace App\Services;

use App\Jobs\SendDemoSurveillanceSms;
use App\Models\SurveillanceAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class DemoSurveillanceSms
{
    public function enqueue(int $alertId): void
    {
        Gate::authorize('surveillance-notify');
        $mobile = app(DemoNotifications::class)->mobile();
        if (! app(TextBee::class)->configured()) {
            throw ValidationException::withMessages(['sms' => 'Configure the TextBee API key and device before sending demo SMS.']);
        }
        $token = DB::transaction(function () use ($alertId, $mobile): string {
            $alert = SurveillanceAlert::with('result.run')->lockForUpdate()->findOrFail($alertId);
            abort_unless(($alert->result?->run?->settings['test_mode'] ?? false) && ! $alert->result->run->is_replay, 422);
            $history = $alert->sms_notification ?? [];
            if (in_array($history['demo']['status'] ?? '', ['Pending', 'Processing', 'Submitted', 'Sent', 'Delivered', 'Uncertain'], true)) {
                throw ValidationException::withMessages(['sms' => 'A demo SMS is already queued, submitted, delivered or uncertain. Check its status before another send.']);
            }
            $token = (string) Str::uuid();
            $history['demo'] = ['token' => $token, 'recipient' => $mobile, 'status' => 'Pending', 'user_id' => auth()->id(),
                'attempted_at' => now()->toIso8601String(), 'body' => 'Alabang Health Center surveillance demonstration: '
                    .$alert->result->syndrome_name.', '.$alert->result->observed.' cases in 48 hours. Fictional exercise; no real outbreak is reported.',
            ];
            $history['demo_attempts'][$token] = $history['demo'];
            $alert->update(['sms_notification' => $history]);

            return $token;
        });
        try {
            SendDemoSurveillanceSms::dispatch($alertId, $token)->afterCommit();
        } catch (Throwable) {
            $this->update($alertId, $token, ['status' => 'Failed', 'outcome' => 'SMS queue unavailable. No delivery confirmed.']);
        }
    }

    public function send(int $alertId, string $token): void
    {
        $notification = DB::transaction(function () use ($alertId, $token): ?array {
            $alert = SurveillanceAlert::with('result.run')->lockForUpdate()->findOrFail($alertId);
            $history = $alert->sms_notification ?? [];
            $attempt = $history['demo'] ?? [];
            if (($attempt['token'] ?? '') !== $token || ($attempt['status'] ?? '') !== 'Pending') {
                return null;
            }
            if (! app(DemoNotifications::class)->allowsMobile($attempt['recipient'])
                || ! ($alert->result?->run?->settings['test_mode'] ?? false) || $alert->result->run->is_replay) {
                $history['demo']['status'] = 'Failed';
                $history['demo']['outcome'] = 'Demo settings, recipient or source changed; send suppressed.';
                $history['demo_attempts'][$token] = $history['demo'];
                $alert->update(['sms_notification' => $history]);

                return null;
            }
            $history['demo']['status'] = 'Processing';
            $history['demo_attempts'][$token] = $history['demo'];
            $alert->update(['sms_notification' => $history]);

            return $attempt;
        });
        if ($notification === null) {
            return;
        }
        try {
            $result = app(TextBee::class)->send($notification['recipient'], $notification['body']);
        } catch (Throwable) {
            $result = ['status' => 'Uncertain', 'outcome' => 'Provider outcome unavailable; reconcile TextBee history before resending.'];
        }
        if ($result['status'] === 'Pending') {
            $result['status'] = 'Failed';
        }
        $this->update($alertId, $token, $result + ['device_id' => config('textbee.device_id')]);
    }

    public function refresh(int $alertId): void
    {
        Gate::authorize('surveillance-notify');
        $mobile = app(DemoNotifications::class)->mobile();
        if (! app(TextBee::class)->configured()) {
            throw ValidationException::withMessages(['sms' => 'Configure TextBee before checking demo SMS delivery.']);
        }
        $attempt = SurveillanceAlert::findOrFail($alertId)->sms_notification['demo'] ?? [];
        if (($attempt['recipient'] ?? '') !== $mobile || ! in_array($attempt['status'] ?? '', ['Submitted', 'Sent'], true) || empty($attempt['batch_id'])) {
            return;
        }
        $result = app(TextBee::class)->delivery($attempt['device_id'], $attempt['batch_id'], $mobile, true);
        $this->update($alertId, $attempt['token'], ($result ?? ['outcome' => 'Delivery check unavailable; no resend attempted.']) + ['checked_at' => now()->toIso8601String()]);
    }

    /** @param array<string, mixed> $changes */
    public function update(int $alertId, string $token, array $changes): void
    {
        DB::transaction(function () use ($alertId, $token, $changes): void {
            $alert = SurveillanceAlert::lockForUpdate()->findOrFail($alertId);
            $history = $alert->sms_notification ?? [];
            if (($history['demo']['token'] ?? '') === $token) {
                $history['demo'] = [...$history['demo'], ...$changes];
                $history['demo_attempts'][$token] = $history['demo'];
                $alert->update(['sms_notification' => $history]);
            }
        });
    }
}

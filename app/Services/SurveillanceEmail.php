<?php

namespace App\Services;

use App\Jobs\SendSurveillanceEmail;
use App\Models\AuditLog;
use App\Models\SurveillanceAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SurveillanceEmail
{
    public function configurationError(): ?string
    {
        return match (true) {
            (bool) config('surveillance.preparing_demo') => 'Email is suppressed during fictional demo preparation.',
            ! config('surveillance.email.enabled') => 'SEW email is disabled. Configure SEW_EMAIL_ENABLED.',
            ! filter_var(config(config('surveillance.demo') ? 'surveillance.demo_notifications.email' : 'surveillance.email.recipient'), FILTER_VALIDATE_EMAIL) => 'Configure a valid surveillance email recipient.',
            ! config('services.resend.key') => 'Resend credentials are unavailable. Configure RESEND_API_KEY.',
            ! filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL), str_ends_with((string) config('mail.from.address'), '@example.com') => 'Configure MAIL_FROM_ADDRESS using a verified Resend sender domain.',
            default => null,
        };
    }

    public function recipient(SurveillanceAlert $alert): string
    {
        return ($alert->result?->run?->settings['test_mode'] ?? false)
            ? app(DemoNotifications::class)->email() : (string) config('surveillance.email.recipient');
    }

    /** @return array<string, string|int|float|bool|null> */
    public function snapshot(SurveillanceAlert $alert): array
    {
        $result = $alert->result;
        abort_unless($result?->run && ! $result->run->is_replay, 422, 'A saved non-replay SEW alert is required.');
        $isDemo = (bool) ($result->run->settings['test_mode'] ?? false);
        abort_if(config('surveillance.demo') && ! $isDemo, 422, 'An isolated demonstration may notify only about its saved test alerts.');
        abort_if($isDemo && ! app(DemoNotifications::class)->enabled(), 422, 'Test-mode alerts cannot be emailed to the City Health Office.');

        return [
            'reference' => $alert->reference, 'syndrome' => $result->syndrome_name,
            'classification' => $result->outcome, 'observed' => $result->observed,
            'expected' => $result->expected, 'minimum' => $result->calculation['minimum_case_threshold'] ?? null,
            'period' => $result->run->window_start->setTimezone('Asia/Manila')->format('d M Y H:i').' to '.$result->run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i').' PHT',
            'detected' => ($alert->detected_at ?? $alert->created_at)->setTimezone('Asia/Manila')->format('d M Y H:i').' PHT',
            'investigation' => $alert->status,
            'contact' => config('surveillance.email.contact', ''),
        ] + ($isDemo ? ['is_demo' => true] : []);
    }

    /** @param array<string, mixed> $confirmation */
    public function enqueue(int $alertId, array $confirmation): void
    {
        Gate::authorize('surveillance-notify');
        DB::transaction(function () use ($alertId, $confirmation): void {
            $alert = SurveillanceAlert::with('result.run')->lockForUpdate()->findOrFail($alertId);
            $history = $alert->email_notifications ?? [];
            $token = $confirmation['token'];
            if (isset($history[$token])) {
                return;
            }
            $recipient = $this->recipient($alert);
            if ($recipient !== $confirmation['recipient'] || $this->snapshot($alert) !== $confirmation['snapshot']
                || count($history) !== $confirmation['history_count']) {
                throw ValidationException::withMessages(['email' => 'Alert, recipient, or notification history changed. Open Send Alert and confirm again.']);
            }
            foreach ($history as $attempt) {
                if ($attempt['recipient'] === $recipient && in_array($attempt['status'], ['Pending', 'Processing', 'Uncertain'], true)) {
                    throw ValidationException::withMessages(['email' => 'A notification is pending or its outcome is uncertain. Reconcile provider history before resending.']);
                }
            }
            $error = $this->configurationError();
            $subject = (($confirmation['snapshot']['is_demo'] ?? false) ? '[DEMO] ' : '').'[SEW ALERT] Possible Unusual Increase in '.$confirmation['snapshot']['syndrome'].' - Alabang Health Center';
            $history[$token] = [
                'id' => $token, 'alert_id' => $alertId, 'recipient' => $recipient, 'subject' => $subject,
                'type' => 'SEW email', 'user_id' => auth()->id(), 'user_name' => auth()->user()->name,
                'attempted_at' => now()->toIso8601String(), 'status' => $error ? 'Failed' : 'Pending',
                'message_id' => null, 'failure' => $error, 'snapshot' => $confirmation['snapshot'],
                'from_address' => config('mail.from.address'), 'from_name' => config('mail.from.name'),
            ];
            $alert->update(['email_notifications' => $history]);
            AuditLog::forceCreate([
                'user_id' => auth()->id(), 'user_name' => auth()->user()->name, 'action' => 'UPDATE',
                'module' => 'Syndromic Surveillance', 'record_type' => 'SurveillanceAlert', 'record_id' => $alertId,
                'record_description' => 'SEW email notification requested', 'changed_fields' => ['email_notification'],
                'previous_values' => [], 'new_values' => ['attempt_id' => $token, 'status' => $history[$token]['status']], 'created_at' => now(),
            ]);
            if (! $error) {
                DB::afterCommit(function () use ($alertId, $token): void {
                    try {
                        SendSurveillanceEmail::dispatch($alertId, $token);
                    } catch (Throwable) {
                        $this->updateAttempt($alertId, $token, ['status' => 'Failed', 'failure' => 'Email queue unavailable. Confirm a new attempt after the queue is restored.']);
                    }
                });
            }
        });
    }

    /** @return array<string, mixed> */
    public function confirmation(int $alertId): array
    {
        Gate::authorize('surveillance-notify');
        $alert = SurveillanceAlert::with('result.run')->findOrFail($alertId);

        return ['token' => (string) Str::uuid(), 'recipient' => $this->recipient($alert),
            'snapshot' => $this->snapshot($alert), 'history_count' => count($alert->email_notifications ?? [])];
    }

    /** @param array<string, mixed> $changes */
    public function updateAttempt(int $alertId, string $token, array $changes): void
    {
        DB::transaction(function () use ($alertId, $token, $changes): void {
            $alert = SurveillanceAlert::lockForUpdate()->findOrFail($alertId);
            $history = $alert->email_notifications;
            $history[$token] = [...$history[$token], ...$changes];
            $alert->update(['email_notifications' => $history]);
        });
    }
}

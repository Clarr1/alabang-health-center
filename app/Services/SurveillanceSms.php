<?php

namespace App\Services;

use App\Jobs\SendSurveillanceSms;
use App\Models\AuditLog;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class SurveillanceSms
{
    /** @return array{enabled: bool, mode: string, cho: string, test: string, verified_provider?: ?string} */
    public function settings(): array
    {
        return array_replace(['enabled' => false, 'mode' => 'Test', 'cho' => '', 'test' => ''], SurveillanceSetting::findOrFail(1)->sms ?? []);
    }

    public function providerFingerprint(): string
    {
        return hash_hmac('sha256', implode('|', [config('textbee.base_url'), config('textbee.device_id'), config('textbee.api_key')]), config('app.key'));
    }

    /** @param array{enabled: bool, mode: string, cho: string, test: string, authorized: bool} $data */
    public function saveSettings(array $data): void
    {
        Gate::authorize('surveillance-manage');
        $validated = Validator::make($data, [
            'enabled' => ['required', 'boolean'], 'mode' => ['required', Rule::in(['Test', 'Operational'])],
            'cho' => ['nullable', 'regex:/^\+639\d{9}$/D'], 'test' => ['nullable', 'regex:/^\+639\d{9}$/D', 'different:cho'],
            'authorized' => ['required', 'boolean'],
        ])->validate();
        if ($validated['enabled']) {
            $recipient = $validated['mode'] === 'Test' ? $validated['test'] : $validated['cho'];
            if (! $recipient || ! app(TextBee::class)->configured()) {
                throw ValidationException::withMessages(['sms' => 'A valid recipient and enabled TextBee credentials/device are required.']);
            }
            if ($validated['mode'] === 'Operational') {
                $successfulTest = SurveillanceAlert::whereIn('sms_status', ['Sent', 'Delivered'])->where('updated_at', '>=', now()->subDays(7))->get()->contains(function (SurveillanceAlert $alert) use ($validated): bool {
                    $sms = $alert->sms_notification;

                    return ($sms['mode'] ?? '') === 'Test' && ($sms['recipient'] ?? '') === $validated['test']
                        && ($sms['provider'] ?? '') === $this->providerFingerprint()
                        && isset($sms['sent_at']) && CarbonImmutable::parse($sms['sent_at'])->gt(now()->subDays(7));
                });
                if (! $validated['authorized'] || ! $successfulTest || app(TextBee::class)->checkDevice()['status'] !== 'Ready') {
                    throw ValidationException::withMessages(['sms' => 'Verify the official CHO number and authorization, confirm a Sent/Delivered test from this provider within seven days, and check the Android device.']);
                }
            }
        }
        $validated['verified_provider'] = $validated['enabled'] && $validated['mode'] === 'Operational' ? $this->providerFingerprint() : null;
        unset($validated['authorized']);
        DB::transaction(function () use ($validated): void {
            $setting = SurveillanceSetting::lockForUpdate()->findOrFail(1);
            $before = $setting->sms ?? [];
            $setting->update(['sms' => $validated, 'updated_by' => auth()->id()]);
            $this->audit('SMS recipient/configuration changed', ['before' => $this->maskedSettings($before), 'after' => $this->maskedSettings($validated)]);
        });
    }

    /** @param array<string, mixed> $settings @return array<string, mixed> */
    private function maskedSettings(array $settings): array
    {
        foreach (['cho', 'test'] as $field) {
            $settings[$field] = self::mask($settings[$field] ?? '');
        }

        return $settings;
    }

    public static function mask(string $number): string
    {
        return $number === '' ? 'Not configured' : '+63******'.substr($number, -4);
    }

    public function enqueue(int $alertId): void
    {
        DB::transaction(function () use ($alertId): void {
            $alert = SurveillanceAlert::with('result.run')->lockForUpdate()->findOrFail($alertId);
            if ($alert->sms_status !== null || ! $this->isSignificant($alert)) {
                return;
            }
            $settings = $this->settings();
            $recipient = $settings['mode'] === 'Test' ? $settings['test'] : $settings['cho'];
            $ready = $settings['enabled'] && ! config('surveillance.demo') && app(TextBee::class)->configured()
                && ($settings['mode'] !== 'Operational' || ($settings['verified_provider'] ?? null) === $this->providerFingerprint())
                && preg_match('/^\+639\d{9}$/D', $recipient) && ($settings['mode'] !== 'Test' || $recipient !== $settings['cho']);
            $alert->update([
                'sms_status' => $ready ? 'Pending' : 'Failed', 'sms_due_at' => now('UTC'),
                'sms_notification' => [
                    'recipient' => $recipient, 'mode' => $settings['mode'], 'body' => $this->body($alert, $settings['mode']),
                    'queued_at' => now('UTC')->toIso8601String(), 'attempts' => 0, 'history' => [],
                    'provider' => $this->providerFingerprint(),
                    'outcome' => $ready ? 'Queued for background delivery.' : 'SMS disabled or recipient/provider not configured. No send attempted.',
                ],
            ]);
            if ($ready) {
                DB::afterCommit(fn () => $this->dispatch($alert->id));
            }
        });
    }

    public function body(SurveillanceAlert $alert, string $mode): string
    {
        $result = $alert->result;
        $start = $result->run->window_start->setTimezone('Asia/Manila')->format('d M Y H:i');
        $end = $result->run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i');
        $syndrome = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($result->syndrome_name))), 0, 100);

        return ($mode === 'Test' ? "TEST ONLY\n" : '')."ALABANG HEALTH CENTER - SYNDROMIC EARLY WARNING ALERT\nUnusual increase: {$syndrome}\nObserved Cases: {$result->observed}\nExpected Baseline: ".number_format($result->expected, 2, '.', '')."\nPeriod: {$start} - {$end} PHT\nLocation: Barangay Alabang, Muntinlupa City\nAlert Level: {$result->outcome}\nPlease review and coordinate public health action.\nAutomated early warning, not a confirmed outbreak declaration.";
    }

    public function dispatch(int $alertId): void
    {
        try {
            SendSurveillanceSms::dispatch($alertId)->onConnection('database')->onQueue('surveillance-sms');
        } catch (Throwable) {
            report(new \RuntimeException('Surveillance SMS queue unavailable; the scheduled dispatcher will recover the pending notification.'));
        }
    }

    public function test(int $alertId): void
    {
        Gate::authorize('surveillance-manage');
        $settings = $this->settings();
        if (! $settings['enabled'] || $settings['mode'] !== 'Test') {
            throw ValidationException::withMessages(['sms' => 'Save enabled Test mode and an authorized test recipient first.']);
        }
        DB::transaction(function () use ($alertId, $settings): void {
            $alert = SurveillanceAlert::with('result.run')->lockForUpdate()->findOrFail($alertId);
            if (! $this->canTest($alert)) {
                throw ValidationException::withMessages(['smsTestAlertId' => 'Select a significant, non-replay alert with no previous SMS or a failed, never-sent notification.']);
            }
            if ($alert->sms_status === 'Failed') {
                $this->retry($alert->id);
            } else {
                $this->enqueue($alert->id);
            }
            $this->audit('SMS controlled test queued', ['alert_id' => $alertId, 'recipient' => self::mask($settings['test'])]);
        });
    }

    public function canTest(SurveillanceAlert $alert): bool
    {
        return ($alert->sms_status === null || ($alert->sms_status === 'Failed' && empty($alert->sms_notification['sent_at'])))
            && $this->isSignificant($alert);
    }

    private function isSignificant(SurveillanceAlert $alert): bool
    {
        $result = $alert->result;

        return $result?->run !== null && ! $result->run->is_replay
            && in_array($result->outcome, ['Alert', 'Signal'], true)
            && $result->expected !== null && $result->adjusted_probability !== null
            && $result->adjusted_probability <= ($result->run->settings['alpha'] ?? 0)
            && $result->observed > $result->expected;
    }

    public function retry(int $alertId): void
    {
        Gate::authorize('surveillance-manage');
        DB::transaction(function () use ($alertId): void {
            $alert = SurveillanceAlert::lockForUpdate()->findOrFail($alertId);
            $sms = $alert->sms_notification;
            if ($alert->sms_status !== 'Failed' || ! empty($sms['sent_at'])) {
                throw ValidationException::withMessages(['sms' => 'Only a confirmed failed, never-sent SMS can be retried. Unknown outcomes must be reconciled with TextBee first.']);
            }
            $settings = $this->settings();
            $recipient = $settings['mode'] === 'Test' ? $settings['test'] : $settings['cho'];
            if (! $settings['enabled']) {
                throw ValidationException::withMessages(['sms' => 'Enable surveillance SMS and save SMS settings before retrying.']);
            }
            if (! config('textbee.enabled')) {
                throw ValidationException::withMessages(['sms' => 'TextBee is disabled on the server. Set TEXTBEE_ENABLED=true in .env and clear cached configuration before retrying.']);
            }
            if (! app(TextBee::class)->configured()) {
                throw ValidationException::withMessages(['sms' => 'TextBee credentials are incomplete. Configure TEXTBEE_API_KEY and TEXTBEE_DEVICE_ID on the server before retrying.']);
            }
            if (! $recipient) {
                throw ValidationException::withMessages(['sms' => 'Save a recipient for the selected SMS notification mode before retrying.']);
            }
            $history = $sms['history'] ?? [];
            $history[] = ['at' => now('UTC')->toIso8601String(), 'status' => 'Failed', 'outcome' => $sms['outcome'], 'recipient' => $sms['recipient'], 'body' => $sms['body']];
            $history[] = ['at' => now('UTC')->toIso8601String(), 'status' => 'Pending', 'outcome' => 'Admin requested retry.'];
            $alert->update(['sms_status' => 'Pending', 'sms_due_at' => now('UTC'), 'sms_notification' => [
                ...$sms, 'recipient' => $recipient, 'mode' => $settings['mode'], 'body' => $this->body($alert, $settings['mode']),
                'provider' => $this->providerFingerprint(), 'attempts' => 0, 'checks' => 0, 'batch_id' => null, 'history' => $history,
                'queued_at' => now('UTC')->toIso8601String(), 'outcome' => 'Admin requested retry.',
            ]]);
            $this->audit('SMS manual retry', ['alert_id' => $alertId, 'recipient' => self::mask($recipient)]);
            DB::afterCommit(fn () => $this->dispatch($alertId));
        });
    }

    /** @param array<string, mixed> $details */
    private function audit(string $description, array $details): void
    {
        AuditLog::forceCreate([
            'user_id' => auth()->id(), 'user_name' => auth()->user()->name, 'action' => 'UPDATE',
            'module' => 'Syndromic Surveillance', 'record_type' => 'SurveillanceSms', 'record_id' => null,
            'record_description' => $description, 'changed_fields' => array_keys($details),
            'previous_values' => [], 'new_values' => $details, 'created_at' => now(),
        ]);
    }
}

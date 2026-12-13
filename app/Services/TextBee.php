<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class TextBee
{
    public static function body(string $type, CarbonImmutable $scheduledAt): string
    {
        $date = $scheduledAt->setTimezone('Asia/Manila')->format('d M Y, h:i A');
        $prefix = match ($type) {
            'Cancellation' => 'Cancelled: check-up',
            'Reschedule' => 'Updated check-up:',
            'Reminder' => 'Reminder: check-up',
            default => 'Check-up confirmed:',
        };

        return "Alabang Health Center: {$prefix} {$date} (PH). ".($type === 'Cancellation' ? 'Contact the health center to rebook.' : 'Bring your health center ID. Arrive 10 min early.');
    }

    public function configured(): bool
    {
        return ! config('surveillance.preparing_demo') && (bool) config('textbee.enabled') && filled(config('textbee.api_key')) && filled(config('textbee.device_id'));
    }

    /** @return array{status: string, outcome: string} */
    public function checkDevice(): array
    {
        if (! $this->configured()) {
            return ['status' => 'Failed', 'outcome' => 'TextBee disabled or API key/device ID missing.'];
        }
        try {
            $response = $this->client()->get('/gateway/devices/'.rawurlencode(config('textbee.device_id')));
        } catch (ConnectionException) {
            return ['status' => 'Pending', 'outcome' => 'Device check connection failed. No send attempted.'];
        }
        if (! $response->successful()) {
            return ['status' => in_array($response->status(), [429, 500, 502, 503, 504], true) ? 'Pending' : 'Failed',
                'outcome' => match ($response->status()) {
                    401, 403 => 'Device check rejected credentials/account permissions (HTTP '.$response->status().').',
                    404 => 'Device not found on this account (HTTP 404).',
                    default => 'Device check failed (HTTP '.$response->status().'). No send attempted.',
                }];
        }
        if ($response->json('data.enabled') !== true) {
            return ['status' => 'Failed', 'outcome' => 'Device unavailable or disabled. Enable the Android gateway.'];
        }
        $heartbeat = $response->json('data.lastHeartbeat');
        try {
            if (is_string($heartbeat) && CarbonImmutable::parse($heartbeat)->lt(now()->subMinutes(90))) {
                return ['status' => 'Pending', 'outcome' => 'Android heartbeat stale. Check internet, battery restrictions, app and SIM.'];
            }
        } catch (\Throwable) {
            return ['status' => 'Failed', 'outcome' => 'Invalid device heartbeat. Inspect TextBee device health.'];
        }
        if ($response->json('data.networkInfo.networkType') === 'none') {
            return ['status' => 'Pending', 'outcome' => 'Android reports no network. No send attempted.'];
        }

        return ['status' => 'Ready', 'outcome' => 'Credentials accepted; device enabled. '.($heartbeat ? 'Recent heartbeat. ' : 'No heartbeat; online state unverified. ').'SIM credit, SMS permissions and delivery require a controlled test.'];
    }

    private function client(): PendingRequest
    {
        if (app()->runningUnitTests()) {
            Http::preventStrayRequests();
        }

        return Http::baseUrl(rtrim(config('textbee.base_url'), '/'))
            ->withHeaders(['x-api-key' => config('textbee.api_key')])->acceptJson()->asJson()->connectTimeout(5)->timeout(15)
            ->withOptions(['allow_redirects' => false]);
    }

    /** @return array{status: string, outcome: string, batch_id?: string} */
    public function send(string $recipient, string $body): array
    {
        if (config('surveillance.demo')) {
            if (! app(DemoNotifications::class)->allowsMobile($recipient)) {
                return ['status' => 'Failed', 'outcome' => 'Demo SMS is restricted to the configured presentation mobile number.'];
            }
            $body = '[DEMO] '.$body;
        }
        $device = $this->checkDevice();
        if ($device['status'] !== 'Ready') {
            return $device;
        }
        try {
            $response = $this->client()->post('/gateway/send-sms', [
                'deviceId' => config('textbee.device_id'), 'recipients' => [$recipient], 'message' => $body,
            ]);
        } catch (ConnectionException) {
            return ['status' => 'Uncertain', 'outcome' => 'Send response unavailable. Check TextBee history before sending again.'];
        }
        if ($response->successful()) {
            $batchId = $response->json('data.smsBatchId');
            if (is_string($batchId) && $batchId !== '' && $response->json('data.success') === true) {
                return ['status' => 'Submitted', 'batch_id' => $batchId, 'outcome' => 'Accepted by TextBee; delivery not yet confirmed.'];
            }

            return ['status' => 'Uncertain', 'outcome' => 'Response did not include a verifiable batch. Check TextBee history.'];
        }

        return match ($response->status()) {
            400 => ['status' => 'Failed', 'outcome' => 'TextBee rejected the request. Verify device, SMS permissions and account setup.'],
            401, 403, 404, 422 => ['status' => 'Failed', 'outcome' => 'TextBee rejected the request. Verify configuration and recipient.'],
            429 => ['status' => 'Pending', 'outcome' => 'TextBee rate limit: retry deferred.'],
            default => ['status' => 'Uncertain', 'outcome' => 'TextBee outcome unknown. Check provider history before sending again.'],
        };
    }

    /** @return array{status: string, outcome: string}|null */
    public function delivery(string $deviceId, string $batchId, string $recipient, bool $distinguishSent = false): ?array
    {
        try {
            $response = $this->client()->get('/gateway/devices/'.rawurlencode($deviceId).'/sms-batch/'.rawurlencode($batchId));
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $messages = $response->json('data.messages');
        if (! is_array($messages)) {
            return null;
        }
        foreach ($messages as $message) {
            if (! is_array($message) || ($message['recipient'] ?? null) !== $recipient) {
                continue;
            }

            return match ($message['status'] ?? null) {
                'sent' => ['status' => $distinguishSent ? 'Sent' : 'Submitted', 'outcome' => 'Android device reports carrier accepted the SMS; delivery not confirmed.'],
                'delivered' => ['status' => 'Delivered', 'outcome' => 'Carrier confirmed delivery.'],
                'failed' => ['status' => 'Failed', 'outcome' => 'TextBee reports delivery failure. Verify contact and sending device.'],
                'unknown' => ['status' => 'Submitted', 'outcome' => 'TextBee has no device result yet. Do not resend automatically.'],
                default => ['status' => 'Submitted', 'outcome' => 'Awaiting carrier delivery confirmation.'],
            };
        }

        return null;
    }
}

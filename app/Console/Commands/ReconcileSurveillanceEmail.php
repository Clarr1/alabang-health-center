<?php

namespace App\Console\Commands;

use App\Models\SurveillanceAlert;
use App\Services\SurveillanceEmail;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class ReconcileSurveillanceEmail extends Command
{
    protected $signature = 'surveillance:email-status';

    protected $description = 'Read Resend delivery status for accepted SEW emails (never sends)';

    public function handle(SurveillanceEmail $service): int
    {
        if (! config('services.resend.key')) {
            return self::FAILURE;
        }
        SurveillanceAlert::whereNotNull('email_notifications')->chunkById(100, function ($alerts) use ($service): void {
            foreach ($alerts as $alert) {
                foreach ($alert->email_notifications ?? [] as $token => $attempt) {
                    if ($attempt['status'] === 'Processing' && CarbonImmutable::parse($attempt['processing_at'])->lt(now()->subMinutes(5))) {
                        $service->updateAttempt($alert->id, $token, ['status' => 'Uncertain', 'failure' => 'Worker interrupted. Reconcile Resend history before resending.']);
                    }
                    if ($attempt['status'] !== 'Accepted' || empty($attempt['message_id']) || CarbonImmutable::parse($attempt['attempted_at'])->lt(now()->subDays(7))) {
                        continue;
                    }
                    try {
                        $response = Http::withToken(config('services.resend.key'))->acceptJson()->timeout(15)->get('https://api.resend.com/emails/'.rawurlencode($attempt['message_id']));
                        if (! $response->successful() || $response->json('id') !== $attempt['message_id']) {
                            continue;
                        }
                        $event = $response->json('last_event');
                        $status = match ($event) {
                            'delivered', 'opened', 'clicked' => 'Delivered',
                            'bounced', 'failed', 'suppressed', 'complained' => 'Failed',
                            default => null,
                        };
                        if ($status) {
                            $service->updateAttempt($alert->id, $token, ['status' => $status, 'provider_event' => $event,
                                'checked_at' => now()->toIso8601String(), 'failure' => $status === 'Failed' ? 'Resend reported '.$event.'.' : null]);
                        }
                    } catch (Throwable) {
                        continue;
                    }
                }
            }
        });

        return self::SUCCESS;
    }
}

<?php

namespace App\Jobs;

use App\Mail\SurveillanceAlertMail;
use App\Models\SurveillanceAlert;
use App\Services\SurveillanceEmail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Resend\Exceptions\ErrorException;
use Throwable;

class SendSurveillanceEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $alertId, public string $token)
    {
        $this->onConnection('database');
        $this->onQueue('surveillance-email');
    }

    public function handle(SurveillanceEmail $service): void
    {
        $notification = DB::transaction(function () use ($service): ?array {
            $alert = SurveillanceAlert::lockForUpdate()->findOrFail($this->alertId);
            $history = $alert->email_notifications ?? [];
            $notification = $history[$this->token] ?? null;
            if (! $notification || $notification['status'] !== 'Pending') {
                return null;
            }
            $error = $service->configurationError();
            if ($notification['recipient'] !== config('surveillance.email.recipient') || $notification['from_address'] !== config('mail.from.address')) {
                $error = 'Email configuration changed. Confirm a new notification with the current configuration.';
            }
            $history[$this->token]['status'] = $error ? 'Failed' : 'Processing';
            $history[$this->token]['failure'] = $error;
            $history[$this->token]['processing_at'] = now()->toIso8601String();
            $alert->update(['email_notifications' => $history]);

            return $error ? null : $notification;
        });
        if (! $notification) {
            return;
        }
        try {
            $sent = Mail::mailer('resend')->to($notification['recipient'])->send(new SurveillanceAlertMail($notification));
            $messageId = $sent?->getSymfonySentMessage()->getOriginalMessage()->getHeaders()->get('X-Resend-Email-ID')?->getBodyAsString();
            $service->updateAttempt($this->alertId, $this->token, [
                'status' => $messageId ? 'Accepted' : 'Uncertain', 'message_id' => $messageId,
                'submitted_at' => now()->toIso8601String(),
                'failure' => $messageId ? null : 'Provider response did not contain an email ID. Reconcile in Resend before resending.',
            ]);
        } catch (Throwable $exception) {
            $previous = $exception->getPrevious();
            $code = $previous instanceof ErrorException ? $previous->getErrorCode() : (int) $exception->getCode();
            $rejected = in_array($code, [400, 401, 403, 404, 422, 429], true);
            $service->updateAttempt($this->alertId, $this->token, [
                'status' => $rejected ? 'Failed' : 'Uncertain',
                'failure' => $rejected ? 'Resend rejected the request (HTTP '.$code.'). Review credentials, sender domain, recipient, or rate limits before retrying.' : 'Provider outcome is uncertain. Review Resend history before any resend. Automatic retries are disabled.',
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $alert = SurveillanceAlert::find($this->alertId);
        $status = $alert?->email_notifications[$this->token]['status'] ?? null;
        if (in_array($status, ['Pending', 'Processing'], true)) {
            app(SurveillanceEmail::class)->updateAttempt($this->alertId, $this->token, [
                'status' => $status === 'Pending' ? 'Failed' : 'Uncertain',
                'failure' => 'Worker stopped. Review provider history before resending.',
            ]);
        }
    }
}

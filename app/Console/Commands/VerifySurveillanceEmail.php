<?php

namespace App\Console\Commands;

use App\Services\SurveillanceEmail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class VerifySurveillanceEmail extends Command
{
    protected $signature = 'surveillance:email-check';

    protected $description = 'Verify Resend credentials and sender domain without sending email';

    public function handle(SurveillanceEmail $service): int
    {
        $this->line('Laravel API key loaded: '.(config('services.resend.key') ? 'yes' : 'no'));
        $this->line('Sender: '.config('mail.from.address').' ('.config('mail.from.name').')');
        $this->line('SEW recipient configured and valid: '.(filter_var(config('surveillance.email.recipient'), FILTER_VALIDATE_EMAIL) ? 'yes' : 'no'));
        if (! config('services.resend.key')) {
            $this->error('RESEND_API_KEY is missing.');

            return self::FAILURE;
        }
        try {
            app('resend');
            $this->line('Resend integration initialized.');
            $response = Http::withToken(config('services.resend.key'))->acceptJson()->timeout(20)->get('https://api.resend.com/domains');
            if (! $response->successful()) {
                $this->error('Resend domain verification unavailable (HTTP '.$response->status().'). A restricted sending key may not permit domain reads; otherwise check the key. No email sent.');

                return self::FAILURE;
            }
            $this->info('Resend accepted the API key (read-only domains request).');
            foreach ($response->json('data', []) as $item) {
                $this->line('Account domain: '.$item['name'].' - '.$item['status']);
            }
            $domain = strtolower(substr(strrchr((string) config('mail.from.address'), '@') ?: '', 1));
            $domains = collect($response->json('data', []));
            $sender = $domains->first(fn (array $item): bool => strtolower($item['name']) === $domain);
            $verified = ($sender['status'] ?? null) === 'verified';
            $testingSender = strtolower((string) config('mail.from.address')) === 'onboarding@resend.dev';
            if ($testingSender) {
                $this->warn('Resend shared testing sender selected. Recipient must be the email associated with your Resend account; account ownership is not verified by this domain check.');
            } else {
                $this->line('Sender domain verified: '.($verified ? 'yes' : 'no (not verified or not present in this domain-list page)'));
            }
            $error = $service->configurationError();
            if ($error) {
                $this->warn($error);
            }

            return ($verified || $testingSender) && ! $error ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('Resend verification could not complete. Check network and configuration. No email sent; provider error details suppressed.');

            return self::FAILURE;
        }
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DemoNotifications
{
    public function enabled(): bool
    {
        $database = (string) DB::connection()->getDatabaseName();

        return SurveillanceEligibility::isTestMode() && (bool) config('surveillance.demo')
            && (bool) config('surveillance.demo_notifications.enabled')
            && (str_starts_with($database, 'ahc_surveillance_demo_') || (app()->environment('testing') && $database === ':memory:'));
    }

    public function email(): string
    {
        $email = trim((string) config('surveillance.demo_notifications.email'));
        if (! $this->enabled() || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => 'Enable isolated demo notifications and configure SURVEILLANCE_DEMO_EMAIL.']);
        }

        return $email;
    }

    public function mobile(): string
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages(['mobile' => 'Live demo notifications are disabled or the database is not isolated.']);
        }

        return FollowUpWorkflow::normalizeMobile((string) config('surveillance.demo_notifications.mobile'));
    }

    public function allowsMobile(string $mobile): bool
    {
        try {
            return FollowUpWorkflow::normalizeMobile($mobile) === $this->mobile();
        } catch (ValidationException) {
            return false;
        }
    }
}

<?php

namespace App\Services;

use App\Models\PatientInformation;
use App\Models\SurveillanceAlert;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class DemoSafety
{
    public static function fictionalPatient(PatientInformation $patient): bool
    {
        return str_starts_with($patient->first_name, 'SIMULATED ')
            || $patient->medicalRecords()->where('consultation_notes', 'like', 'FICTIONAL TEST RECORD. SEW TEST.%')->exists()
            || $patient->prenatalRecords()->where('patient_snapshot->name', 'like', 'SIMULATED %')->exists()
            || $patient->vaccineRecords()->where('patient_snapshot->name', 'like', 'SIMULATED %')->exists();
    }

    public static function explanationError(SurveillanceAlert $alert): ?string
    {
        if (config('surveillance.preparing_demo')) {
            return 'AI is suppressed during fictional demo preparation.';
        }
        if ((config('surveillance.demo') || $alert->mode === 'test' || ($alert->result?->run?->settings['test_mode'] ?? false))
            && ! app(DemoNotifications::class)->enabled()) {
            return 'Demo/test AI is disabled. Explicitly enable isolated demo notifications before retrying.';
        }

        return null;
    }

    public static function isolatedDatabase(): bool
    {
        $database = (string) DB::connection()->getDatabaseName();

        return preg_match('/\Aahc_surveillance_demo_[a-zA-Z0-9_]+\z/', $database) === 1
            || (app()->environment('testing') && $database === ':memory:');
    }

    public static function strongPassword(string $password): bool
    {
        return count(array_unique(str_split($password))) >= 8
            && Validator::make(['password' => $password], [
                'password' => ['required', Password::min(16)->mixedCase()->numbers()->symbols()],
            ])->passes();
    }

    public function withoutOutbound(Closure $prepare): mixed
    {
        $overrides = [
            'surveillance.preparing_demo' => true,
            'surveillance.demo_notifications.enabled' => false,
            'surveillance.email.enabled' => false,
            'textbee.enabled' => false,
            'mail.default' => 'array',
            'cache.default' => 'array',
        ];
        $previous = [];
        foreach (array_keys($overrides) as $key) {
            $previous[$key] = config($key);
        }
        config($overrides);
        try {
            return $prepare();
        } finally {
            config($previous);
        }
    }
}

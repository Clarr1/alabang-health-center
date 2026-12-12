<?php

use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Database\Seeders\SurveillanceDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

it('normalizes existing demo addresses while preserving other patient addresses and encounter markers', function () {
    $patient = PatientInformation::factory()->create(['address' => 'FICTIONAL DEMO ADDRESS - Barangay Alabang, Muntinlupa City']);
    $otherPatient = PatientInformation::factory()->create(['address' => '123 Montillano Street, Alabang']);
    $record = MedicalRecordFactory::new()->create([
        'patient_id' => $patient->getKey(),
        'consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST. Never use for actual patient care.',
    ]);
    $migration = require database_path('migrations/2026_12_12_151018_normalize_demo_patient_addresses.php');

    $migration->up();
    $migration->up();

    expect($patient->fresh()->address)->toBe('Brgy. Alabang, Muntinlupa City')
        ->and($otherPatient->fresh()->address)->toBe('123 Montillano Street, Alabang')
        ->and($record->fresh()->consultation_notes)->toBe('FICTIONAL TEST RECORD. SEW TEST. Never use for actual patient care.');
});

it('requires explicit test mode before preparing fictional demonstration data', function () {
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    config(['textbee.enabled' => false]);
    expect(fn () => $this->seed(SurveillanceDemoSeeder::class))->toThrow(RuntimeException::class, 'SURVEILLANCE_TEST_MODE=true');
    expect(PatientInformation::count())->toBe(0)->and(MedicalRecord::count())->toBe(0)
        ->and(SurveillanceRun::count())->toBe(0)->and(SurveillanceAlert::count())->toBe(0);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});
it('refuses fictional patient insertion into an application database', function () {
    config(['surveillance.test_mode' => true]);
    $originalDatabase = DB::connection()->getDatabaseName();
    DB::connection()->setDatabaseName('alabang-health-center');
    try {
        expect(fn () => $this->seed(SurveillanceDemoSeeder::class))->toThrow(RuntimeException::class, 'separate ahc_surveillance_demo_');
    } finally {
        DB::connection()->setDatabaseName($originalDatabase);
    }
    expect(PatientInformation::count())->toBe(0)->and(User::count())->toBe(0);
});

it('restores saved local configuration without deleting the separate fictional database', function () {
    $originalStorage = app()->storagePath();
    $originalEnvironmentPath = app()->environmentPath();
    $directory = storage_path('framework/testing/surveillance-demo-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($directory.'/app/private');
    File::put($directory.'/.env', "APP_NAME=Unchanged\nDB_DATABASE=ahc_surveillance_demo_test\nSURVEILLANCE_DEMO=true\nSURVEILLANCE_TEST_MODE=true\nSEW_EMAIL_ENABLED=false\nTEXTBEE_ENABLED=false\n");
    File::put($directory.'/app/private/surveillance-demo.json', json_encode([
        'active' => true, 'database' => 'ahc_surveillance_demo_test',
        'previous_environment' => ['DB_DATABASE' => 'DB_DATABASE=original_clinical_database', 'SURVEILLANCE_DEMO' => null,
            'SURVEILLANCE_TEST_MODE' => 'SURVEILLANCE_TEST_MODE=false', 'SEW_EMAIL_ENABLED' => 'SEW_EMAIL_ENABLED=true', 'TEXTBEE_ENABLED' => 'TEXTBEE_ENABLED=true'],
    ], JSON_THROW_ON_ERROR));
    try {
        app()->useStoragePath($directory)->useEnvironmentPath($directory);
        $this->artisan('surveillance:demo --restore')->assertSuccessful();
        expect(File::get($directory.'/.env'))->toContain('DB_DATABASE=original_clinical_database')->toContain('TEXTBEE_ENABLED=true')
            ->toContain('SURVEILLANCE_TEST_MODE=false')->toContain('SEW_EMAIL_ENABLED=true')->toContain('APP_NAME=Unchanged')->not->toContain('SURVEILLANCE_DEMO');
        expect(json_decode(File::get($directory.'/app/private/surveillance-demo.json'), true)['active'])->toBeFalse();
    } finally {
        app()->useStoragePath($originalStorage)->useEnvironmentPath($originalEnvironmentPath);
        File::deleteDirectory($directory);
    }
});

it('calculates fresh normal watch and alert scenarios in an isolated test database', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11T06:00:00Z'));
    config(['surveillance.test_mode' => true, 'surveillance.email.enabled' => true, 'textbee.enabled' => true]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    $this->seed(SurveillanceDemoSeeder::class);
    expect(PatientInformation::query()->distinct()->pluck('address')->all())->toBe(['Brgy. Alabang, Muntinlupa City']);
    $run = SurveillanceRun::where('is_replay', false)->latest('id')->firstOrFail();
    expect($run->status)->toBe('Completed')->and($run->settings['test_mode'])->toBeTrue()
        ->and($run->window_end->equalTo(now()->startOfMinute()))->toBeTrue()
        ->and($run->results->pluck('outcome', 'syndrome_name')->all())->toBe([
            'SIMULATED Febrile' => 'Alert', 'SIMULATED Respiratory' => 'Watch',
            'SIMULATED Gastrointestinal' => 'Normal', 'SIMULATED Rash - Unreviewed' => 'Insufficient Data',
        ])
        ->and(SurveillanceAlert::count())->toBe(1)->and(SurveillanceAlert::sole()->mode)->toBe('test')
        ->and(config('surveillance.email.enabled'))->toBeTrue()->and(config('textbee.enabled'))->toBeTrue();
    $this->actingAs(User::where('email', 'admin@surveillance-demo.test')->sole());
    Livewire::test(SyndromicSurveillance::class)->assertDontSee('SEW TEST MODE')->assertSee('SIMULATED Febrile');
    $count = MedicalRecord::count();
    expect(fn () => $this->seed(SurveillanceDemoSeeder::class))->toThrow(RuntimeException::class, 'empty database');
    expect(MedicalRecord::count())->toBe($count);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

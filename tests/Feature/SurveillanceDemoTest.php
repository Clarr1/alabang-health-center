<?php

use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\User;
use Database\Seeders\SurveillanceDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

it('rolls back a fictional demo that expects synthetic cases to qualify for actual detection', function () {
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    config(['textbee.enabled' => false]);
    expect(fn () => $this->seed(SurveillanceDemoSeeder::class))->toThrow(RuntimeException::class, 'did not produce its expected detection outcome');
    expect(PatientInformation::count())->toBe(0)->and(MedicalRecord::count())->toBe(0)
        ->and(SurveillanceRun::count())->toBe(0)->and(SurveillanceAlert::count())->toBe(0);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});
it('refuses fictional patient insertion into an application database', function () {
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
    File::put($directory.'/.env', "APP_NAME=Unchanged\nDB_DATABASE=ahc_surveillance_demo_test\nSURVEILLANCE_DEMO=true\nTEXTBEE_ENABLED=false\n");
    File::put($directory.'/app/private/surveillance-demo.json', json_encode([
        'active' => true, 'database' => 'ahc_surveillance_demo_test',
        'previous_environment' => ['DB_DATABASE' => 'DB_DATABASE=original_clinical_database', 'SURVEILLANCE_DEMO' => null, 'TEXTBEE_ENABLED' => 'TEXTBEE_ENABLED=true'],
    ], JSON_THROW_ON_ERROR));
    try {
        app()->useStoragePath($directory)->useEnvironmentPath($directory);
        $this->artisan('surveillance:demo --restore')->assertSuccessful();
        expect(File::get($directory.'/.env'))->toContain('DB_DATABASE=original_clinical_database')->toContain('TEXTBEE_ENABLED=true')->toContain('APP_NAME=Unchanged')->not->toContain('SURVEILLANCE_DEMO');
        expect(json_decode(File::get($directory.'/app/private/surveillance-demo.json'), true)['active'])->toBeFalse();
    } finally {
        app()->useStoragePath($originalStorage)->useEnvironmentPath($originalEnvironmentPath);
        File::deleteDirectory($directory);
    }
});

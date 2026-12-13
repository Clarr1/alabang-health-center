<?php

use App\Models\PatientInformation;
use App\Services\DemoPatientNames;
use Database\Factories\MedicalRecordFactory;
use Illuminate\Support\Facades\DB;

it('provides distinct given names throughout the demo dataset', function () {
    $names = collect(range(1, 600))->map(fn (int $number): string => DemoPatientNames::firstNameForSequence($number, $number % 2 === 0 ? 'Female' : 'Male'));

    expect($names->unique())->toHaveCount(600);
    foreach (['Female', 'Male'] as $sex) {
        expect(collect(range(1, 600))->map(fn (int $number): string => DemoPatientNames::firstNameForSequence($number, $sex))->unique())->toHaveCount(600);
        expect(collect(range(1, 12))->map(fn (int $number): string => explode(' ', DemoPatientNames::firstNameForSequence($number, $sex))[1])->unique())->toHaveCount(12);
    }
});

it('diversifies existing demo first names without modifying surnames or encounters', function () {
    $patient = PatientInformation::factory()->create(['first_name' => 'Rafael', 'middle_name' => 'Pascual', 'last_name' => 'Torres', 'sex' => 'Male']);
    $record = MedicalRecordFactory::new()->create([
        'patient_id' => $patient->getKey(), 'consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST. Never use for actual patient care.',
    ]);
    $otherPatient = PatientInformation::factory()->create(['first_name' => 'Rafael']);
    $originalPatient = $patient->fresh()->getAttributes();
    $originalOtherPatient = $otherPatient->fresh()->getAttributes();
    $originalRecord = $record->fresh()->getAttributes();
    $migration = require database_path('migrations/2026_12_13_081241_diversify_demo_patient_first_names.php');

    $migration->up();
    $migration->up();

    expect($patient->fresh()->getAttributes())->toBe(array_replace($originalPatient, [
        'first_name' => DemoPatientNames::firstNameForSequence($patient->getKey(), 'Male'),
    ]))
        ->and($otherPatient->fresh()->getAttributes())->toBe($originalOtherPatient)
        ->and($record->fresh()->getAttributes())->toBe($originalRecord);
});

it('generates varied demo surnames without repeating a patients middle and last name', function () {
    $names = collect(range(1, 600))->map(fn (int $number): array => DemoPatientNames::forSequence($number));

    expect($names->pluck('middle_name')->unique())->toHaveCount(32)
        ->and($names->pluck('last_name')->unique())->toHaveCount(32);
    foreach ($names as $name) {
        expect($name['middle_name'])->not->toBe($name['last_name']);
    }
    foreach ($names->chunk(12) as $page) {
        expect($page->pluck('last_name')->unique())->toHaveCount($page->count());
    }
});

it('corrects only marked demo patient names and preserves clinical and historical data', function () {
    $patient = PatientInformation::factory()->create([
        'first_name' => 'Joshua', 'middle_name' => 'Santos', 'last_name' => 'Santos',
    ]);
    $record = MedicalRecordFactory::new()->create([
        'patient_id' => $patient->getKey(),
        'consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST. Never use for actual patient care.',
    ]);
    $otherPatient = PatientInformation::factory()->create([
        'first_name' => 'Maricel', 'middle_name' => 'Santos', 'last_name' => 'Reyes',
    ]);
    $originalPatient = $patient->fresh()->getAttributes();
    $originalOtherPatient = $otherPatient->fresh()->getAttributes();
    $originalRecord = $record->fresh()->getAttributes();
    $migration = require database_path('migrations/2026_12_13_080832_diversify_demo_patient_names.php');

    $migration->up();
    $migration->up();

    expect($patient->fresh()->getAttributes())->toBe(array_replace($originalPatient, DemoPatientNames::forSequence($patient->getKey())))
        ->and($otherPatient->fresh()->getAttributes())->toBe($originalOtherPatient)
        ->and($record->fresh()->getAttributes())->toBe($originalRecord);
});

it('preserves patient names outside an isolated demo database', function () {
    $patient = PatientInformation::factory()->create(['middle_name' => 'Santos', 'last_name' => 'Santos']);
    MedicalRecordFactory::new()->create([
        'patient_id' => $patient->getKey(), 'consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST.',
    ]);
    $connection = DB::connection();
    $originalDatabase = $connection->getDatabaseName();
    $migration = require database_path('migrations/2026_12_13_080832_diversify_demo_patient_names.php');
    $connection->setDatabaseName('alabang-health-center');
    try {
        $migration->up();
    } finally {
        $connection->setDatabaseName($originalDatabase);
    }

    expect($patient->fresh()->middle_name)->toBe('Santos')->and($patient->fresh()->last_name)->toBe('Santos');
});

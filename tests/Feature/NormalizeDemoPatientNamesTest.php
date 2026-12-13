<?php

use App\Models\PatientInformation;
use App\Services\DemoSafety;
use Database\Factories\MedicalRecordFactory;

it('removes simulated labels from patient names while preserving other data and fictional encounter markers', function () {
    $patient = PatientInformation::factory()->create([
        'first_name' => 'SIMULATED Joshua',
        'middle_name' => 'SIMULATED Santos',
        'last_name' => 'Santos SIMULATED',
    ]);
    $otherPatient = PatientInformation::factory()->create([
        'first_name' => 'Maricel', 'middle_name' => null, 'last_name' => 'Santos',
    ]);
    $embeddedName = PatientInformation::factory()->create([
        'first_name' => 'SIMULATEDA', 'middle_name' => null,
    ]);
    $record = MedicalRecordFactory::new()->create([
        'patient_id' => $patient->getKey(),
        'consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST. Never use for actual patient care.',
    ]);
    $originalPatient = $patient->fresh()->getAttributes();
    $originalOtherPatient = $otherPatient->fresh()->getAttributes();
    $originalRecord = $record->fresh()->getAttributes();
    $migration = require database_path('migrations/2026_12_13_080424_normalize_demo_patient_names.php');

    $migration->up();
    $migration->up();

    expect($patient->fresh()->getAttributes())->toBe(array_replace($originalPatient, [
        'first_name' => 'Joshua', 'middle_name' => 'Santos', 'last_name' => 'Santos',
    ]))
        ->and($otherPatient->fresh()->getAttributes())->toBe($originalOtherPatient)
        ->and($embeddedName->fresh()->first_name)->toBe('SIMULATEDA')
        ->and($record->fresh()->getAttributes())->toBe($originalRecord)
        ->and(DemoSafety::fictionalPatient($patient->fresh()))->toBeTrue();
});

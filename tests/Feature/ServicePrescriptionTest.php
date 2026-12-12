<?php

use App\Livewire\MedicalRecordDetails;
use App\Livewire\PatientServiceQueue;
use App\Models\ImmunizationDose;
use App\Models\PatientInformation;
use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use App\Models\Queue;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PatientServiceVisits;
use Database\Factories\VitalSignFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/** @return array{0: User, 1: Queue, 2: mixed} */
function servicePrescriptionVisit(string $service, ?User $doctor = null, ?PatientInformation $patient = null): array
{
    $doctor ??= User::factory()->create(['role' => 'Doctor', 'first_name' => 'Maria', 'middle_name' => 'Elena', 'last_name' => 'Santos']);
    $queue = Queue::factory()->create(['service' => $service, 'status' => 'Ready for Consultation', ...($patient ? ['patient_id' => $patient->patient_id] : [])]);
    VitalSignFactory::new()->create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => $doctor->user_id]);
    $form = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => $service])->call('openVisit', $queue->queue_id);

    return [$doctor, $queue, $form];
}

/** @return array<string, string> */
function serviceMedication(string $name = 'Explicitly entered medicine'): array
{
    return ['name' => $name, 'strength' => 'Entered strength', 'dosage' => 'Entered dosage', 'route' => 'Entered route',
        'frequency' => 'Entered frequency', 'duration' => 'Entered duration', 'quantity' => 'Entered quantity', 'instructions' => "Entered instructions\nSecond line"];
}

it('saves the clinical visit before asking and persists no without an empty prescription', function (string $service) {
    [$doctor, $queue, $form] = servicePrescriptionVisit($service);
    $form->assertDontSee('Does this patient need a prescription?')->call('saveVisit')->assertHasNoErrors()
        ->assertSet('readOnly', true)->assertSet('prescriptionStep', true)->assertSee('Does this patient need a prescription?');
    expect($queue->fresh()->status)->toBe('Completed')->and(Prescription::count())->toBe(0);
    $form->call('finishPrescription')->assertHasErrors('prescriptionDecision')
        ->assertNotDispatched('service-prescription-saved');
    $form->set('prescriptionDecision', 'yes')->set('medications', [serviceMedication()])->set('prescriptionDecision', 'no')
        ->call('finishPrescription')->assertHasNoErrors()->assertSet('prescriptionStep', false)
        ->assertDispatched('service-prescription-saved')
        ->refresh()->assertNotDispatched('service-prescription-saved');
    expect(Prescription::count())->toBe(0);
    $form->call('closeVisit')->call('openVisit', $queue->queue_id)->assertSet('prescriptionStep', false);
})->with(['Pre-Natal', 'Vaccine']);

it('shares prescription entry preview print history and authenticated prescriber snapshots', function (string $service) {
    [$doctor, $queue, $form] = servicePrescriptionVisit($service);
    $form->call('saveVisit')->call('closeVisit')->call('openVisit', $queue->queue_id)->assertSet('prescriptionStep', true)
        ->set('prescriptionDecision', 'yes')->assertSee('Maria Elena Santos')->assertSee($queue->patient->first_name)
        ->set('medications', [serviceMedication(), serviceMedication('Second entered medicine')])
        ->call('finishPrescription')->assertHasNoErrors();
    $prescription = Prescription::with('medications')->sole();
    $form->assertRedirect(route('prescriptions.show', $prescription));
    expect($prescription->originRecord()->queue_id)->toBe($queue->queue_id)
        ->and($prescription->originRecord()->patient_id)->toBe($queue->patient_id)
        ->and($prescription->serviceName())->toBe($service)->and($prescription->medications)->toHaveCount(2)
        ->and($prescription->doctor_id)->toBe($doctor->user_id)->and($prescription->medical_record_id)->toBeNull();
    $doctor->update(['first_name' => 'Changed']);
    $this->get(route('prescriptions.show', $prescription))->assertOk()->assertSee('Maria Elena Santos')->assertSee($service)->assertSee('Print Prescription')->assertSee('Return to completed visit')
        ->assertSee('data-prescription-saved', false);
    $this->get(route('prescriptions.show', $prescription))->assertOk()->assertDontSee('data-prescription-saved', false);
    $pdf = $this->get(route('prescriptions.pdf', $prescription))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $queue->patient])->assertSee('Second entered medicine')->assertSee($service);
    $form->call('finishPrescription')->assertHasErrors('queue');
    expect(Prescription::count())->toBe(1);
})->with(['Pre-Natal', 'Vaccine']);

it('keeps administered vaccines separate from prescriptions', function () {
    [, $queue, $form] = servicePrescriptionVisit('Vaccine');
    $form->set('data.immunizations', [['antigen' => 'OPV', 'dose' => '1', 'date' => now('Asia/Manila')->toDateString()]])->call('saveVisit')->assertHasNoErrors();
    expect(ImmunizationDose::count())->toBe(1)->and(Prescription::count())->toBe(0);
    $form->set('prescriptionDecision', 'yes')->assertSet('medications.0.name', '')
        ->set('medications', [serviceMedication()])->call('finishPrescription')->assertHasNoErrors();
    expect(Prescription::sole()->medications->sole()->name)->toBe('Explicitly entered medicine')->and(ImmunizationDose::sole()->vaccine_name)->toBe('OPV');
});

it('validates medication requirements and rejects injected prescriber data', function (string $service, string $field, mixed $value) {
    [, , $form] = servicePrescriptionVisit($service);
    $form->call('saveVisit')->set('prescriptionDecision', 'yes')->set('medications', [serviceMedication()])->set('medications.0.'.$field, $value)
        ->call('finishPrescription')->assertHasErrors($field === 'doctor_id' ? 'medications.0' : 'medications.0.'.$field);
    expect(Prescription::count())->toBe(0);
    if ($field === 'duration') {
        $form->assertSee('The duration field is required.')->assertDontSee('The medications.0.duration field');
    }
})->with(['Pre-Natal', 'Vaccine'])->with([['dosage', ''], ['name', '   '], ['quantity', ''], ['duration', ''], ['instructions', str_repeat('x', 2001)], ['doctor_id', 123]]);

it('requires at least one medication and a full prescriber name', function (string $service) {
    [$doctor, , $form] = servicePrescriptionVisit($service);
    $form->call('saveVisit')->set('prescriptionDecision', 'yes')->call('removeMedication', 0)->call('finishPrescription')->assertHasErrors('medications');
    $doctor->update(['name' => $doctor->email]);
    $this->actingAs($doctor->fresh());
    $form->set('medications', [serviceMedication()])->call('finishPrescription')->assertHasErrors('prescriptionDecision');
    expect(Prescription::count())->toBe(0);
})->with(['Pre-Natal', 'Vaccine']);

it('rejects another clinician and another patient and service when finalizing', function (string $service) {
    [$doctor, $queue, $form] = servicePrescriptionVisit($service);
    $form->call('saveVisit');
    $visits = app(PatientServiceVisits::class);
    expect(fn () => $visits->finishPrescription($queue->queue_id, PatientInformation::factory()->create()->patient_id, $service, 'yes', [serviceMedication()]))->toThrow(ValidationException::class);
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    expect(fn () => $visits->finishPrescription($queue->queue_id, $queue->patient_id, $service, 'yes', [serviceMedication()]))->toThrow(ValidationException::class);
    expect(Prescription::count())->toBe(0);
})->with(['Pre-Natal', 'Vaccine']);

it('rolls back medications prescription decision and audit when saving fails', function (string $service) {
    [, $queue, $form] = servicePrescriptionVisit($service);
    $form->call('saveVisit')->set('prescriptionDecision', 'yes')->set('medications', [serviceMedication()]);
    DB::statement("CREATE TRIGGER fail_service_medication BEFORE INSERT ON prescription_medications BEGIN SELECT RAISE(ABORT, 'Simulated failure'); END");
    try {
        $form->call('finishPrescription')->assertHasErrors('queue');
        expect(session()->has('saved_prescription_id'))->toBeFalse();
        expect(Prescription::count())->toBe(0)->and($queue->fresh()->status)->toBe('Completed')
            ->and(PatientServiceVisits::recordClass($service)::sole()->prescription_decision)->toBeNull();
    } finally {
        DB::statement('DROP TRIGGER fail_service_medication');
    }
    $form->call('finishPrescription')->assertHasNoErrors();
    expect(Prescription::count())->toBe(1);
})->with(['Pre-Natal', 'Vaccine']);

it('locks service patient queue and prescription step against browser changes', function (string $property) {
    [, , $form] = servicePrescriptionVisit('Vaccine');
    expect(fn () => $form->set($property, $property === 'service' ? 'Pre-Natal' : 999))->toThrow(CannotUpdateLockedPropertyException::class);
})->with(['service', 'patientId', 'queueId', 'prescriptionStep']);

it('preserves separate prescriptions across service visits for one patient', function (string $firstService, string $nextService) {
    [$doctor, $queue, $form] = servicePrescriptionVisit($firstService);
    $form->call('saveVisit')->set('prescriptionDecision', 'yes')->set('medications', [serviceMedication('First medicine')])->call('finishPrescription')->assertHasNoErrors();
    $original = Prescription::sole()->toArray();
    [, , $next] = servicePrescriptionVisit($nextService, $doctor, $queue->patient);
    $next->call('saveVisit')->set('prescriptionDecision', 'yes')->set('medications', [serviceMedication('Second medicine')])->call('finishPrescription')->assertHasNoErrors();
    expect(Prescription::count())->toBe(2)->and(Prescription::first()->toArray())->toBe($original);
})->with([['Pre-Natal', 'Pre-Natal'], ['Vaccine', 'Vaccine'], ['Pre-Natal', 'Vaccine']]);

it('enforces existing role policy for service prescriptions and documents', function (string $role, bool $active) {
    [$doctor, , $form] = servicePrescriptionVisit('Pre-Natal');
    $form->call('saveVisit')->set('prescriptionDecision', 'yes')->set('medications', [serviceMedication()])->call('finishPrescription');
    $prescription = Prescription::sole();
    $user = User::factory()->create(['role' => $role, 'is_active' => $active]);
    $this->actingAs($user)->get(route('prescriptions.show', $prescription))->assertForbidden();
    $this->get(route('prescriptions.pdf', $prescription))->assertForbidden();
    $doctor->forceFill(['role' => $role, 'is_active' => $active])->save();
    $this->actingAs($doctor->fresh());
    $form->call('finishPrescription')->assertForbidden();
})->with([['Local Health Unit Staff', true], ['Doctor', false]]);

it('preserves historical prescription corrections and their supervising approval', function (string $service) {
    [$doctor, $queue, $form] = servicePrescriptionVisit($service);
    $form->call('saveVisit')->set('prescriptionDecision', 'yes')->set('medications', [serviceMedication()])->call('finishPrescription')->assertHasNoErrors();
    $prescription = Prescription::sole();
    $original = $prescription->toArray();
    $supervisor = User::factory()->create(['role' => 'Doctor']);
    $addendum = $prescription->addendums()->create([
        'patient_id' => $queue->patient_id, 'user_id' => $doctor->user_id, 'addendum_type' => 'correction', 'reason' => 'Correction',
        'content' => 'Clarify original instructions', 'corrected_field' => 'prescription', 'original_value' => $prescription->recordSummary(),
        'corrected_value' => 'Clinician entered corrected directions', 'status' => 'pending', 'supervising_physician_id' => $supervisor->user_id, 'created_at' => now(),
    ]);
    app(AuditLogger::class)->recordCreate($addendum);
    $details = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $queue->patient]);
    expect($addendum->medical_record_id)->toBeNull()->and($addendum->patient_id)->toBe($queue->patient_id)->and($addendum->status)->toBe('pending')
        ->and($addendum->original_value)->toContain('Explicitly entered medicine');
    $details->call('approveCorrection', $addendum->id)->assertForbidden();
    Livewire::actingAs($supervisor)->test(MedicalRecordDetails::class, ['record' => $queue->patient])->call('approveCorrection', $addendum->id)->assertHasNoErrors();
    expect($addendum->fresh()->status)->toBe('approved')->and($prescription->fresh()->toArray())->toBe($original);
    $this->actingAs($supervisor)->get(route('prescriptions.show', $prescription))->assertOk()->assertSee('Approved correction')->assertSee('Clinician entered corrected directions');
    $otherPatient = PatientInformation::factory()->create();
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $otherPatient])->call('openPrescriptionAddendum', $prescription->id)->assertNotFound();
})->with(['Pre-Natal', 'Vaccine']);

it('preserves existing consultation prescriptions through the additive migration', function () {
    $prescription = Prescription::factory()->has(PrescriptionMedication::factory(), 'medications')->create();
    $original = $prescription->getAttributes();
    $medication = $prescription->medications->sole()->getAttributes();
    $migration = require database_path('migrations/2026_12_05_180043_extend_prescriptions_to_clinical_services.php');
    DB::statement('PRAGMA defer_foreign_keys = ON');
    $migration->down();
    $migration->up();
    $fresh = $prescription->fresh();
    foreach ($original as $key => $value) {
        expect($fresh->getAttributes()[$key])->toBe($value);
    }
    expect($fresh->medications->sole()->getAttributes())->toBe($medication);
    expect(DB::select('PRAGMA foreign_key_check'))->toBeEmpty();
    $this->actingAs($prescription->doctor)->get(route('prescriptions.show', $fresh))->assertOk();
});

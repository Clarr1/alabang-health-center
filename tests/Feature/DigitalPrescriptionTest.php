<?php

use App\Livewire\MedicalRecordDetails;
use App\Livewire\MedicalRecordsForm;
use App\Models\MedicalRecord;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use App\Models\Queue;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Services\AuditLogger;
use App\Services\PatientMedicalRecordPdf;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Database\Seeders\PatientInformationSeeder;
use Database\Seeders\PrescriptionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/** @return array{0: User, 1: Queue, 2: Testable} */
function prescriptionConsultation(?User $doctor = null): array
{
    $doctor ??= User::factory()->create(['role' => 'Doctor', 'first_name' => 'Maria', 'middle_name' => 'Elena', 'last_name' => 'Santos']);
    $queue = Queue::factory()->create(['status' => 'Ready for Consultation']);
    VitalSignFactory::new()->create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => $doctor->user_id]);
    $component = Livewire::actingAs($doctor)->test(MedicalRecordsForm::class)
        ->call('startConsultation', $queue->queue_id)->set('diagnosis', 'Clinician assessment')->set('treatment', 'Clinician care plan');

    return [$doctor, $queue, $component];
}

/** @return array<string, string> */
function enteredMedication(string $name = 'Test medication'): array
{
    return ['name' => $name, 'strength' => 'Test strength', 'dosage' => 'Clinician entered dose', 'route' => 'Clinician entered route',
        'frequency' => 'Clinician entered frequency', 'duration' => 'Clinician entered duration', 'quantity' => '10 tablets',
        'instructions' => "Clinician entered directions.\nSecond instruction line."];
}

it('requires an explicit prescription decision and completes without an empty prescription', function () {
    [, $queue, $form] = prescriptionConsultation();
    $form->assertDontSee('Does this patient need a prescription?')->call('continueToPrescription')->assertHasNoErrors()
        ->assertSet('prescriptionStep', true)->assertSee('Does this patient need a prescription?')
        ->call('saveMedicalRecord')->assertHasErrors('prescriptionDecision');
    expect($queue->fresh()->status)->toBe('In Consultation');
    $form->set('prescriptionDecision', 'yes')->set('medications', [enteredMedication()])
        ->set('prescriptionDecision', 'no')->call('saveMedicalRecord')->assertHasNoErrors()->assertSet('savedPrescriptionId', null);
    expect(Prescription::count())->toBe(0)->and(PrescriptionMedication::count())->toBe(0)
        ->and(MedicalRecord::sole()->prescription)->toBeNull()->and($queue->fresh()->status)->toBe('Completed');
});

it('saves medications with the authenticated doctor and visit and preserves the doctor name', function (int $count) {
    [$doctor, $queue, $form] = prescriptionConsultation();
    $form->call('continueToPrescription')->assertHasNoErrors()->assertSet('prescriptionStep', true);
    expect($queue->fresh()->consultation_draft['prescriptionStep'])->toBeTrue()->and(MedicalRecord::count())->toBe(0);
    $form->set('prescriptionDecision', 'yes')->assertSee('Digital prescription')->assertSee('Maria Elena Santos')
        ->assertSee($queue->patient->first_name)->assertSee($queue->patient->address)
        ->assertSet('medications.0.name', '')->call('addMedication')->call('removeMedication', 1)
        ->set('medications', array_map(fn (int $number): array => enteredMedication('Medication '.$number), range(1, $count)))
        ->call('saveMedicalRecord')->assertHasNoErrors()->assertDispatched('medical-record-saved');
    $prescription = Prescription::with('medications', 'medicalRecord')->sole();
    $form->assertRedirect(route('prescriptions.show', $prescription));
    expect($prescription->doctor_id)->toBe($doctor->user_id)->and($prescription->doctor_name)->toBe('Maria Elena Santos')
        ->and($prescription->medicalRecord->queue_id)->toBe($queue->queue_id)
        ->and($prescription->medicalRecord->patient_id)->toBe($queue->patient_id)
        ->and($prescription->medications)->toHaveCount($count)->and($prescription->medications->first()->instructions)->toBe(enteredMedication()['instructions']);
    $doctor->update(['name' => 'Changed account name']);
    $preview = $this->actingAs($doctor)->get(route('prescriptions.show', $prescription))->assertOk()->assertSee('Maria Elena Santos')->assertSee('Print Prescription')
        ->assertSee('data-prescription-saved', false);
    $this->get(route('prescriptions.show', $prescription))->assertOk()->assertDontSee('data-prescription-saved', false);
    $pdf = $this->get(route('prescriptions.pdf', $prescription))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF');
    $exportedFields = app(PatientMedicalRecordPdf::class)->consultationFields($prescription->medicalRecord);
    expect($exportedFields['Digital prescription'])->toContain('Maria Elena Santos', 'Medication '.$count, 'Clinician entered dose', 'Second instruction line.');
    $this->get(route('medical-records.show', ['record' => $queue->patient_id]))->assertOk()->assertSee('View Prescription')->assertSee('Maria Elena Santos');
    if (filter_var(getenv('AHC_PRESCRIPTION_PDF_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        File::ensureDirectoryExists(storage_path('app/private/prescription-preview'));
        File::put(storage_path('app/private/prescription-preview/'.$count.'-medications.pdf'), $pdf->getContent());
        File::put(storage_path('app/private/prescription-preview/'.$count.'-medications.html'), $preview->getContent());
    }
})->with([1, 3, 12]);

it('validates medication details before completing and retains entered data', function (string $field, mixed $value) {
    [, $queue, $form] = prescriptionConsultation();
    $form->set('prescriptionDecision', 'yes')->set('medications', [enteredMedication()])->set('medications.0.'.$field, $value)
        ->call('saveMedicalRecord')->assertHasErrors('medications.0.'.$field)
        ->assertDontSee('The medications.0.'.$field.' field');
    if ($field === 'duration') {
        $form->assertSee('The duration field is required.');
    }
    expect(Prescription::count())->toBe(0)->and(MedicalRecord::count())->toBe(0)->and($queue->fresh()->status)->toBe('In Consultation');
})->with(['name' => ['name', '   '], 'dose' => ['dosage', ''], 'frequency' => ['frequency', ''], 'duration' => ['duration', ''], 'quantity' => ['quantity', ''],
    'directions limit' => ['instructions', str_repeat('x', 2001)]]);

it('rejects extra identity fields in medication input', function () {
    [, , $form] = prescriptionConsultation();
    $form->set('prescriptionDecision', 'yes')->set('medications', [[...enteredMedication(), 'doctor_id' => 999]])
        ->call('saveMedicalRecord')->assertHasErrors('medications.0');
    expect(Prescription::count())->toBe(0);
});

it('requires at least one medication when yes is selected', function () {
    [, , $form] = prescriptionConsultation();
    $form->set('prescriptionDecision', 'yes')->call('removeMedication', 0)->call('saveMedicalRecord')->assertHasErrors('medications');
    expect(Prescription::count())->toBe(0);
});

it('saves and resumes partial medication drafts without finalizing a prescription', function () {
    [$doctor, $queue, $form] = prescriptionConsultation();
    $form->set('prescriptionDecision', 'yes')->set('medications.0.name', 'Draft medication')->call('saveDraft')->assertHasNoErrors();
    expect(Prescription::count())->toBe(0);
    Livewire::actingAs($doctor)->test(MedicalRecordsForm::class)->call('resumeConsultation', $queue->queue_id)
        ->assertSet('prescriptionDecision', 'yes')->assertSet('medications.0.name', 'Draft medication')
        ->call('saveMedicalRecord')->assertHasErrors('medications.0.dosage');
});

it('rolls back the visit prescription medications and queue completion on failure', function () {
    [, $queue, $form] = prescriptionConsultation();
    DB::statement("CREATE TRIGGER fail_prescription_medication BEFORE INSERT ON prescription_medications BEGIN SELECT RAISE(ABORT, 'Simulated storage failure'); END");
    try {
        $form->set('prescriptionDecision', 'yes')->set('medications', [enteredMedication()])->call('saveMedicalRecord')->assertHasErrors('queue')
            ->assertSet('medications.0.name', 'Test medication')->assertSet('savedPrescriptionId', null);
        expect(Prescription::count())->toBe(0)->and(PrescriptionMedication::count())->toBe(0)->and(MedicalRecord::count())->toBe(0)
            ->and($queue->fresh()->status)->toBe('In Consultation');
        expect(session()->has('saved_prescription_id'))->toBeFalse();
    } finally {
        DB::statement('DROP TRIGGER fail_prescription_medication');
    }
});

it('rejects another doctor completing the visit with valid prescription inputs', function () {
    [, $queue, $form] = prescriptionConsultation();
    $other = User::factory()->create(['role' => 'Doctor']);
    $queue->update(['consulting_doctor_id' => $other->user_id]);
    $form->set('prescriptionDecision', 'yes')->set('medications', [enteredMedication()])->call('saveMedicalRecord')->assertHasErrors('queue');
    expect(Prescription::count())->toBe(0);
});

it('locks the patient queue and saved prescription identifiers', function (string $property) {
    [, , $form] = prescriptionConsultation();
    expect(fn () => $form->set($property, 99999))->toThrow(CannotUpdateLockedPropertyException::class);
})->with(['patient_id', 'queueId', 'savedPrescriptionId', 'prescription', 'prescriptionStep']);

it('allows admin oversight but rejects admin creation and staff access', function () {
    $prescription = Prescription::factory()->has(PrescriptionMedication::factory()->count(2), 'medications')->create();
    $doctor = $prescription->doctor;
    $admin = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($admin)->get(route('prescriptions.show', $prescription))->assertOk();
    $this->get(route('prescriptions.pdf', $prescription))->assertOk();
    [, , $adminForm] = prescriptionConsultation($admin);
    $adminForm->set('prescriptionDecision', 'yes')->assertForbidden();
    $staff = User::factory()->create(['role' => 'Local Health Unit Staff']);
    $this->actingAs($staff)->get(route('prescriptions.show', $prescription))->assertForbidden();
    $this->get(route('prescriptions.pdf', $prescription))->assertForbidden();
    Livewire::actingAs($staff)->test(MedicalRecordsForm::class)->assertForbidden();
    $doctor->forceFill(['is_active' => false])->save();
    $this->actingAs($doctor)->get(route('prescriptions.pdf', $prescription))->assertForbidden();
    $this->actingAs($admin)->post(route('prescriptions.show', $prescription), ['doctor_id' => $admin->user_id])->assertStatus(405);
});

it('retains separate historical prescriptions across visits for the same patient', function () {
    [$doctor, $queue, $form] = prescriptionConsultation();
    $form->set('prescriptionDecision', 'yes')->set('medications', [enteredMedication('First visit medication')])->call('saveMedicalRecord')->assertHasNoErrors();
    $next = Queue::factory()->create(['patient_id' => $queue->patient_id, 'status' => 'Ready for Consultation']);
    VitalSignFactory::new()->create(['queue_id' => $next->queue_id, 'patient_id' => $next->patient_id, 'recorded_by' => $doctor->user_id]);
    Livewire::actingAs($doctor)->test(MedicalRecordsForm::class)->call('startConsultation', $next->queue_id)->set('diagnosis', 'Next assessment')->set('prescriptionDecision', 'yes')
        ->set('medications', [enteredMedication('Second visit medication')])->call('saveMedicalRecord')->assertHasNoErrors();
    expect(Prescription::count())->toBe(2)->and(PrescriptionMedication::pluck('name')->all())->toBe(['First visit medication', 'Second visit medication']);
    foreach (Prescription::all() as $prescription) {
        $this->actingAs($doctor)->get(route('prescriptions.show', $prescription))->assertOk();
    }
});

it('requires an account full name rather than a username when prescribing', function () {
    $doctor = User::factory()->create(['role' => 'Doctor', 'first_name' => null, 'middle_name' => null, 'last_name' => null, 'name' => 'doctor-account', 'username' => 'doctor-account']);
    [, $queue, $form] = prescriptionConsultation($doctor);
    $form->set('prescriptionDecision', 'yes')->set('medications', [enteredMedication()])->call('saveMedicalRecord')->assertHasErrors('prescriptionDecision');
    expect(Prescription::count())->toBe(0)->and($queue->fresh()->status)->toBe('In Consultation');
    $form->set('prescriptionDecision', 'no')->call('saveMedicalRecord')->assertHasNoErrors();
    expect(Prescription::count())->toBe(0)->and($queue->fresh()->status)->toBe('Completed');
});

it('seeds only explicitly fictional development visits without duplicating prescriptions', function () {
    $doctor = User::factory()->create(['role' => 'Doctor', 'email' => 'doctor@gmail.com']);
    $fixture = MedicalRecordFactory::new()->create(['handled_by' => $doctor->user_id, 'consultation_notes' => 'FICTIONAL development record. Never use for patient care.']);
    $fixture->patient->update(['address' => PatientInformationSeeder::ADDRESS_PREFIX.' Prescription fixture']);
    $ordinary = MedicalRecordFactory::new()->create(['handled_by' => $doctor->user_id]);
    $this->seed(PrescriptionSeeder::class);
    $this->seed(PrescriptionSeeder::class);
    expect(Prescription::count())->toBe(1)->and(PrescriptionMedication::count())->toBe(1)
        ->and($fixture->fresh()->digitalPrescription->doctor_id)->toBe($doctor->user_id)
        ->and($ordinary->fresh()->digitalPrescription)->toBeNull();
});

it('resumes the prescription step and lets the doctor return to consultation without losing entries', function () {
    [$doctor, $queue, $form] = prescriptionConsultation();
    $form->call('continueToPrescription')->assertHasNoErrors();
    Livewire::actingAs($doctor)->test(MedicalRecordsForm::class)->call('resumeConsultation', $queue->queue_id)
        ->assertSet('prescriptionStep', true)->assertSee('Does this patient need a prescription?')
        ->set('prescriptionDecision', 'yes')->set('medications.0.name', 'Medication in progress')
        ->call('backToConsultation')->assertSet('prescriptionStep', false)->assertSet('diagnosis', 'Clinician assessment')
        ->assertSet('medications.0.name', 'Medication in progress')
        ->call('continueToPrescription')->assertHasNoErrors()->assertSet('prescriptionStep', true);
    expect(MedicalRecord::count())->toBe(0)->and(Prescription::count())->toBe(0);
});

it('keeps invalid or stale consultations on the clinical step', function () {
    [, $queue, $form] = prescriptionConsultation();
    $form->set('diagnosis', '')->call('continueToPrescription')->assertHasErrors('diagnosis')->assertSet('prescriptionStep', false);
    expect($queue->fresh()->consultation_draft)->toBeNull();
    $queue->forceFill(['consultation_version' => $queue->consultation_version + 1])->save();
    $form->set('diagnosis', 'Valid assessment')->call('continueToPrescription')->assertHasErrors('queue')->assertSet('prescriptionStep', false);
    expect(MedicalRecord::count())->toBe(0)->and(Prescription::count())->toBe(0);
});

it('preserves generated prescriptions from historical approved corrections and ignores unapproved changes', function (string $service) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $supervisor = User::factory()->create(['role' => 'Doctor']);
    if ($service === 'General Check-up') {
        $prescription = Prescription::factory()->create(['doctor_id' => $doctor->getKey()]);
        $queue = Queue::factory()->create(['patient_id' => $prescription->medicalRecord->patient_id, 'status' => 'Completed']);
        $prescription->medicalRecord->update(['queue_id' => $queue->getKey()]);
    } else {
        $class = $service === 'Pre-Natal' ? PrenatalRecord::class : VaccineRecord::class;
        $record = $class::factory()->create(['handled_by' => $doctor->getKey()]);
        $key = $service === 'Pre-Natal' ? 'prenatal_record_id' : 'vaccine_record_id';
        $prescription = Prescription::factory()->create(['medical_record_id' => null, $key => $record->getKey(), 'doctor_id' => $doctor->getKey()]);
    }
    $record = $prescription->originRecord();
    $record->queue->update(['status' => 'Completed']);
    $medication = PrescriptionMedication::factory()->create(['prescription_id' => $prescription->id, 'name' => 'OriginalMedicineMarker', 'dosage' => 'OriginalDosageMarker', 'quantity' => '10']);
    $sourcePrescription = $prescription->fresh()->getAttributes();
    $sourceMedication = $medication->fresh()->getAttributes();
    $corrected = str_replace(['OriginalMedicineMarker', 'OriginalDosageMarker', 'Quantity: 10'], ['CorrectedMedicineMarker', 'CorrectedDosageMarker', 'Quantity: 20'], $prescription->recordSummary());
    $this->actingAs($doctor);
    $correction = $prescription->addendums()->create([
        'patient_id' => $record->patient_id, 'user_id' => $doctor->getKey(), 'addendum_type' => 'correction', 'reason' => 'Correction',
        'content' => 'Correcting the medication order', 'corrected_field' => 'prescription', 'original_value' => $prescription->recordSummary(),
        'corrected_value' => $corrected, 'status' => 'pending', 'supervising_physician_id' => $supervisor->getKey(), 'created_at' => now(),
    ]);
    app(AuditLogger::class)->recordCreate($correction);
    $currentText = function (string $html): string {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $node = (new DOMXPath($document))->query('//*[@aria-label="Current prescription"]')->item(0);
        expect($node)->not->toBeNull();

        return $node->textContent;
    };
    $pending = $this->get(route('prescriptions.show', $prescription))->assertOk()->getContent();
    expect($currentText($pending))->toContain('OriginalMedicineMarker')->not->toContain('CorrectedMedicineMarker');
    Livewire::actingAs($supervisor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('approveCorrection', $correction->id)->assertHasNoErrors();
    foreach (['show', 'document'] as $view) {
        $html = $view === 'show' ? $this->get(route('prescriptions.show', $prescription))->assertOk()->getContent()
            : view('prescriptions.document', ['prescription' => $prescription->fresh()->load('medications', 'addendums.author'), 'patient' => $record->patient, 'age' => null])->render();
        expect($currentText($html))->toContain('CorrectedMedicineMarker', 'CorrectedDosageMarker', 'Quantity: 20')->not->toContain('OriginalMedicineMarker', 'OriginalDosageMarker');
        expect($html)->toContain('Original prescription (retained history)', 'OriginalMedicineMarker');
    }
    foreach (['pending', 'rejected', 'approved'] as $status) {
        $prescription->addendums()->create(['patient_id' => $record->patient_id, 'user_id' => $doctor->getKey(), 'addendum_type' => $status === 'approved' ? 'supplementary' : 'correction',
            'reason' => 'Correction', 'content' => 'Later note', 'corrected_field' => 'prescription', 'corrected_value' => 'UnapprovedOrSupplementaryMarker', 'status' => $status, 'created_at' => now()->addMinute()]);
    }
    expect($prescription->fresh()->effectiveSummary())->toBe($corrected);
    $pdfData = app(PatientMedicalRecordPdf::class)->data($record->fresh());
    if ($record instanceof MedicalRecord) {
        expect(app(PatientMedicalRecordPdf::class)->consultationFields($pdfData['record'])['Digital prescription'])->toBe($corrected);
    } else {
        expect($currentText(view('medical-records.service-pdf', $pdfData)->render()))->toContain('CorrectedMedicineMarker')->not->toContain('OriginalMedicineMarker');
    }
    $history = $this->get(route('medical-records.history', $record->patient))->assertOk()->getContent();
    expect($currentText($history))->toContain('CorrectedMedicineMarker')->not->toContain('OriginalMedicineMarker', 'UnapprovedOrSupplementaryMarker');
    $pdf = $this->get(route('prescriptions.pdf', $prescription))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-')
        ->and($prescription->fresh()->getAttributes())->toBe($sourcePrescription)
        ->and($medication->fresh()->getAttributes())->toBe($sourceMedication)
        ->and(Prescription::count())->toBe(1)->and(PrescriptionMedication::count())->toBe(1);
    $prescription->addendums()->create(['patient_id' => $record->patient_id, 'user_id' => $doctor->getKey(), 'addendum_type' => 'correction',
        'reason' => 'Correction', 'content' => 'Subsequent approved correction', 'corrected_field' => 'prescription', 'corrected_value' => 'LatestApprovedOrderMarker', 'status' => 'approved', 'created_at' => now()->addMinutes(2)]);
    $latest = $this->get(route('prescriptions.show', $prescription))->assertOk()->getContent();
    expect($currentText($latest))->toContain('LatestApprovedOrderMarker')->not->toContain('CorrectedMedicineMarker', 'OriginalMedicineMarker');
})->with(['General Check-up', 'Pre-Natal', 'Vaccine']);

<?php

use App\Livewire\MedicalRecordDetails;
use App\Models\AuditLog;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;

beforeEach(function () {
    Vite::useHotFile(storage_path('framework/addendum-tests.hot'));
});

function completedConsultationForAddendum(User $doctor): array
{
    $queue = Queue::factory()->create([
        'status' => 'Completed',
        'consulting_doctor_id' => $doctor->user_id,
    ]);
    $vital = VitalSign::create([
        'queue_id' => $queue->queue_id,
        'patient_id' => $queue->patient_id,
        'recorded_by' => $doctor->user_id,
        'blood_pressure' => '120/80',
        'recorded_at' => now(),
    ]);
    $record = MedicalRecord::create([
        'queue_id' => $queue->queue_id,
        'patient_id' => $queue->patient_id,
        'vital_signs_id' => $vital->vital_id,
        'handled_by' => $doctor->user_id,
        'diagnosis' => 'Original assessment',
        'chief_complaint' => 'Original complaint',
        'treatment' => 'Original plan',
        'consultation_notes' => 'Original notes',
        'consultation_date' => '2026-11-22',
        'created_at' => now()->subHour(),
    ]);

    return [$record, $queue];
}

it('lets a doctor create an immutable linked addendum and audit entry', function () {
    $doctor = User::factory()->create(['role' => 'Doctor', 'name' => 'Dr. Maria Santos']);
    [$record] = completedConsultationForAddendum($doctor);
    $original = $record->only(['diagnosis', 'chief_complaint', 'treatment', 'consultation_notes']);

    $component = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->assertSet('addendumMedicalRecordId', $record->medical_record_id)
        ->set('addendumReason', 'Additional Examination Findings')
        ->set('addendumContent', 'Mild skin rashes were also observed.')
        ->call('saveAddendum')
        ->assertHasNoErrors()
        ->assertSet('addendumSuccessMessage', 'Addendum saved successfully.');

    $addendum = MedicalRecordAddendum::sole();
    expect($addendum->medical_record_id)->toBe($record->medical_record_id)
        ->and($addendum->patient_id)->toBe($record->patient_id)
        ->and($addendum->user_id)->toBe($doctor->user_id)
        ->and($addendum->content)->toBe('Mild skin rashes were also observed.')
        ->and($record->fresh()->only(['diagnosis', 'chief_complaint', 'treatment', 'consultation_notes']))->toBe($original);

    $audit = AuditLog::where('record_type', 'MedicalRecordAddendum')->sole();
    expect($audit->action)->toBe('CREATE')
        ->and($audit->module)->toBe('Medical Records')
        ->and((int) $audit->record_id)->toBe($addendum->id)
        ->and($audit->new_values['medical_record_id'])->toBe($record->medical_record_id)
        ->and($audit->user_id)->toBe($doctor->user_id);

    $component->assertSee('ADDENDUM #1')
        ->assertSee('Additional Examination Findings')
        ->assertSee('Mild skin rashes were also observed.')
        ->assertSee('Dr. Maria Santos');
});

it('supports multiple addendums in chronological order and validates other reasons', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);
    $component = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient]);

    $component->call('openAddendum', $record->medical_record_id)
        ->set('addendumReason', 'Other')
        ->set('addendumContent', 'Clarification details')
        ->call('saveAddendum')
        ->assertHasErrors(['otherAddendumReason']);

    $component->set('otherAddendumReason', 'Clarification from referral')
        ->call('saveAddendum')
        ->assertHasNoErrors();

    $component->call('openAddendum', $record->medical_record_id)
        ->set('addendumReason', 'Missing Information')
        ->set('addendumContent', 'Second note')
        ->call('saveAddendum')
        ->assertHasNoErrors();

    expect($record->addendums()->count())->toBe(2);
    $first = $record->addendums()->first();
    $second = $record->addendums()->latest('created_at')->first();
    expect($first->other_reason)->toBe('Clarification from referral')
        ->and($first->created_at->lessThanOrEqualTo($second->created_at))->toBeTrue();
});

it('blocks staff creation and direct backend calls for every addendum action', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);
    $staff = User::factory()->create(['role' => 'Local Health Unit Staff']);

    $this->actingAs($staff)->get(route('medical-records.show', ['record' => $record->patient_id]))->assertForbidden();
    Livewire::actingAs($staff)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->assertForbidden();
});

it('allows admin to view addendums but cannot create them', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);
    $addendum = $record->addendums()->create([
        'patient_id' => $record->patient_id,
        'user_id' => $doctor->user_id,
        'reason' => 'Additional Clinical Notes',
        'content' => 'Visible to admin.',
        'created_at' => now(),
    ]);
    $admin = User::factory()->create(['role' => 'Admin']);

    $this->actingAs($admin)->get(route('medical-records.show', ['record' => $record->patient_id]))
        ->assertOk()
        ->assertSee('Visible to admin.')
        ->assertDontSee('Add Addendum');

    Livewire::actingAs($admin)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->assertForbidden();
});

it('rejects addendums for incomplete consultations and saved entries remain immutable', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);
    $record->queue->update(['status' => 'In Consultation']);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->assertStatus(422);

    $record->queue->update(['status' => 'Completed']);
    $addendum = $record->addendums()->create([
        'patient_id' => $record->patient_id,
        'user_id' => $doctor->user_id,
        'reason' => 'Missing Information',
        'content' => 'Immutable note.',
        'created_at' => now(),
    ]);

    expect(fn () => $addendum->update(['content' => 'Changed']))
        ->toThrow(LogicException::class)
        ->and(fn () => $addendum->delete())
        ->toThrow(LogicException::class);
});

it('creates an approved correction without changing the original consultation value', function () {
    $doctor = User::factory()->create(['role' => 'Doctor', 'name' => 'Dr. Correction']);
    [$record] = completedConsultationForAddendum($doctor);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->set('correctedField', 'diagnosis')
        ->set('correctedValue', 'Acute Gastroenteritis')
        ->set('correctionReason', 'The assessment was entered incorrectly.')
        ->set('approvalRequired', false)
        ->call('saveAddendum')
        ->assertHasNoErrors();

    $correction = MedicalRecordAddendum::where('addendum_type', 'correction')->sole();
    expect($correction->status)->toBe('approved')
        ->and($correction->original_value)->toBe('Original assessment')
        ->and($correction->corrected_value)->toBe('Acute Gastroenteritis')
        ->and($correction->approved_by)->toBe($doctor->user_id)
        ->and($record->fresh()->diagnosis)->toBe('Original assessment')
        ->and($record->effectiveValue('diagnosis'))->toBe('Acute Gastroenteritis');
});

it('keeps a supervisor-required correction pending until approved', function () {
    $doctor = User::factory()->create(['role' => 'Doctor', 'name' => 'Requesting Doctor']);
    $supervisor = User::factory()->create(['role' => 'Doctor', 'name' => 'Supervising Doctor']);
    [$record] = completedConsultationForAddendum($doctor);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->set('correctedField', 'chief_complaint')
        ->set('correctedValue', 'Persistent abdominal pain')
        ->set('correctionReason', 'The complaint text omitted abdominal pain.')
        ->set('approvalRequired', true)
        ->set('supervisingPhysicianId', $supervisor->user_id)
        ->call('saveAddendum')
        ->assertHasNoErrors();

    $correction = MedicalRecordAddendum::where('addendum_type', 'correction')->sole();
    expect($correction->status)->toBe('pending')
        ->and($record->effectiveValue('chief_complaint'))->toBe('Original complaint');

    Livewire::actingAs($supervisor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('approveCorrection', $correction->id)
        ->assertHasNoErrors();

    expect($correction->fresh()->status)->toBe('approved')
        ->and($correction->fresh()->approved_by)->toBe($supervisor->user_id)
        ->and($correction->fresh()->approved_at)->not->toBeNull()
        ->and($record->effectiveValue('chief_complaint'))->toBe('Persistent abdominal pain');
});

it('requires correction reason and prevents unauthorized approval', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $supervisor = User::factory()->create(['role' => 'Doctor']);
    $admin = User::factory()->create(['role' => 'Admin']);
    [$record] = completedConsultationForAddendum($doctor);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->set('correctedField', 'treatment')
        ->set('correctedValue', 'Corrected plan')
        ->set('correctionReason', '')
        ->set('approvalRequired', true)
        ->set('supervisingPhysicianId', $supervisor->user_id)
        ->call('saveAddendum')
        ->assertHasErrors(['correctionReason']);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->set('correctedField', 'treatment')
        ->set('correctedValue', 'Corrected plan')
        ->set('correctionReason', 'The initial plan was incomplete.')
        ->set('approvalRequired', true)
        ->set('supervisingPhysicianId', $supervisor->user_id)
        ->call('saveAddendum')
        ->assertHasNoErrors();

    $correction = MedicalRecordAddendum::where('status', 'pending')->sole();
    Livewire::actingAs($admin)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('approveCorrection', $correction->id)
        ->assertForbidden();
});

it('saves vital sign corrections with the original measurement and leaves source data unchanged', function (string $field, string $value, ?string $original) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);
    $vital = $record->vitalSign;
    $measurements = $vital->getAttributes();

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->assertSee('label="Medical Records"', false)
        ->assertSee('label="Vital Signs"', false)
        ->assertDontSee('Patient: First Name')
        ->set('correctedField', 'vital_signs.'.$field)
        ->set('correctedValue', $value)
        ->set('correctionReason', 'Correcting a transcription error in the measurement.')
        ->call('saveAddendum')
        ->assertHasNoErrors()
        ->assertSee('Vital Signs:');

    $addendum = MedicalRecordAddendum::sole();
    expect($addendum->corrected_field)->toBe('vital_signs.'.$field)
        ->and($addendum->original_value)->toBe($original)
        ->and($addendum->corrected_value)->toBe($value)
        ->and($addendum->medical_record_id)->toBe($record->medical_record_id)
        ->and($vital->fresh()->getAttributes())->toBe($measurements);
})->with([
    ['blood_pressure', '110/70', '120/80'],
    ['temperature', '36.5', null],
    ['pulse_rate', '0', null],
]);

it('rejects patient information correction fields on the server', function (string $field) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->set('correctedField', $field)
        ->set('correctedValue', 'Changed information')
        ->set('correctionReason', 'Attempted patient information correction.')
        ->call('saveAddendum')
        ->assertHasErrors(['correctedField']);

    expect(MedicalRecordAddendum::count())->toBe(0);
})->with(['first_name', 'middle_name', 'last_name', 'birthdate', 'sex', 'address', 'contact_number']);

it('rejects invalid vital sign correction values', function (string $field, string $value) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->set('correctedField', 'vital_signs.'.$field)
        ->set('correctedValue', $value)
        ->set('correctionReason', 'Correcting the saved measurement.')
        ->call('saveAddendum')
        ->assertHasErrors(['correctedValue']);

    expect(MedicalRecordAddendum::count())->toBe(0);
})->with([['blood_pressure', '80/120'], ['temperature', 'abc'], ['oxygen_saturation', '101']]);

it('rejects vital sign corrections for a measurement belonging to another patient', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);
    [$otherRecord] = completedConsultationForAddendum($doctor);
    $record->update(['vital_signs_id' => $otherRecord->vital_signs_id]);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->set('correctedField', 'vital_signs.blood_pressure')
        ->set('correctedValue', '110/70')
        ->set('correctionReason', 'Correcting the saved measurement.')
        ->call('saveAddendum')
        ->assertStatus(422);

    expect(MedicalRecordAddendum::count())->toBe(0);
});

it('keeps a vital sign correction pending until its supervising physician approves it', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $supervisor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);

    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->medical_record_id)
        ->set('addendumType', 'correction')
        ->set('correctedField', 'vital_signs.blood_pressure')
        ->set('correctedValue', '110/70')
        ->set('correctionReason', 'Correcting a blood pressure transcription error.')
        ->set('approvalRequired', true)
        ->set('supervisingPhysicianId', $supervisor->user_id)
        ->call('saveAddendum')
        ->assertHasNoErrors();

    $addendum = MedicalRecordAddendum::sole();
    expect($addendum->status)->toBe('pending');

    Livewire::actingAs($supervisor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('approveCorrection', $addendum->id)
        ->assertHasNoErrors();

    expect($addendum->fresh()->status)->toBe('approved')
        ->and($record->vitalSign->blood_pressure)->toBe('120/80');
});

it('allows selecting clinical and vital fields after opening a general checkup prescription addendum', function (string $field, string $value, string $original) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);
    $prescription = Prescription::factory()->create(['medical_record_id' => $record->getKey(), 'doctor_id' => $doctor->getKey()]);
    $component = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openPrescriptionAddendum', $prescription->id);
    expect($component->instance()->correctionFieldOptions())->toHaveKeys(['diagnosis', 'vital_signs.blood_pressure'])->not->toHaveKey('prescription');
    $component->set('addendumType', 'correction')->set('correctedField', $field)->set('correctedValue', $value)->set('correctionReason', 'Correcting the encounter entry')
        ->call('saveAddendum')->assertHasNoErrors();
    $addendum = $record->addendums()->sole();
    expect($addendum->original_value)->toBe($original)->and($addendum->prescription_id)->toBeNull()
        ->and($prescription->addendums()->count())->toBe(0);
})->with([['diagnosis', 'Corrected assessment', 'Original assessment'], ['vital_signs.blood_pressure', '118/78', '120/80']]);

it('rejects prescription correction fields from the main general checkup addendum', function (string $field) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    [$record] = completedConsultationForAddendum($doctor);
    $prescription = Prescription::factory()->create(['medical_record_id' => $record->getKey(), 'doctor_id' => $doctor->getKey()]);
    $medication = PrescriptionMedication::factory()->create(['prescription_id' => $prescription->id]);
    $original = $medication->fresh()->getAttributes();
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->getKey())->set('addendumType', 'correction')
        ->assertDontSee('value="prescription"', false)->assertDontSee('Edit Prescription Correction')
        ->set('correctedField', $field)->set('correctedValue', 'Forged prescription correction')->set('correctionReason', 'Attempted correction')
        ->call('saveAddendum')->assertHasErrors('correctedField');
    expect($prescription->addendums()->count())->toBe(0)->and($record->addendums()->count())->toBe(0)
        ->and($medication->fresh()->getAttributes())->toBe($original);
})->with(['prescription', 'prescription.medications', 'prescription.dosage', 'prescription.quantity', 'prescription.refills', 'medications.0.instructions']);

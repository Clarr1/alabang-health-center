<?php

use App\Livewire\MedicalRecordDetails;
use App\Models\AuditLog;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use Livewire\Livewire;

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

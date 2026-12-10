<?php

use App\Livewire\MedicalRecordDetails;
use App\Livewire\PrenatalRecords;
use App\Livewire\VaccineRecords;
use App\Models\AuditLog;
use App\Models\MedicalRecordAddendum;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Services\AuditLogger;
use App\Services\PatientClinicalHistory;
use App\Services\PatientMedicalRecordPdf;
use Database\Factories\VitalSignFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/** @return array{0: User, 1: PrenatalRecord|VaccineRecord} */
function serviceAddendumEncounter(string $service): array
{
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $class = $service === 'Pre-Natal' ? PrenatalRecord::class : VaccineRecord::class;
    $record = $class::factory()->create(['handled_by' => $doctor->getKey()]);
    VitalSignFactory::new()->create(['patient_id' => $record->patient_id, 'queue_id' => $record->queue_id, 'blood_pressure' => '112/72']);

    return [$doctor, $record];
}

it('opens service addendums from record details and history with the complete selected encounter', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $module = $service === 'Pre-Natal' ? PrenatalRecords::class : VaccineRecords::class;
    $url = route('medical-records.show', ['record' => $record->patient_id, 'addendumService' => $service, 'addendumRecord' => $record->getKey()]);
    Livewire::actingAs($doctor)->test($module)->call('viewDetails', $record->getKey())->assertSee('Add Addendum')->assertSee($url);
    $this->get($url)->assertOk()->assertSee('Original encounter information')->assertSee('112/72')->assertSee('No prescription is associated with this encounter.');
    Livewire::test(MedicalRecordDetails::class, ['record' => $record->patient])->assertSee('Add Addendum')
        ->call('openServiceAddendum', $service, $record->getKey())->assertSet('addendumServiceRecordId', $record->getKey())
        ->assertSee('BMI')->assertSee('Original encounter information');
})->with(['Pre-Natal', 'Vaccine']);

it('saves supplementary service addendums without modifying or duplicating clinical data', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $tables = ['prenatal_records', 'vaccine_records', 'vital_signs', 'prescriptions', 'immunization_doses', 'queues'];
    $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()]);
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey())->set('correctedField', 'encounter')
        ->set('addendumReason', 'Missing Information')->set('addendumContent', 'Additional encounter findings')
        ->call('saveAddendum')->assertHasNoErrors()->assertSee('Additional encounter findings');
    $addendum = $record->addendums()->sole();
    expect($addendum->patient_id)->toBe($record->patient_id)->and($addendum->user_id)->toBe($doctor->getKey())
        ->and($addendum->medical_record_id)->toBeNull()->and($addendum->prescription_id)->toBeNull()
        ->and($addendum->status)->toBe('approved')->and($addendum->corrected_field_label)->toContain($service);
    foreach ($tables as $table) {
        expect(DB::table($table)->get()->toJson())->toBe($before[$table]);
    }
    $audit = AuditLog::where('record_type', 'MedicalRecordAddendum')->sole();
    expect($audit->action)->toBe('CREATE')->and($audit->record_description)->toContain($service, (string) $record->getKey());
    expect(fn () => $addendum->update(['content' => 'Changed']))->toThrow(LogicException::class);
})->with(['Pre-Natal', 'Vaccine']);

it('applies only approved service corrections while retaining originals and review audit history', function (string $service, string $decision) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $supervisor = User::factory()->create(['role' => 'Doctor']);
    $field = $service === 'Pre-Natal' ? 'remarks' : 'mother_name';
    $original = $record->form_data[$field];
    $details = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey())->set('addendumType', 'correction')
        ->set('correctedField', 'form_data.'.$field)->set('correctedValue', 'Corrected clinical entry')
        ->set('correctionReason', 'Correcting a transcription error')->set('approvalRequired', true)
        ->set('supervisingPhysicianId', $supervisor->getKey())->call('saveAddendum')->assertHasNoErrors();
    $addendum = $record->addendums()->sole();
    expect($addendum->original_value)->toBe($original)->and($addendum->status)->toBe('pending')
        ->and($record->fresh()->effectiveFormData()[$field])->toBe($original);
    $details->call('approveCorrection', $addendum->id)->assertForbidden();
    Livewire::actingAs($supervisor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call($decision === 'approved' ? 'approveCorrection' : 'rejectCorrection', $addendum->id)->assertHasNoErrors();
    expect($addendum->fresh()->status)->toBe($decision)->and($addendum->fresh()->approved_by)->toBe($supervisor->getKey())
        ->and($record->fresh()->form_data[$field])->toBe($original)
        ->and($record->fresh()->effectiveFormData()[$field])->toBe($decision === 'approved' ? 'Corrected clinical entry' : $original);
    expect(AuditLog::where('action', $decision === 'approved' ? 'APPROVE' : 'REJECT')->sole()->record_description)->toContain($service);
    $this->get(route('medical-records.history', $record->patient))->assertOk()->assertSee(ucfirst($decision))->assertSee('Correcting a transcription error');
    $html = view('medical-records.service-pdf', app(PatientMedicalRecordPdf::class)->data($record->fresh()))->render();
    expect($html)->toContain(ucfirst($decision), 'Correcting a transcription error');
})->with(['Pre-Natal', 'Vaccine'])->with(['approved', 'rejected']);

it('corrects encounter vitals without changing source measurements', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $before = $record->vitalSign->getAttributes();
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey())->set('addendumType', 'correction')
        ->set('correctedField', 'vital_signs.blood_pressure')->set('correctedValue', '118/78')
        ->set('correctionReason', 'Correcting the recorded measurement')->call('saveAddendum')->assertHasNoErrors();
    $addendum = $record->addendums()->sole();
    expect($addendum->original_value)->toBe('112/72')->and($record->vitalSign->fresh()->getAttributes())->toBe($before);
    $history = app(PatientClinicalHistory::class);
    $history->loadService($record);
    expect($history->sections($record)['Visit vital signs']['Blood pressure (mmHg)'])->toBe('118/78')
        ->and($history->sections($record, true)['Visit vital signs']['Blood pressure (mmHg)'])->toBe('112/72');
})->with(['Pre-Natal', 'Vaccine']);

it('isolates same patient same day encounters and never loads another visits prescription or vitals in addendum context', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $other = $record::factory()->create(['patient_id' => $record->patient_id, 'visit_date' => $record->visit_date]);
    $other->queue->update(['patient_id' => $record->patient_id]);
    VitalSignFactory::new()->create(['patient_id' => $record->patient_id, 'queue_id' => $other->queue_id, 'blood_pressure' => '199/99']);
    $foreignKey = $service === 'Pre-Natal' ? 'prenatal_record_id' : 'vaccine_record_id';
    $prescription = Prescription::factory()->create(['medical_record_id' => null, $foreignKey => $other->getKey(), 'doctor_id' => $doctor->getKey()]);
    PrescriptionMedication::factory()->create(['prescription_id' => $prescription->id, 'name' => 'OtherEncounterMedication']);
    $component = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey());
    $html = $component->html();
    $dialog = substr($html, strpos($html, 'aria-labelledby="addendum-form-title"'));
    expect($dialog)->toContain('112/72', 'No prescription is associated with this encounter.')->not->toContain('199/99', 'OtherEncounterMedication');
    $own = Prescription::factory()->create(['medical_record_id' => null, $foreignKey => $record->getKey(), 'doctor_id' => $doctor->getKey()]);
    PrescriptionMedication::factory()->create(['prescription_id' => $own->id, 'name' => 'SelectedEncounterMedication']);
    $component->call('closeAddendum')->call('openServiceAddendum', $service, $record->getKey());
    $html = $component->html();
    $dialog = substr($html, strpos($html, 'aria-labelledby="addendum-form-title"'));
    expect($dialog)->toContain('SelectedEncounterMedication')->not->toContain('OtherEncounterMedication', '199/99');
})->with(['Pre-Natal', 'Vaccine']);

it('enforces record patient service completion and role restrictions on service addendums', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $otherPatient = PatientInformation::factory()->create();
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $otherPatient])
        ->call('openServiceAddendum', $service, $record->getKey())->assertNotFound();
    $record->queue->update(['service' => $service === 'Vaccine' ? 'Pre-Natal' : 'Vaccine']);
    Livewire::test(MedicalRecordDetails::class, ['record' => $record->patient])->call('openServiceAddendum', $service, $record->getKey())->assertStatus(422);
    $record->queue->update(['service' => $service, 'status' => 'In Consultation']);
    Livewire::test(MedicalRecordDetails::class, ['record' => $record->patient])->call('openServiceAddendum', $service, $record->getKey())->assertStatus(422);
    $record->queue->update(['status' => 'Completed']);
    $admin = User::factory()->create(['role' => 'Admin']);
    Livewire::actingAs($admin)->test(MedicalRecordDetails::class, ['record' => $record->patient])->assertDontSee('Add Addendum')
        ->call('openServiceAddendum', $service, $record->getKey())->assertForbidden();
    expect(MedicalRecordAddendum::count())->toBe(0);
})->with(['Pre-Natal', 'Vaccine']);

it('validates service correction fields reasons values and supervising physicians', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $details = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey())->set('addendumType', 'correction')
        ->set('correctedField', 'patient_id')->set('correctedValue', 'forged')->call('saveAddendum')->assertHasErrors(['correctedField', 'correctionReason']);
    $details->set('correctedField', 'vital_signs.temperature')->set('correctionReason', 'Correcting entry')->set('correctedValue', '99')
        ->call('saveAddendum')->assertHasErrors('correctedValue');
    $admin = User::factory()->create(['role' => 'Admin']);
    $details->set('correctedValue', '36.5')->set('approvalRequired', true)->set('supervisingPhysicianId', $admin->getKey())
        ->call('saveAddendum')->assertHasErrors('supervisingPhysicianId');
    expect(MedicalRecordAddendum::count())->toBe(0);
})->with(['Pre-Natal', 'Vaccine']);

it('preserves linked vaccine dose rows when correcting an encounter immunization', function () {
    [$doctor, $record] = serviceAddendumEncounter('Vaccine');
    $data = $record->form_data;
    $date = $record->visit_date->toDateString();
    $data['immunizations'] = [['antigen' => 'OPV', 'dose' => '1', 'date' => $date]];
    $record->update(['form_data' => $data]);
    $dose = $record->doses()->create(['patient_id' => $record->patient_id, 'vaccine_name' => 'OPV', 'schedule' => '1', 'dose' => '1', 'status' => 'Completed', 'administered_at' => $date, 'recorded_by' => $doctor->getKey()]);
    $original = $dose->fresh()->getAttributes();
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', 'Vaccine', $record->getKey())->set('addendumType', 'correction')
        ->set('correctedField', 'form_data.immunizations.0.dose')->set('correctedValue', '2')
        ->set('correctionReason', 'The administered dose was entered incorrectly')->call('saveAddendum')->assertHasNoErrors();
    expect($record->fresh()->effectiveFormData()['immunizations'][0]['dose'])->toBe('2')
        ->and($record->fresh()->form_data['immunizations'][0]['dose'])->toBe('1')
        ->and($dose->fresh()->getAttributes())->toBe($original)->and($record->doses()->count())->toBe(1);
    $component = Livewire::test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', 'Vaccine', $record->getKey())->set('addendumType', 'correction')
        ->set('correctedField', 'form_data.immunizations.0.date')->set('correctedValue', $record->visit_date->copy()->addDay()->toDateString())
        ->set('correctionReason', 'Attempted date correction')->call('saveAddendum')->assertHasErrors('correctedValue');
    $component->set('correctedField', 'form_data.immunizations.0.antigen')->set('correctedValue', 'Unknown antigen')
        ->call('saveAddendum')->assertHasErrors('correctedValue');
    expect($record->addendums()->count())->toBe(1);
});

it('rechecks encounter completion at save time and rejects missing or foreign vital signs', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $component = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey())->set('correctedField', 'encounter')
        ->set('addendumReason', 'Missing Information')->set('addendumContent', 'Extra findings');
    $record->queue->update(['status' => 'In Consultation']);
    $component->call('saveAddendum')->assertStatus(422);
    $record->queue->update(['status' => 'Completed']);
    $record->vitalSign->update(['patient_id' => PatientInformation::factory()->create()->getKey()]);
    Livewire::test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey())->set('addendumType', 'correction')
        ->set('correctedField', 'vital_signs.blood_pressure')->set('correctedValue', '110/70')
        ->set('correctionReason', 'Attempted foreign vital correction')->call('saveAddendum')->assertStatus(422);
    expect(MedicalRecordAddendum::count())->toBe(0);
})->with(['Pre-Natal', 'Vaccine']);

it('requires selecting a service field for supplementation and protects the selected encounter properties', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $component = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey())->set('addendumReason', 'Missing Information')
        ->set('addendumContent', 'Extra findings')->call('saveAddendum')->assertHasErrors('correctedField');
    expect(fn () => $component->set('addendumServiceRecordId', 999))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(MedicalRecordAddendum::count())->toBe(0);
})->with(['Pre-Natal', 'Vaccine']);

it('offers encounter fields from prescription addendums and saves the selected section to its correct record', function (string $service, string $section) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $foreignKey = $service === 'Pre-Natal' ? 'prenatal_record_id' : 'vaccine_record_id';
    $prescription = Prescription::factory()->create(['medical_record_id' => null, $foreignKey => $record->getKey(), 'doctor_id' => $doctor->getKey()]);
    PrescriptionMedication::factory()->create(['prescription_id' => $prescription->id, 'name' => 'Encounter medication']);
    $field = match ($section) {
        'clinical' => 'form_data.'.($service === 'Pre-Natal' ? 'remarks' : 'mother_name'),
        'vital' => 'vital_signs.blood_pressure',
        default => 'prescription',
    };
    $value = $section === 'vital' ? '118/78' : 'Corrected encounter information';
    $component = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openPrescriptionAddendum', $prescription->id)->assertSet('correctedField', 'prescription');
    $options = $component->instance()->correctionFieldOptions();
    expect($options)->toHaveKeys(['vital_signs.blood_pressure', 'form_data.'.($service === 'Pre-Natal' ? 'remarks' : 'mother_name')])->not->toHaveKey('prescription');
    $component->set('addendumType', 'correction')->set('correctedField', $field)->set('correctedValue', $value)->set('correctionReason', 'Correcting the selected encounter section')
        ->call('saveAddendum');
    if ($section === 'prescription') {
        $component->assertHasErrors('correctedField');
        expect(MedicalRecordAddendum::count())->toBe(0);

        return;
    }
    $component->assertHasNoErrors();
    $addendum = MedicalRecordAddendum::sole();
    expect($addendum->corrected_field)->toBe($field)
        ->and($addendum->prescription_id)->toBeNull()
        ->and($addendum->getAttribute($foreignKey))->toBe($record->getKey());
    if ($section === 'vital') {
        expect($addendum->original_value)->toBe('112/72')->and($record->vitalSign->blood_pressure)->toBe('112/72');
    }
})->with(['Pre-Natal', 'Vaccine'])->with(['clinical', 'vital', 'prescription']);

it('excludes linked prescription correction options and rejects forged service corrections', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $foreignKey = $service === 'Pre-Natal' ? 'prenatal_record_id' : 'vaccine_record_id';
    $prescription = Prescription::factory()->create(['medical_record_id' => null, $foreignKey => $record->getKey(), 'doctor_id' => $doctor->getKey()]);
    $original = $prescription->fresh()->getAttributes();
    $this->actingAs($doctor);
    $historical = $prescription->addendums()->create([
        'patient_id' => $record->patient_id, 'user_id' => $doctor->getKey(), 'addendum_type' => 'correction', 'reason' => 'Correction',
        'content' => 'Historical correction reason', 'corrected_field' => 'prescription', 'original_value' => 'Original directions',
        'corrected_value' => 'Historical approved directions', 'status' => 'approved', 'created_at' => now(),
    ]);
    app(AuditLogger::class)->recordCreate($historical);
    $historicalBefore = $historical->fresh()->getAttributes();
    $auditBefore = AuditLog::where('record_type', 'MedicalRecordAddendum')->get()->toJson();
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openServiceAddendum', $service, $record->getKey())->set('addendumType', 'correction')
        ->assertDontSee('value="prescription"', false)->assertDontSee('optgroup label="Digital Prescription"', false)
        ->assertDontSee('Edit Prescription Correction')->assertSee('View Prescription')->assertSee('Print Prescription')
        ->set('correctedField', 'prescription')->set('correctedValue', 'Forged directions')
        ->set('correctionReason', 'Attempted correction')->call('saveAddendum')->assertHasErrors('correctedField');
    expect($prescription->addendums()->count())->toBe(1)->and($prescription->fresh()->getAttributes())->toBe($original)
        ->and($historical->fresh()->getAttributes())->toBe($historicalBefore)
        ->and(AuditLog::where('record_type', 'MedicalRecordAddendum')->get()->toJson())->toBe($auditBefore);
})->with(['Pre-Natal', 'Vaccine']);

it('keeps supplementary prescription addendums without allowing a switch to prescription corrections', function (string $service) {
    [$doctor, $record] = serviceAddendumEncounter($service);
    $foreignKey = $service === 'Pre-Natal' ? 'prenatal_record_id' : 'vaccine_record_id';
    $prescription = Prescription::factory()->create(['medical_record_id' => null, $foreignKey => $record->getKey(), 'doctor_id' => $doctor->getKey()]);
    $medication = PrescriptionMedication::factory()->create(['prescription_id' => $prescription->id]);
    $original = $medication->fresh()->getAttributes();
    $component = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openPrescriptionAddendum', $prescription->id)->assertSet('addendumType', 'supplementary')->assertSet('correctedField', 'prescription')
        ->set('addendumReason', 'Additional Clinical Notes')->set('addendumContent', 'Additional counseling documented')
        ->call('saveAddendum')->assertHasNoErrors();
    expect($prescription->addendums()->sole()->addendum_type)->toBe('supplementary')
        ->and($prescription->addendums()->sole()->corrected_value)->toBeNull()->and($medication->fresh()->getAttributes())->toBe($original);
    $component->call('openPrescriptionAddendum', $prescription->id)->set('addendumType', 'correction')->assertSet('correctedField', '')
        ->assertDontSee('value="prescription"', false)->set('correctedField', 'prescription')->set('correctedValue', 'Forged correction')
        ->set('correctionReason', 'Attempted correction')->call('saveAddendum')->assertHasErrors('correctedField');
    expect($prescription->addendums()->count())->toBe(1);
})->with(['Pre-Natal', 'Vaccine']);

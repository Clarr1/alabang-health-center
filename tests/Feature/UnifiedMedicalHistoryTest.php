<?php

use App\Livewire\MedicalRecordDetails;
use App\Models\MedicalRecordAddendum;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Services\PatientClinicalHistory;
use App\Services\PatientMedicalRecordPdf;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
});

it('merges saved services by clinical date with no duplicates and filters each service', function () {
    $consultation = MedicalRecordFactory::new()->create(['consultation_date' => '2026-10-02', 'diagnosis' => 'ConsultationHistoryMarker']);
    $patient = $consultation->patient;
    $prenatal = PrenatalRecord::factory()->create(['patient_id' => $patient->getKey(), 'visit_date' => '2026-10-03', 'created_at' => '2026-01-01', 'form_data' => ['remarks' => 'PrenatalHistoryMarker', 'lmp' => '2026-03-01']]);
    $prenatal->queue->update(['patient_id' => $patient->getKey()]);
    $vaccine = VaccineRecord::factory()->create(['patient_id' => $patient->getKey(), 'visit_date' => '2026-10-01', 'created_at' => '2026-12-01', 'form_data' => ['immunizations' => [['antigen' => 'VaccineHistoryMarker', 'dose' => '1', 'date' => '2026-10-01']]]]);
    $vaccine->queue->update(['patient_id' => $patient->getKey()]);
    PrenatalRecord::factory()->create(['form_data' => ['remarks' => 'OtherPatientSecret']]);
    $response = $this->get(route('medical-records.history', $patient))->assertOk()
        ->assertSeeInOrder(['PrenatalHistoryMarker', 'ConsultationHistoryMarker', 'VaccineHistoryMarker'])
        ->assertSee('3 encounters')->assertDontSee('OtherPatientSecret')->assertSee('LMP');
    expect(substr_count($response->getContent(), 'wire:key="service-row-'))->toBe(2);
    expect(substr_count($response->getContent(), 'wire:key="consultation-row-'))->toBe(1);
    $history = app(PatientClinicalHistory::class)->encounters($patient->load('medicalRecords.queue', 'prenatalRecords.queue', 'vaccineRecords.queue'));
    expect($history->map(fn ($record) => PatientClinicalHistory::service($record))->all())->toBe(['Pre-Natal', "Doctor's Consultation", 'Vaccine']);
    foreach (['Pre-Natal' => 'PrenatalHistoryMarker', 'Vaccine' => 'VaccineHistoryMarker', "Doctor's Consultation" => 'ConsultationHistoryMarker'] as $service => $marker) {
        $component = Livewire::test(MedicalRecordDetails::class, ['record' => $patient])->set('serviceFilter', $service)->assertSee($marker);
        foreach (['PrenatalHistoryMarker', 'VaccineHistoryMarker'] as $otherMarker) {
            if ($otherMarker !== $marker) {
                $component->assertDontSee($otherMarker);
            }
        }
    }
});

it('keeps same day services separate and rejects incomplete or mismatched queue links', function () {
    $prenatal = PrenatalRecord::factory()->create(['visit_date' => '2026-10-01']);
    $vaccine = VaccineRecord::factory()->create(['patient_id' => $prenatal->patient_id, 'visit_date' => '2026-10-01']);
    $vaccine->queue->update(['patient_id' => $prenatal->patient_id]);
    $patient = $prenatal->patient;
    $history = fn () => app(PatientClinicalHistory::class)->encounters($patient->fresh()->load('medicalRecords.queue', 'prenatalRecords.queue', 'vaccineRecords.queue'));
    expect($history())->toHaveCount(2);
    $vaccine->queue->update(['status' => 'In Consultation']);
    expect($history())->toHaveCount(1);
    $vaccine->queue->update(['status' => 'Completed', 'patient_id' => PatientInformation::factory()->create()->getKey()]);
    expect($history())->toHaveCount(1);
    $vaccine->queue->update(['patient_id' => $patient->getKey(), 'service' => 'Pre-Natal']);
    expect($history())->toHaveCount(1);
});

it('shows and prints only the selected service with its own vitals prescription and correction history', function (string $model, string $service) {
    $record = $model::factory()->create(['form_data' => ['remarks' => 'SelectedPrenatalClinicalMarker', 'immunizations' => [['antigen' => 'SelectedVaccineMarker', 'dose' => '2', 'date' => '2026-10-01']]]]);
    $patient = $record->patient;
    $other = $model::factory()->create(['form_data' => ['remarks' => 'UnrelatedSecret', 'immunizations' => [['antigen' => 'UnrelatedSecret']]]]);
    $vital = VitalSignFactory::new()->create(['patient_id' => $patient->getKey(), 'queue_id' => $record->queue_id, 'blood_pressure' => '112/72']);
    VitalSignFactory::new()->create(['patient_id' => $patient->getKey(), 'blood_pressure' => '199/99']);
    $foreignKey = $service === 'Pre-Natal' ? 'prenatal_record_id' : 'vaccine_record_id';
    $prescription = Prescription::factory()->create(['medical_record_id' => null, $foreignKey => $record->getKey(), 'doctor_id' => $record->handled_by]);
    PrescriptionMedication::factory()->create(['prescription_id' => $prescription->id, 'name' => 'SelectedServiceMedicine']);
    MedicalRecordAddendum::create(['prescription_id' => $prescription->id, 'patient_id' => $patient->getKey(), 'user_id' => auth()->id(), 'addendum_type' => 'correction', 'reason' => 'Correction', 'content' => 'Clarify directions', 'corrected_field' => 'prescription', 'original_value' => 'Original directions', 'corrected_value' => 'ApprovedServiceDirections', 'status' => 'approved', 'created_at' => now()]);
    MedicalRecordAddendum::create(['prescription_id' => $prescription->id, 'patient_id' => $patient->getKey(), 'user_id' => auth()->id(), 'addendum_type' => 'correction', 'reason' => 'Correction', 'content' => 'Pending review', 'corrected_field' => 'prescription', 'corrected_value' => 'PendingServiceDirections', 'status' => 'pending', 'created_at' => now()]);
    $parameters = ['patient' => $patient, 'record' => $record->getKey(), 'service' => $service];
    $before = DB::table($record->getTable())->get()->toJson();
    $this->get(route('medical-records.history', $patient))->assertOk()->assertSee('SelectedServiceMedicine')->assertSee('112/72')->assertDontSee('UnrelatedSecret')->assertDontSee('199/99');
    $data = app(PatientMedicalRecordPdf::class)->data($record->fresh());
    expect($data['record']->getRelation('vitalSign')->getKey())->toBe($vital->getKey());
    $html = view('medical-records.service-pdf', $data)->render();
    expect($html)->toContain($service, '112/72', 'SelectedServiceMedicine', 'Approved correction: ApprovedServiceDirections', 'Proposed correction: PendingServiceDirections')->not->toContain('UnrelatedSecret', '199/99');
    $this->get(route('medical-records.print', $parameters))->assertOk()->assertSee($service)->assertSee(route('medical-records.pdf', $parameters));
    foreach (['medical-records.pdf', 'medical-records.download'] as $route) {
        $response = $this->get(route($route, $parameters))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        expect($response->getContent())->toStartWith('%PDF-');
        $this->get(route($route, [...$parameters, 'patient' => $other->patient_id]))->assertNotFound();
    }
    expect(DB::table($record->getTable())->get()->toJson())->toBe($before);
    $this->get(route('medical-records.print', [...$parameters, 'patient' => $other->patient_id]))->assertNotFound();
    $this->get(route('medical-records.pdf', [...$parameters, 'service' => 'Invalid']))->assertNotFound();
    $this->actingAs(User::factory()->create(['role' => 'Local Health Unit Staff']));
    foreach (['medical-records.print', 'medical-records.pdf', 'medical-records.download'] as $route) {
        $this->get(route($route, $parameters))->assertForbidden();
    }
})->with([[PrenatalRecord::class, 'Pre-Natal'], [VaccineRecord::class, 'Vaccine']]);

it('prints approved consultation corrections while preserving originals and pending history', function () {
    $record = MedicalRecordFactory::new()->create(['assessment_notes' => 'Original assessment notes']);
    $record->vitalSign->update(['blood_pressure' => '120/80']);
    foreach ([['vital_signs.blood_pressure', '120/80', '110/70', 'approved'], ['assessment_notes', 'Original assessment notes', 'ApprovedAssessmentMarker', 'approved'], ['assessment_notes', 'Original assessment notes', 'PendingAssessmentMarker', 'pending']] as [$field, $original, $corrected, $status]) {
        MedicalRecordAddendum::create(['medical_record_id' => $record->getKey(), 'patient_id' => $record->patient_id, 'user_id' => auth()->id(), 'addendum_type' => 'correction', 'reason' => 'Correction', 'content' => 'Clinical clarification', 'corrected_field' => $field, 'original_value' => $original, 'corrected_value' => $corrected, 'status' => $status, 'created_at' => now()]);
    }
    $data = app(PatientMedicalRecordPdf::class)->data($record);
    expect(app(PatientMedicalRecordPdf::class)->consultationFields($data['record'])['Assessment Notes (A)'])->toBe('ApprovedAssessmentMarker');
    $html = view('medical-records.pdf', $data)->render();
    expect($html)->toContain('110/70 mmHg', 'Original assessment notes', 'Approved correction: ApprovedAssessmentMarker', 'Proposed correction: PendingAssessmentMarker');
    $this->get(route('medical-records.history', $record->patient_id))->assertOk()->assertSee('110/70 mmHg')->assertSee('ApprovedAssessmentMarker');
    expect($record->fresh()->assessment_notes)->toBe('Original assessment notes')->and($record->vitalSign->fresh()->blood_pressure)->toBe('120/80');
});

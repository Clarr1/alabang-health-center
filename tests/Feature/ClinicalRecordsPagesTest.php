<?php

use App\Livewire\ConsultationRecords;
use App\Livewire\MedicalRecordsForm;
use App\Livewire\PatientServiceQueue;
use App\Livewire\PrenatalRecords;
use App\Livewire\VaccineRecords;
use App\Models\Household;
use App\Models\ImmunizationDose;
use App\Models\MedicalRecordAddendum;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Queue;
use App\Models\Symptom;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Services\PatientServiceForms;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

dataset('clinical history pages', [
    'consultation' => [ConsultationRecords::class, 'consultation.records', 'General Check-up Records'],
    'prenatal' => [PrenatalRecords::class, 'pre-natal.records', 'Pre-Natal Records'],
    'vaccine' => [VaccineRecords::class, 'vaccine.records', 'Vaccine Records'],
]);

function clinicalHistoryRecord(string $component, ?PatientInformation $patient = null, string $date = '2026-12-01'): Model
{
    $patient ??= PatientInformation::factory()->create();
    if ($component === ConsultationRecords::class) {
        $vital = VitalSignFactory::new()->create(['patient_id' => $patient->patient_id]);

        return MedicalRecordFactory::new()->create([
            'patient_id' => $patient->patient_id, 'vital_signs_id' => $vital->vital_id, 'consultation_date' => $date,
            'chief_complaint' => 'Persistent cough', 'treatment' => 'Rest and hydration',
            'custom_symptoms' => ['Saved custom symptom'], 'assessment_notes' => 'Detailed assessment',
        ]);
    }
    $service = $component === PrenatalRecords::class ? 'Pre-Natal' : 'Vaccine';
    DB::table('queue_days')->insertOrIgnore(['queue_date' => $date, 'last_number' => 0]);
    $queue = Queue::factory()->create(['patient_id' => $patient->patient_id, 'service' => $service, 'status' => 'Completed', 'queue_date' => $date]);
    $model = $component === PrenatalRecords::class ? PrenatalRecord::class : VaccineRecord::class;

    return $model::factory()->create(['queue_id' => $queue->queue_id, 'patient_id' => $patient->patient_id, 'visit_date' => $date]);
}

it('links each workspace to its dedicated records page', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    Livewire::actingAs($doctor)->test(MedicalRecordsForm::class)
        ->assertSee('View General Check-up Records')->assertSee(route('consultation.records'), false);
    foreach (['Pre-Natal' => 'pre-natal.records', 'Vaccine' => 'vaccine.records'] as $service => $route) {
        Livewire::test(PatientServiceQueue::class, ['service' => $service])
            ->assertSee('View '.$service.' Records')->assertSee(route($route), false);
    }
});

it('allows admin and doctor page access', function (string $component, string $route, string $title) {
    foreach (['Admin', 'Doctor'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]))->get(route($route))->assertOk()->assertSee($title);
    }
})->with('clinical history pages');

it('shows separate encounters newest first with actual patient and family information', function (string $component) {
    $patient = PatientInformation::factory()->create([
        'first_name' => 'Maria', 'middle_name' => 'Elena', 'last_name' => 'Santos',
        'household_id' => Household::factory()->create(['family_number' => 'FN-HISTORY-CLINICAL'])->id,
    ]);
    $older = clinicalHistoryRecord($component, $patient, '2026-11-01');
    $newer = clinicalHistoryRecord($component, $patient, '2026-12-01');
    $page = Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))->test($component)
        ->assertSee('Maria Elena Santos')->assertSee('FN-HISTORY-CLINICAL');
    expect($page->get('records')->getCollection()->modelKeys())->toBe([$newer->getKey(), $older->getKey()]);
})->with('clinical history pages');

it('searches patients and preserves date filters and pagination', function (string $component) {
    $patient = PatientInformation::factory()->create([
        'patient_id' => 1, 'first_name' => 'Maria', 'middle_name' => 'Elena', 'last_name' => 'Santos',
        'household_id' => Household::factory()->create(['family_number' => 'FN-CLINICAL-SEARCH'])->id,
    ]);
    for ($index = 0; $index < 17; $index++) {
        clinicalHistoryRecord($component, $patient);
    }
    clinicalHistoryRecord($component, null, '2026-11-01');
    $page = Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))->test($component);
    foreach (['1', 'Maria Elena Santos', 'Santos, Maria', 'FN-CLINICAL-SEARCH'] as $search) {
        $page->set('search', $search);
        expect($page->get('records')->total())->toBe(17);
    }
    $page->set('from', '2026-12-01')->set('to', '2026-12-01')->call('nextPage')
        ->assertSet('search', 'FN-CLINICAL-SEARCH')->assertSet('from', '2026-12-01')->assertSet('to', '2026-12-01');
    expect($page->get('records')->currentPage())->toBe(2)->and($page->get('records')->count())->toBe(2);
    $page->set('perPage', 25);
    expect($page->get('records')->currentPage())->toBe(1)->and($page->get('records')->count())->toBe(17);
    $page->set('search', 'NobodyMatches')->assertSee('No records match the selected filters.')
        ->call('clearFilters')->assertSet('search', '')->assertSet('from', '')->assertSet('to', '')->assertSet('perPage', 15);
    expect($page->get('records')->total())->toBe(18);
})->with('clinical history pages');

it('renders complete read only details without changing the encounter', function (string $component) {
    $record = clinicalHistoryRecord($component);
    $original = $record->fresh()->getAttributes();
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $page = Livewire::actingAs($doctor)->test($component)->call('viewDetails', $record->getKey())
        ->assertSet('selectedRecordId', $record->getKey())->assertSee('Saved At (PHT)')
        ->assertSee('View Patient Medical History')->assertDontSee('wire:submit=', false)
        ->assertDontSee('Delete')->assertDontSee('Edit');
    if ($component === ConsultationRecords::class) {
        $page->assertSee('Persistent cough')->assertSee('Saved custom symptom')->assertSee('Detailed assessment')
            ->assertSee('Encounter Vital Signs')->assertSee('120/80');
    } else {
        $page->assertSee('Patient information at visit')->assertSee('Queue Status')->assertSee('Completed');
    }
    $page->call('closeDetails')->assertSet('selectedRecordId', null);
    expect($record->fresh()->getAttributes())->toBe($original);
    expect(fn () => $page->set('selectedRecordId', $record->getKey()))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $page->call('viewDetails', 999999))->toThrow(ModelNotFoundException::class);
})->with('clinical history pages');

it('applies inclusive visit dates and deterministic ordering for the same patient', function (string $component) {
    $patient = PatientInformation::factory()->create();
    clinicalHistoryRecord($component, $patient, '2026-11-30');
    $first = clinicalHistoryRecord($component, $patient, '2026-12-01');
    $second = clinicalHistoryRecord($component, $patient, '2026-12-02');
    $third = clinicalHistoryRecord($component, $patient, '2026-12-02');
    clinicalHistoryRecord($component, $patient, '2026-12-03');
    $page = Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))->test($component)
        ->set('from', '2026-12-01')->set('to', '2026-12-02');
    expect($page->get('records')->getCollection()->modelKeys())->toBe([$third->getKey(), $second->getKey(), $first->getKey()]);
})->with('clinical history pages');

it('shows empty states and validates filters safely', function (string $component) {
    Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))->test($component)
        ->assertSee('No records have been recorded yet.')
        ->set('from', 'invalid')->assertHasErrors('from')->assertSee('The from field must match the format Y-m-d.')
        ->set('from', '2026-12-02')->set('to', '2026-12-01')->assertHasErrors('to')
        ->call('clearFilters')->set('perPage', 500)->assertHasErrors('perPage')
        ->call('clearFilters')->assertHasNoErrors();
})->with('clinical history pages');

it('denies guests staff and inactive accounts on routes and Livewire actions', function (string $component, string $route) {
    $this->get(route($route))->assertRedirect(route('login'));
    foreach ([['role' => 'Local Health Unit Staff'], ['role' => 'Doctor', 'is_active' => false]] as $attributes) {
        $user = User::factory()->create($attributes);
        $this->actingAs($user)->get(route($route))->assertForbidden();
        Livewire::actingAs($user)->test($component)->assertForbidden();
    }
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $record = clinicalHistoryRecord($component);
    $page = Livewire::actingAs($doctor)->test($component);
    $doctor->forceFill(['role' => 'Local Health Unit Staff'])->save();
    Livewire::actingAs($doctor->fresh());
    $page->call('viewDetails', $record->getKey())->assertForbidden();
})->with('clinical history pages');

it('filters consultation diagnosis using approved corrections and shows saved symptom names', function () {
    $record = clinicalHistoryRecord(ConsultationRecords::class);
    $record->symptoms()->attach(Symptom::factory()->create(), ['symptom_name' => 'Original saved symptom']);
    $doctor = User::factory()->create(['role' => 'Doctor']);
    MedicalRecordAddendum::create([
        'medical_record_id' => $record->getKey(), 'patient_id' => $record->patient_id, 'user_id' => $doctor->user_id,
        'addendum_type' => 'correction', 'reason' => 'Correction of Diagnosis', 'content' => 'Diagnosis clarified',
        'corrected_field' => 'diagnosis', 'original_value' => $record->diagnosis, 'corrected_value' => 'Corrected assessment',
        'status' => 'approved', 'created_at' => now(),
    ]);
    $page = Livewire::actingAs($doctor)->test(ConsultationRecords::class)->assertSee('Corrected assessment')
        ->assertSee('Original saved symptom')->set('diagnosis', 'Corrected');
    expect($page->get('records')->total())->toBe(1);
    $page->set('diagnosis', 'Private diagnosis');
    expect($page->get('records')->total())->toBe(0);
    $page->call('clearFilters')->call('viewDetails', $record->getKey())->assertSee('Diagnosis clarified')
        ->assertSee('Original: Private diagnosis')->assertSee('Correction: Corrected assessment');
    expect($record->fresh()->diagnosis)->toBe('Private diagnosis');
});

it('filters prenatal classifications and displays preserved pregnancy examination and history', function () {
    $record = clinicalHistoryRecord(PrenatalRecords::class);
    $record->update(['form_data' => array_replace(PatientServiceForms::emptyData('Pre-Natal'), [
        'risk_code' => 'HIGH', 'nutritional_status' => 'NORMAL', 'aog' => '24 weeks', 'preg' => 'G2',
        'parity' => 'P1', 'blood_pressure' => '110/70', 'weight' => 60, 'remarks' => 'Routine assessment',
        'pregnancies' => [['pregnancy_number' => 1, 'year_detected' => '2024', 'outcome' => 'Live birth']],
        'hgb' => '12.4', 'return_date' => '2026-12-15',
    ])]);
    clinicalHistoryRecord(PrenatalRecords::class);
    $page = Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))->test(PrenatalRecords::class)
        ->set('riskCode', 'HIGH')->set('nutritionalStatus', 'NORMAL')
        ->assertSee('24 weeks')->assertSee('G2 / P1')->assertSee('110/70 mmHg')->assertSee('60.0 kg');
    expect($page->get('records')->total())->toBe(1);
    $page->call('viewDetails', $record->getKey())->assertSee('Live birth')->assertSee('12.4')->assertSee('2026-12-15');
    $page->call('closeDetails')->set('nutritionalStatus', 'UW');
    expect($page->get('records')->total())->toBe(0);
});

it('keeps a vaccine visit as one row and matches vaccine and dose on the same administration', function () {
    $visit = clinicalHistoryRecord(VaccineRecords::class);
    foreach ([['BCG', '1'], ['IPV', '2']] as [$vaccine, $number]) {
        ImmunizationDose::factory()->create([
            'patient_id' => $visit->patient_id, 'vaccine_record_id' => $visit->id,
            'vaccine_name' => $vaccine, 'dose' => $number, 'status' => 'Completed',
            'administered_at' => '2026-12-01', 'administered_by' => 'Nurse Example', 'remarks' => 'Dose tolerated',
        ]);
    }
    $other = clinicalHistoryRecord(VaccineRecords::class);
    $page = Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))->test(VaccineRecords::class)
        ->assertSee('BCG')->assertSee('IPV')->assertSee('Nurse Example');
    expect($page->get('records')->total())->toBe(2);
    $page->set('vaccineName', 'BCG')->set('doseNumber', '2');
    expect($page->get('records')->total())->toBe(0);
    $page->set('doseNumber', '1');
    expect($page->get('records')->getCollection()->modelKeys())->toBe([$visit->id]);
    $page->call('viewDetails', $visit->id)->assertSee('Dose record #')->assertSee('Dose tolerated')->assertSee('Dec 1, 2026');
    expect(ImmunizationDose::count())->toBe(2)->and(VaccineRecord::count())->toBe(2);
});

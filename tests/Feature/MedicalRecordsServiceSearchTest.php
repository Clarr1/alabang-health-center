<?php

use App\Livewire\MedicalRecordDetails;
use App\Livewire\MedicalRecordsTable;
use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Queue;
use App\Models\User;
use App\Models\VaccineRecord;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

function createSearchClinicalRecord(PatientInformation $patient, string $service, string $date): void
{
    if ($service === 'General Check-up') {
        MedicalRecordFactory::new()->create([
            'patient_id' => $patient->patient_id,
            'vital_signs_id' => VitalSignFactory::new()->state(['patient_id' => $patient->patient_id]),
            'consultation_date' => $date, 'diagnosis' => 'GeneralCheckupSearchMarker',
        ]);

        return;
    }

    $queue = Queue::factory()->create(['patient_id' => $patient->patient_id, 'service' => $service, 'status' => 'Completed']);
    $model = $service === 'Pre-Natal' ? PrenatalRecord::class : VaccineRecord::class;
    $model::factory()->create([
        'patient_id' => $patient->patient_id, 'queue_id' => $queue->queue_id, 'visit_date' => $date,
        'form_data' => $service === 'Pre-Natal'
            ? ['remarks' => 'Pre-NatalSearchMarker']
            : ['immunizations' => [['antigen' => 'VaccineSearchMarker', 'dose' => '1', 'date' => $date]]],
    ]);
}

it('finds one patient by name ID and family number for every combination of clinical services', function (array $services) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $household = Household::factory()->create(['family_number' => 'FN-SEARCH-2042']);
    $patient = PatientInformation::factory()->create([
        'first_name' => 'SearchMaria', 'middle_name' => 'Elena', 'last_name' => 'SearchSantos', 'household_id' => $household->id,
    ]);
    $emptyPatient = PatientInformation::factory()->create(['household_id' => $household->id]);
    foreach ($services as $service) {
        createSearchClinicalRecord($patient, $service, '2026-10-10');
        createSearchClinicalRecord($patient, $service, '2026-10-20');
    }
    $unrelated = PatientInformation::factory()->create();
    createSearchClinicalRecord($unrelated, 'Vaccine', '2026-10-21');

    $page = Livewire::actingAs($doctor)->test(MedicalRecordsTable::class);
    expect($page->get('patients')->total())->toBe(2);
    foreach (['SearchMaria SearchSantos', 'SearchSantos Elena SearchMaria', (string) $patient->patient_id, 'FN-SEARCH-2042', 'SEARCH-204'] as $search) {
        $page->set('search', $search)->assertHasNoErrors();
        $patients = $page->get('patients');
        expect($patients->total())->toBe(1)->and($patients->modelKeys())->toBe([$patient->patient_id]);
        $result = $patients->first();
        expect($result->medical_records_count + $result->prenatal_records_count + $result->vaccine_records_count)->toBe(count($services) * 2);
    }
    $page->set('search', (string) $emptyPatient->patient_id);
    expect($page->get('patients')->total())->toBe(0);

    $details = Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $patient]);
    expect($details->viewData('encounters'))->toHaveCount(count($services) * 2);
    expect($details->viewData('visibleEncounters'))->toHaveCount(count($services) * 2);
    expect($details->viewData('encounters')->pluck('patient_id')->unique()->all())->toBe([$patient->patient_id]);
    $history = $this->get(route('medical-records.history', $patient))->assertOk();
    foreach ($services as $service) {
        $details->assertSee($service)->assertSee($service === 'General Check-up' ? 'GeneralCheckupSearchMarker' : $service.'SearchMarker');
        $history->assertSee($service)->assertSee($service === 'General Check-up' ? 'GeneralCheckupSearchMarker' : $service.'SearchMarker');
    }
})->with([
    'general check-up only' => [['General Check-up']],
    'prenatal only' => [['Pre-Natal']],
    'vaccine only' => [['Vaccine']],
    'general and prenatal' => [['General Check-up', 'Pre-Natal']],
    'general and vaccine' => [['General Check-up', 'Vaccine']],
    'prenatal and vaccine' => [['Pre-Natal', 'Vaccine']],
    'all services' => [['General Check-up', 'Pre-Natal', 'Vaccine']],
]);

it('filters counts and latest dates across all services without bypassing patient search', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $patient = PatientInformation::factory()->create();
    foreach (['General Check-up', 'Pre-Natal', 'Vaccine'] as $index => $service) {
        createSearchClinicalRecord($patient, $service, '2026-10-'.(10 + $index));
    }
    $unrelated = PatientInformation::factory()->create();
    createSearchClinicalRecord($unrelated, 'Pre-Natal', '2026-10-13');
    $page = Livewire::actingAs($doctor)->test(MedicalRecordsTable::class);
    expect($page->get('patients')->modelKeys())->toBe([$unrelated->patient_id, $patient->patient_id]);
    foreach (['2026-10-10', '2026-10-11', '2026-10-12'] as $date) {
        $page->call('clearFilters')->set('search', (string) $patient->patient_id)->set('fromDate', $date)->set('toDate', $date)->assertHasNoErrors();
        $patients = $page->get('patients');
        expect($patients->modelKeys())->toBe([$patient->patient_id]);
        $result = $patients->first();
        expect($result->medical_records_count + $result->prenatal_records_count + $result->vaccine_records_count)->toBe(1);
        $page->assertSee(Carbon::parse($date)->format('d M Y'));
    }
    $page->call('clearFilters')->set('search', (string) $patient->patient_id)->set('fromDate', '2026-10-13');
    expect($page->get('patients')->total())->toBe(0);
    $page->call('clearFilters')->set('search', 'no-matching-name');
    expect($page->get('patients')->total())->toBe(0);
});

it('filters patients counts and latest dates by service together with search and dates', function (string $service, string $identifier) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $patients = [];
    foreach (['General Check-up', 'Vaccine', 'Pre-Natal'] as $name) {
        $patients[$name] = PatientInformation::factory()->create();
        createSearchClinicalRecord($patients[$name], $name, '2026-10-10');
    }
    $mixed = PatientInformation::factory()->create();
    createSearchClinicalRecord($mixed, $service, '2026-10-20');
    createSearchClinicalRecord($mixed, $service, '2026-10-21');
    createSearchClinicalRecord($mixed, $service === 'Vaccine' ? 'Pre-Natal' : 'Vaccine', '2026-10-30');

    $page = Livewire::actingAs($doctor)->test(MedicalRecordsTable::class)
        ->assertSee('All Services')->assertSee('id="records-service"', false)
        ->call('setPage', 2)->set('service', $identifier)->assertHasNoErrors();
    $results = $page->get('patients');
    expect($results->currentPage())->toBe(1)
        ->and($results->modelKeys())->toBe([$mixed->patient_id, $patients[$service]->patient_id]);
    $result = $results->first();
    expect($result->medical_records_count + $result->prenatal_records_count + $result->vaccine_records_count)->toBe(2);
    $page->assertSee('21 Oct 2026')->assertDontSee('30 Oct 2026')
        ->set('search', (string) $mixed->patient_id)->set('fromDate', '2026-10-21')->set('toDate', '2026-10-21');
    $result = $page->get('patients')->sole();
    expect($result->medical_records_count + $result->prenatal_records_count + $result->vaccine_records_count)->toBe(1);
    $page->set('fromDate', '2026-10-22')->set('toDate', '2026-10-30');
    expect($page->get('patients')->total())->toBe(0);
    $page->call('clearFilters')->assertSet('service', '')->assertSet('search', '')->assertHasNoErrors();
    expect($page->get('patients')->total())->toBe(4);
    $page->set('service', 'invalid')->assertHasErrors('service');
    expect($page->get('patients')->total())->toBe(0);
    $page->call('clearFilters')->assertHasNoErrors();

    $parameters = ['record' => $mixed->patient_id, 'service' => $identifier];
    $this->get(route('medical-records.show', $parameters))->assertOk()
        ->assertSeeHtml('href="'.e(route('medical-records.index', ['service' => $identifier])).'"');
})->with([
    'general check-up' => ['General Check-up', Queue::CONSULTATION_SERVICE],
    'vaccine' => ['Vaccine', 'Vaccine'],
    'prenatal' => ['Pre-Natal', 'Pre-Natal'],
]);

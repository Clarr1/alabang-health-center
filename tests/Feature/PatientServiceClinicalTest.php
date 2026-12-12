<?php

use App\Livewire\PatientServiceQueue;
use App\Livewire\QueueDashboard;
use App\Livewire\QueueDisplay;
use App\Models\Household;
use App\Models\ImmunizationDose;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Queue;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Models\VitalSign;
use App\Services\PatientServiceForms;
use App\Services\PatientServiceVisits;
use App\Services\QueueWorkflow;
use Database\Factories\VitalSignFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('completes prenatal visits with the reference fields and retains a separate record for every visit', function () {
    $staff = User::factory()->create();
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $patient = PatientInformation::factory()->create();
    $this->actingAs($staff);
    $workflow = app(QueueWorkflow::class);
    $first = $workflow->addPatient($patient->patient_id, 'Pre-Natal');
    $workflow->transition($first->queue_id, 'Waiting', 'Called');
    $workflow->transition($first->queue_id, 'Called', 'Vital Signs');
    $workflow->saveVitalSigns($first->queue_id, $first->patient_id, fn (Queue $visit): VitalSign => VitalSign::create(['queue_id' => $visit->queue_id, 'patient_id' => $visit->patient_id, 'recorded_by' => auth()->id(), 'recorded_at' => now()]));
    $component = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => 'Pre-Natal'])
        ->call('openVisit', $first->queue_id)->assertHasNoErrors()->assertSee('Pre-Natal Record')
        ->set('data.lmp', now()->subMonths(4)->toDateString())->set('data.blood_pressure', '110/70')
        ->set('data.nutritional_status', 'NORMAL')->set('data.hgb', '12.4')->set('data.hiv', 'Non-reactive')
        ->set('data.husband', 'Jose Example')->set('data.tt_td1', now()->subYear()->toDateString())
        ->call('addRow', 'pregnancies')->set('data.pregnancies.0.pregnancy_number', 1)
        ->set('data.pregnancies.0.year_detected', '2022')->set('data.pregnancies.0.outcome', 'Live birth')
        ->call('addRow', 'postpartum')->set('data.postpartum.0.birth_weight', 3.2)
        ->set('data.remarks', 'First visit')->call('saveVisit')->assertHasNoErrors()->assertSet('readOnly', true)
        ->assertSee('record saved and queue visit completed')->assertDispatched('service-visit-saved')
        ->refresh()->assertNotDispatched('service-visit-saved');
    $record = $patient->prenatalRecords()->sole();
    expect($record->form_data['hiv'])->toBe('Non-reactive')->and($record->queue_id)->toBe($first->queue_id)
        ->and($record->handled_by)->toBe($doctor->user_id)->and($record->patient_snapshot['name'])->toContain($patient->first_name)
        ->and($first->fresh()->status)->toBe('Completed')->and($first->fresh()->completed_at)->not->toBeNull();
    $component->call('saveVisit')->assertHasErrors('queue')->assertNotDispatched('service-visit-saved');
    $this->actingAs($staff);
    $second = $workflow->addPatient($patient->patient_id, 'Pre-Natal');
    $workflow->transition($second->queue_id, 'Waiting', 'Called');
    $workflow->transition($second->queue_id, 'Called', 'Vital Signs');
    $workflow->saveVitalSigns($second->queue_id, $second->patient_id, fn (Queue $visit): VitalSign => VitalSign::create(['queue_id' => $visit->queue_id, 'patient_id' => $visit->patient_id, 'recorded_by' => auth()->id(), 'recorded_at' => now()]));
    $next = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => 'Pre-Natal'])
        ->call('openVisit', $second->queue_id)->assertSet('data.husband', 'Jose Example')
        ->assertSet('data.hgb', '')->assertSet('data.hiv', '')->assertSet('data.blood_pressure', '')
        ->assertSee('First visit')->set('data.remarks', 'Second visit')->call('saveVisit')->assertHasNoErrors();
    expect($patient->prenatalRecords()->count())->toBe(2)->and($record->fresh()->form_data['remarks'])->toBe('First visit')
        ->and($next->viewData('previousRecords')->count())->toBe(1)->and($patient->vaccineRecords()->count())->toBe(0)
        ->and($patient->medicalRecords()->count())->toBe(0);
});

it('saves multiple vaccine doses and visits in the existing vaccination history without overwriting earlier doses', function () {
    $staff = User::factory()->create();
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $patient = PatientInformation::factory()->create(['birthdate' => now()->subMonths(6)->toDateString()]);
    $legacy = ImmunizationDose::factory()->create(['patient_id' => $patient->patient_id, 'vaccine_name' => 'BCG']);
    foreach ([1, 2] as $doseNumber) {
        $this->actingAs($staff);
        $queue = app(QueueWorkflow::class)->addPatient($patient->patient_id, 'Vaccine');
        app(QueueWorkflow::class)->transition($queue->queue_id, 'Waiting', 'Called');
        app(QueueWorkflow::class)->transition($queue->queue_id, 'Called', 'Vital Signs');
        app(QueueWorkflow::class)->saveVitalSigns($queue->queue_id, $queue->patient_id, fn (Queue $visit): VitalSign => VitalSign::create(['queue_id' => $visit->queue_id, 'patient_id' => $visit->patient_id, 'recorded_by' => auth()->id(), 'recorded_at' => now()]));
        $component = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => 'Vaccine'])
            ->call('openVisit', $queue->queue_id)->assertSet('data.immunizations', [])
            ->assertSeeHtml('id="service-data-delivery_time" type="text"')
            ->set('data.delivery_time', 'Around 8 AM (estimated)')
            ->set('data.mother_name', 'Maria Example')->set('data.feeding_type', ['BF', 'MF'])
            ->set('data.newborn_screening', 'Y')->set('data.nutritional_status', 'Normal')
            ->call('addRow', 'immunizations')->set('data.immunizations.0.antigen', 'OPV')
            ->set('data.immunizations.0.dose', (string) $doseNumber)->set('data.immunizations.0.date', now('Asia/Manila')->toDateString())
            ->call('addRow', 'immunizations')->set('data.immunizations.1.antigen', 'PentaHib')
            ->set('data.immunizations.1.dose', (string) $doseNumber)->set('data.immunizations.1.date', now('Asia/Manila')->toDateString())
            ->call('saveVisit')->assertHasNoErrors()->assertSee('Vaccination history')
            ->assertDispatched('service-visit-saved');
        expect($queue->fresh()->vaccineRecord->doses()->count())->toBe(2)->and($queue->fresh()->status)->toBe('Completed')
            ->and($queue->fresh()->vaccineRecord->form_data['delivery_time'])->toBe('Around 8 AM (estimated)');
    }
    expect($patient->vaccineRecords()->count())->toBe(2)->and($patient->immunizationDoses()->count())->toBe(5)
        ->and($patient->immunizationDoses()->where('vaccine_name', 'OPV')->pluck('dose')->all())->toBe(['1', '2'])
        ->and($legacy->fresh()->status)->toBe('Pending')->and($legacy->fresh()->vaccine_record_id)->toBeNull()
        ->and($component->viewData('previousRecords')->count())->toBe(1);
});

it('allows only the owning clinician to resume or save a current visit', function (string $service) {
    $owner = User::factory()->create(['role' => 'Doctor']);
    $queue = Queue::factory()->create(['service' => $service, 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    $this->actingAs($owner);
    app(PatientServiceVisits::class)->open($queue->queue_id, $service);
    $other = User::factory()->create(['role' => 'Doctor']);
    Livewire::actingAs($other)->test(PatientServiceQueue::class, ['service' => $service])
        ->call('openVisit', $queue->queue_id)->assertHasErrors('queue')->assertSet('queueId', null);
    expect(fn () => app(PatientServiceVisits::class)->save($queue->queue_id, $queue->patient_id, $service, PatientServiceForms::emptyData($service)))
        ->toThrow(ValidationException::class);
    $component = Livewire::actingAs($owner)->test(PatientServiceQueue::class, ['service' => $service])
        ->call('openVisit', $queue->queue_id)->assertHasNoErrors()->call('closeVisit')->call('openVisit', $queue->queue_id)->assertHasNoErrors();
    expect($queue->fresh()->consulting_doctor_id)->toBe($owner->user_id);
})->with(['Pre-Natal', 'Vaccine']);

it('denies clinical commands after the account is deactivated or changed to staff', function (string $role, bool $active) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $queue = Queue::factory()->create(['service' => 'Vaccine', 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    $component = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => 'Vaccine'])->call('openVisit', $queue->queue_id);
    $doctor->forceFill(['role' => $role, 'is_active' => $active])->save();
    $this->actingAs($doctor->fresh());
    $component->call('saveVisit')->assertForbidden();
    expect(VaccineRecord::count())->toBe(0)->and($queue->fresh()->status)->toBe('In Consultation');
})->with([['Local Health Unit Staff', true], ['Doctor', false]]);

it('rejects visits from another service and mismatched patient ids', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $queue = Queue::factory()->create(['service' => 'Vaccine', 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    $this->get(route('pre-natal.index', ['queue' => $queue->queue_id]))->assertNotFound();
    app(PatientServiceVisits::class)->open($queue->queue_id, 'Vaccine');
    expect(fn () => app(PatientServiceVisits::class)->save($queue->queue_id, PatientInformation::factory()->create()->patient_id, 'Vaccine', PatientServiceForms::emptyData('Vaccine')))
        ->toThrow(ValidationException::class);
    expect(VaccineRecord::count())->toBe(0);
});

it('rejects waiting stale cancelled and already completed visits', function (string $status, bool $yesterday) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $this->actingAs($doctor);
    $queue = Queue::factory()->create(['service' => 'Pre-Natal', 'status' => $status, 'consulting_doctor_id' => $doctor->user_id]);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    if ($yesterday) {
        $date = now('Asia/Manila')->subDay()->toDateString();
        DB::table('queue_days')->insertOrIgnore(['queue_date' => $date, 'last_number' => 0]);
        $queue->update(['queue_date' => $date]);
    }
    expect(fn () => app(PatientServiceVisits::class)->save($queue->queue_id, $queue->patient_id, 'Pre-Natal', PatientServiceForms::emptyData('Pre-Natal')))
        ->toThrow(ValidationException::class);
    expect(PrenatalRecord::count())->toBe(0)->and($queue->fresh()->status)->toBe($status);
})->with([['Waiting', false], ['Cancelled', false], ['Completed', false], ['In Consultation', true]]);

it('does not announce a service record save when the database operation fails', function (string $service) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $queue = Queue::factory()->create(['service' => $service, 'status' => 'Ready for Consultation']);
    VitalSignFactory::new()->create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => $doctor->user_id]);
    $form = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => $service])
        ->call('openVisit', $queue->queue_id)->assertHasNoErrors();
    $this->partialMock(PatientServiceVisits::class, function ($mock): void {
        $mock->shouldReceive('save')->once()->andThrow(new QueryException('sqlite', 'insert', [], new RuntimeException('Simulated service save failure')));
    });

    $form->call('saveVisit')->assertHasErrors('queue')->assertSet('readOnly', false)
        ->assertNotDispatched('service-visit-saved');
    expect($queue->fresh()->status)->toBe('In Consultation')
        ->and(PrenatalRecord::count())->toBe(0)->and(VaccineRecord::count())->toBe(0);
})->with(['Pre-Natal', 'Vaccine']);

it('requires a service record before direct completion', function (string $service) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $this->actingAs($doctor);
    $queue = Queue::factory()->create(['service' => $service, 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    app(PatientServiceVisits::class)->open($queue->queue_id, $service);
    expect(fn () => app(QueueWorkflow::class)->transition($queue->queue_id, 'In Consultation', 'Completed'))->toThrow(ValidationException::class);
    expect($queue->fresh()->status)->toBe('In Consultation');
})->with(['Pre-Natal', 'Vaccine']);

it('validates dose information and form choices without completing or saving the visit', function (string $field, mixed $value, string $error) {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $queue = Queue::factory()->create(['service' => 'Vaccine', 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    $component = Livewire::test(PatientServiceQueue::class, ['service' => 'Vaccine'])->call('openVisit', $queue->queue_id)
        ->call('addRow', 'immunizations')->set('data.immunizations.0.antigen', 'OPV')->set('data.immunizations.0.dose', '1')
        ->set('data.immunizations.0.date', now('Asia/Manila')->toDateString())
        ->set($field, $value)->call('saveVisit')->assertHasErrors($error)
        ->assertNotDispatched('service-visit-saved');
    expect(VaccineRecord::count())->toBe(0)->and(ImmunizationDose::count())->toBe(0)->and($queue->fresh()->status)->toBe('In Consultation');
})->with([
    ['data.immunizations.0.antigen', 'Invented antigen', 'data.immunizations.0.antigen'],
    ['data.immunizations.0.dose', '', 'data.immunizations.0.dose'],
    ['data.immunizations.0.date', '1900-01-01', 'data.immunizations.0.date'],
    ['data.immunizations.0.date', '2999-01-01', 'data.immunizations.0.date'],
    ['data.nutritional_status', 'Unknown', 'data.nutritional_status'],
    ['data.weight', -5, 'data.weight'],
    ['data.feeding_type', ['Unknown'], 'data.feeding_type.0'],
    ['data.unsupported_clinical_field', 'Injected', 'data'],
]);

it('rejects duplicate antigen and dose rows within one visit', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $queue = Queue::factory()->create(['service' => 'Vaccine', 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    $row = ['antigen' => 'OPV', 'dose' => '1', 'date' => now('Asia/Manila')->toDateString()];
    Livewire::test(PatientServiceQueue::class, ['service' => 'Vaccine'])->call('openVisit', $queue->queue_id)
        ->set('data.immunizations', [$row, $row])->call('saveVisit')->assertHasErrors('data.immunizations.1.dose');
    expect(VaccineRecord::count())->toBe(0);
});

it('rolls back clinical records doses and audit entries when queue completion fails', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $queue = Queue::factory()->create(['service' => 'Vaccine', 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    $visits = app(PatientServiceVisits::class);
    $visits->open($queue->queue_id, 'Vaccine');
    $data = PatientServiceForms::emptyData('Vaccine');
    $data['immunizations'] = [['antigen' => 'OPV', 'dose' => '1', 'date' => now('Asia/Manila')->toDateString()]];
    $workflow = Mockery::mock(QueueWorkflow::class);
    $workflow->shouldReceive('transition')->once()->with($queue->queue_id, 'In Consultation', 'Completed')->andThrow(new RuntimeException('Simulated completion failure'));
    $this->app->instance(QueueWorkflow::class, $workflow);
    expect(fn () => $visits->save($queue->queue_id, $queue->patient_id, 'Vaccine', $data))->toThrow(RuntimeException::class);
    expect(VaccineRecord::count())->toBe(0)->and(ImmunizationDose::count())->toBe(0)
        ->and(DB::table('clinical_record_audits')->where('queue_id', $queue->queue_id)->count())->toBe(0)
        ->and($queue->fresh()->status)->toBe('In Consultation');
});

it('opens saved history read only with the original patient snapshot and protects it from repeated saves', function (string $service) {
    $recordClass = PatientServiceVisits::recordClass($service);
    $record = $recordClass::factory()->create();
    $originalName = $record->patient_snapshot['name'];
    $record->patient->update(['first_name' => 'ChangedName']);
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $component = Livewire::test(PatientServiceQueue::class, ['service' => $service])->set('showHistory', true)
        ->call('openVisit', $record->queue_id)->assertSet('readOnly', true)->assertSet('snapshot.name', $originalName)
        ->call('saveVisit')->assertHasErrors('queue');
    expect($recordClass::count())->toBe(1)->and($record->fresh()->patient_snapshot['name'])->toBe($originalName);
})->with(['Pre-Natal', 'Vaccine']);

it('routes the service workspace directly to a called queue and removes completion from active displays', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $queue = Queue::factory()->create(['service' => 'Vaccine', 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    $this->actingAs($doctor)->get(route('vaccine.index', ['queue' => $queue->queue_id]))->assertOk()->assertSee('EPI-ITR Form');
    $component = Livewire::test(PatientServiceQueue::class, ['service' => 'Vaccine'])->call('openVisit', $queue->queue_id)->call('saveVisit')->assertHasNoErrors();
    expect($component->viewData('queues')->total())->toBe(0);
    $component->call('closeVisit')->set('showHistory', true);
    expect($component->viewData('queues')->total())->toBe(1);
    Livewire::actingAs(User::factory()->create())->test(QueueDisplay::class)
        ->assertViewHas('stages', fn (array $stages): bool => $stages['vaccine']['waiting'] === [] && $stages['vaccine']['serving'] === []);
});

it('distinguishes general consultations from other clinical services in dashboard counts', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    Queue::factory()->create(['service' => 'Pre-Natal', 'status' => 'In Consultation']);
    Queue::factory()->create(['service' => 'Vaccine', 'status' => 'In Consultation']);
    Queue::factory()->create(['service' => Queue::CONSULTATION_SERVICE, 'status' => 'In Consultation']);
    $statistics = Livewire::test(QueueDashboard::class)->viewData('statistics');
    expect($statistics['Patients In Consultation'])->toBe(1)->and($statistics['Patients In Service'])->toBe(2);
});

it('saves new vaccine visits without the removed maternal fields while preserving older records', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $legacyData = array_replace(PatientServiceForms::emptyData('Vaccine'), [
        'gravida' => 2, 'para' => 1, 'vitamin_a' => 'Recorded previously',
        'tt1' => '2025-01-01', 'tt2' => '', 'tt3' => '', 'tt4' => '', 'tt5' => '',
    ]);
    $previous = VaccineRecord::factory()->create(['form_data' => $legacyData]);
    $queue = Queue::factory()->create(['patient_id' => $previous->patient_id, 'service' => 'Vaccine', 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => auth()->id() ?? User::factory()->create()->user_id, 'recorded_at' => now()]);
    $component = Livewire::test(PatientServiceQueue::class, ['service' => 'Vaccine'])->call('openVisit', $queue->queue_id);
    foreach (['gravida', 'para', 'vitamin_a', 'tt1', 'tt2', 'tt3', 'tt4', 'tt5'] as $field) {
        $component->assertDontSee('wire:model="data.'.$field.'"', false);
        expect(array_key_exists($field, $component->get('data')))->toBeFalse();
    }
    $component->call('saveVisit')->assertHasNoErrors();
    expect($previous->fresh()->form_data)->toBe($legacyData)
        ->and($queue->vaccineRecord->form_data)->not->toHaveKey('gravida');
});

it('loads family numbers from the selected patient and clears them when switching to a patient without a household', function (string $service) {
    $familyNumberField = $service === 'Pre-Natal' ? 'fn' : 'family_number';
    $recordClass = PatientServiceVisits::recordClass($service);
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $firstHousehold = Household::factory()->create();
    $secondHousehold = Household::factory()->create();
    $patients = [
        PatientInformation::factory()->create(['household_id' => $firstHousehold->getKey()]),
        PatientInformation::factory()->create(['household_id' => $secondHousehold->getKey()]),
        PatientInformation::factory()->create(['household_id' => null]),
    ];
    $component = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => $service]);
    foreach ($patients as $patient) {
        $queue = Queue::factory()->create(['patient_id' => $patient->getKey(), 'service' => $service, 'status' => 'Ready for Consultation']);
        VitalSignFactory::new()->create(['queue_id' => $queue->getKey(), 'patient_id' => $patient->getKey()]);
        $previousQueue = Queue::factory()->create(['patient_id' => $patient->getKey(), 'service' => $service, 'status' => 'Completed']);
        $recordClass::factory()->create(['queue_id' => $previousQueue->getKey(), 'form_data' => array_replace(PatientServiceForms::emptyData($service), [$familyNumberField => 'Stale carried-forward number'])]);
        $component->set('search', (string) $patient->getKey())->call('openVisit', $queue->getKey())->assertHasNoErrors()
            ->assertSet('patientId', $patient->getKey())->assertSet('data.'.$familyNumberField, $patient->household?->family_number ?? '');
        $document = new DOMDocument;
        @$document->loadHTML($component->html());
        expect($document->getElementById('service-data-'.$familyNumberField)->hasAttribute('readonly'))->toBeTrue()
            ->and($document->getElementById($service === 'Pre-Natal' ? 'service-data-lmp' : 'service-data-epi_number')->hasAttribute('readonly'))->toBeFalse();
        $component->call('closeVisit')->assertSet('data', []);
    }
})->with(['Pre-Natal', 'Vaccine']);

it('saves the household family number for service visits despite tampered form input without modifying patient registration', function (bool $hasHousehold, string $service) {
    $familyNumberField = $service === 'Pre-Natal' ? 'fn' : 'family_number';
    $clinicalField = $service === 'Pre-Natal' ? 'remarks' : 'mother_name';
    $recordClass = PatientServiceVisits::recordClass($service);
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $household = $hasHousehold ? Household::factory()->create() : null;
    $patient = PatientInformation::factory()->create(['household_id' => $household?->getKey()]);
    $patientBefore = $patient->fresh()->getAttributes();
    $householdBefore = $household?->fresh()->getAttributes();
    $queue = Queue::factory()->create(['patient_id' => $patient->getKey(), 'service' => $service, 'status' => 'Ready for Consultation']);
    VitalSignFactory::new()->create(['queue_id' => $queue->getKey(), 'patient_id' => $patient->getKey()]);
    $component = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => $service])
        ->call('openVisit', $queue->getKey())->set('data.'.$familyNumberField, 'Forged family number')->set('data.'.$clinicalField, 'Routine visit')
        ->call('saveVisit')->assertHasNoErrors()->assertSet('data.'.$familyNumberField, $household?->family_number ?? '');
    $record = $recordClass::where('patient_id', $patient->getKey())->sole();
    expect($record->form_data[$familyNumberField])->toBe($household?->family_number ?? '')
        ->and($record->form_data[$clinicalField])->toBe('Routine visit')->and($record->patient_id)->toBe($patient->getKey())
        ->and($patient->fresh()->getAttributes())->toBe($patientBefore)->and($household?->fresh()->getAttributes())->toBe($householdBefore)
        ->and(Household::count())->toBe($hasHousehold ? 1 : 0);
    $component->call('closeVisit')->call('openVisit', $queue->getKey())->assertSet('readOnly', true)
        ->assertSet('data.'.$familyNumberField, $household?->family_number ?? '');
})->with([true, false])->with(['Pre-Natal', 'Vaccine']);

it('displays the patients household family number when reopening older service forms without rewriting historical records', function (string $savedFamilyNumber, string $service) {
    $familyNumberField = $service === 'Pre-Natal' ? 'fn' : 'family_number';
    $recordClass = PatientServiceVisits::recordClass($service);
    $record = $recordClass::factory()->create(['form_data' => array_replace(PatientServiceForms::emptyData($service), [$familyNumberField => $savedFamilyNumber])]);
    $household = Household::factory()->create();
    $record->patient->update(['household_id' => $household->getKey()]);
    $before = $record->fresh()->getAttributes();
    Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))->test(PatientServiceQueue::class, ['service' => $service])
        ->set('showHistory', true)->call('openVisit', $record->queue_id)->assertSet('readOnly', true)->assertSet('data.'.$familyNumberField, $household->family_number);
    expect($record->fresh()->getAttributes())->toBe($before);
})->with(['', 'Older family number'])->with(['Pre-Natal', 'Vaccine']);

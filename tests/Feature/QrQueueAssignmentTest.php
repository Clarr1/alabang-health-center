<?php

use App\Livewire\PatientServiceQueue;
use App\Livewire\QueueManagement;
use App\Livewire\VitalSignsForm;
use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Services\PatientCard;
use App\Services\QueueWorkflow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

it('selects scanned patients and assigns only after staff choose a service and confirm', function (string $service) {
    $patient = PatientInformation::factory()->create(['household_id' => Household::factory()]);
    $component = Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->set('selectedService', $service)
        ->call('scanQr', app(PatientCard::class)->qrPayload($patient))
        ->assertHasNoErrors()->assertSet('scanState', 'Patient Identified')
        ->assertSet('selectedService', '')->assertSet('selectedPatientId', $patient->patient_id)->assertRedirect();
    $destination = $component->effects['redirect'];
    expect($destination)->toContain('#queue-patient-assignment');
    $this->get($destination)->assertOk()->assertSee('Selected through QR scanning')
        ->assertSee($patient->household->family_number)->assertSee($patient->first_name)->assertSee('Choose a service');
    expect(Queue::count())->toBe(0)->and(DB::table('queue_days')->count())->toBe(0);
    $component->set('selectedService', $service)->call('addPatient')->assertHasNoErrors()
        ->assertDispatched('patient-added-to-queue', queueNumber: '001', service: Queue::serviceLabel($service))
        ->assertSee('Assigned queue number: 001');
    $queue = $patient->queues()->sole();
    expect($component->get('queues')->modelKeys())->toContain($queue->queue_id);
    $vitals = Livewire::test(VitalSignsForm::class);
    expect($vitals->get('vitalSignsQueue')->modelKeys())->toContain($queue->queue_id);
    $vitals->call('selectQueue', $queue->queue_id, 'Waiting')
        ->set('blood_pressure', '120/80')->set('height', 160)->set('weight', 55)
        ->call('saveVitalSigns')->assertHasNoErrors();
    expect($queue->fresh()->status)->toBe('Ready for Consultation')
        ->and($queue->fresh()->service)->toBe($service);
    if ($service !== Queue::CONSULTATION_SERVICE) {
        $serviceQueue = Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))
            ->test(PatientServiceQueue::class, ['service' => $service]);
        expect($serviceQueue->viewData('queues')->modelKeys())->toContain($queue->queue_id);
    }
})->with(Queue::SERVICES);

it('reports the existing active visit on repeated scans even for a different selected service', function () {
    $patient = PatientInformation::factory()->create();
    $payload = app(PatientCard::class)->qrPayload($patient);
    $component = Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->call('scanQr', $payload)->set('selectedService', 'Vaccine')->call('addPatient')->assertHasNoErrors();
    $queue = $patient->queues()->sole();
    $queue->update(['status' => 'Called']);
    foreach (range(1, 3) as $attempt) {
        $component->set('selectedService', 'Pre-Natal')->call('scanQr', $payload)
            ->assertSet('scanState', 'Patient Identified')->assertHasNoErrors()->assertRedirect();
        $this->get($component->effects['redirect'])->assertOk()
            ->assertSee('Patient Already Queued')->assertSee('Queue number: 001')->assertSee('Assigned service: Vaccine')
            ->assertSee('Called for Vital Signs');
        $component->set('selectedService', 'Pre-Natal')->call('addPatient')->assertHasErrors('queue')
            ->assertNotDispatched('patient-added-to-queue');
    }
    expect(Queue::count())->toBe(1)->and(DB::table('queue_days')->value('last_number'))->toBe(1);
});

it('rejects unsigned malformed unknown and altered QR codes without retaining a previous selection', function (string $type) {
    $patient = PatientInformation::factory()->create();
    $other = PatientInformation::factory()->create();
    $card = app(PatientCard::class);
    $payload = match ($type) {
        'unsigned' => (string) $patient->patient_id,
        'malformed' => 'https://example.com/patient/'.$patient->patient_id,
        'oversized' => str_repeat('x', 1000),
        'altered' => str_replace('patient:'.$patient->patient_id.':', 'patient:'.$other->patient_id.':', $card->qrPayload($patient)),
        'unknown' => $card->qrPayload((new PatientInformation)->forceFill(['patient_id' => 999999])),
    };
    Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->call('selectPatient', $patient->patient_id)->call('scanQr', $payload)
        ->assertHasErrors('qr')->assertSet('scanState', 'Invalid QR Code')
        ->assertSet('selectedPatientId', null)->assertSet('scanPatientId', null)->assertNoRedirect();
    expect(Queue::count())->toBe(0)->and(PatientInformation::count())->toBe(2);
})->with(['unsigned', 'malformed', 'oversized', 'altered', 'unknown']);

it('identifies a patient before requiring a service and continues with the existing assignment action', function () {
    $patient = PatientInformation::factory()->create();
    Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->set('selectedService', '')->call('scanQr', app(PatientCard::class)->qrPayload($patient))
        ->assertHasNoErrors()->assertSet('scanState', 'Patient Identified')->assertRedirect()
        ->assertSet('selectedPatientId', $patient->patient_id)
        ->call('addPatient')->assertHasErrors('selectedService')
        ->set('selectedService', 'Pre-Natal')->call('addPatient')->assertHasNoErrors()
        ->assertSet('scanState', 'Successfully Assigned');
    expect($patient->queues()->sole()->service)->toBe('Pre-Natal');
});

it('rejects inactive patients before consuming a queue number', function () {
    $patient = PatientInformation::factory()->create(['status' => 'Inactive']);
    Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->call('scanQr', app(PatientCard::class)->qrPayload($patient))
        ->assertHasErrors('selectedPatientId')->assertSet('scanState', 'Patient Ineligible')->assertNoRedirect();
    expect(Queue::count())->toBe(0)->and(DB::table('queue_days')->count())->toBe(0);
});

it('accepts subsequent scans and advances the daily sequence only after confirmation', function () {
    $patients = PatientInformation::factory()->count(2)->create();
    $component = Livewire::actingAs(User::factory()->create())->test(QueueManagement::class);
    foreach ($patients as $patient) {
        $component->call('scanQr', app(PatientCard::class)->qrPayload($patient))->assertHasNoErrors()->assertRedirect();
        expect($patient->queues()->count())->toBe(0);
        $component->set('selectedService', 'Vaccine')->call('addPatient')->assertHasNoErrors();
    }
    expect(Queue::orderBy('queue_number')->pluck('queue_number')->all())->toBe([1, 2]);
    $component->assertSee('Queue number: 002')->assertSet('scanPatientId', $patients->last()->patient_id);
});

it('enforces assignment authorization again after the users access changes', function (array $changes) {
    $staff = User::factory()->create();
    $patient = PatientInformation::factory()->create();
    $component = Livewire::actingAs($staff)->test(QueueManagement::class);
    $staff->forceFill($changes)->save();
    Livewire::actingAs($staff->fresh());
    $component->call('scanQr', app(PatientCard::class)->qrPayload($patient))->assertForbidden();
    expect(Queue::count())->toBe(0);
})->with(['doctor' => [['role' => 'Doctor']], 'inactive staff' => [['is_active' => false]]]);

it('reports an assignment failure without saving a visit and permits a later retry', function () {
    $patient = PatientInformation::factory()->create();
    $payload = app(PatientCard::class)->qrPayload($patient);
    $this->partialMock(QueueWorkflow::class, function ($mock): void {
        $mock->shouldReceive('addPatient')->once()->andThrow(new QueryException('sqlite', 'insert into queues', [], new PDOException('Assignment failed')));
    });
    $component = Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->call('scanQr', $payload)->assertHasNoErrors()->assertRedirect()
        ->set('selectedService', 'Vaccine')->call('addPatient')->assertHasErrors('queue')->assertSet('scanState', 'Assignment Failed')
        ->assertNotDispatched('patient-added-to-queue');
    expect(Queue::count())->toBe(0);
    app()->forgetInstance(QueueWorkflow::class);
    $component->call('addPatient')->assertHasNoErrors()->assertSet('scanState', 'Successfully Assigned')
        ->assertDispatched('patient-added-to-queue', queueNumber: '001', service: 'Vaccine');
    expect(Queue::sole()->queue_number)->toBe(1);
});

it('uses the next number for a new encounter after a terminal visit', function (string $status) {
    $patient = PatientInformation::factory()->create();
    Queue::factory()->create(['patient_id' => $patient->patient_id, 'queue_number' => 7, 'status' => $status]);
    Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->call('scanQr', app(PatientCard::class)->qrPayload($patient))
        ->assertHasNoErrors()->assertRedirect()
        ->set('selectedService', 'Vaccine')->call('addPatient')->assertHasNoErrors()->assertSee('Queue number: 008');
    expect($patient->queues()->count())->toBe(2);
})->with(Queue::TERMINAL_STATUSES);

it('rejects altered expired unsigned and other staff QR assignment links', function (string $scenario) {
    $staff = User::factory()->create();
    $patient = PatientInformation::factory()->create();
    $other = PatientInformation::factory()->create();
    $url = URL::temporarySignedRoute('queues.index', $scenario === 'expired' ? now()->subMinute() : now()->addMinutes(5), [
        'patient' => $patient->patient_id, 'source' => 'qr', 'staff' => $staff->user_id,
    ]);
    $url = match ($scenario) {
        'altered' => str_replace('patient='.$patient->patient_id, 'patient='.$other->patient_id, $url),
        'unsigned' => route('queues.index', ['patient' => $patient->patient_id, 'source' => 'qr', 'staff' => $staff->user_id]),
        default => $url,
    };
    $this->actingAs($scenario === 'other staff' ? User::factory()->create() : $staff)->get($url)->assertForbidden();
    expect(Queue::count())->toBe(0)->and(DB::table('queue_days')->count())->toBe(0);
})->with(['altered', 'expired', 'unsigned', 'other staff']);

it('rechecks patient eligibility when following the verified QR handoff', function () {
    $patient = PatientInformation::factory()->create();
    $scanner = Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->call('scanQr', app(PatientCard::class)->qrPayload($patient));
    $patient->update(['status' => 'Inactive']);
    $this->get($scanner->effects['redirect'])->assertStatus(422);
    expect(Queue::count())->toBe(0);
});

it('allows staff to replace a scanned selection using the existing manual workflow', function () {
    $patient = PatientInformation::factory()->create();
    $replacement = PatientInformation::factory()->create();
    $component = Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->call('scanQr', app(PatientCard::class)->qrPayload($patient))->assertRedirect()
        ->call('selectPatient', $replacement->patient_id)->assertSet('scanPatientId', null)
        ->set('selectedService', 'Pre-Natal')->call('addPatient')->assertHasNoErrors();
    expect(Queue::sole()->patient_id)->toBe($replacement->patient_id)->and($patient->queues()->count())->toBe(0);
});

it('requires service selection and explicit confirmation on the signed assignment destination', function () {
    $patient = PatientInformation::factory()->create();
    $scanner = Livewire::actingAs(User::factory()->create())->test(QueueManagement::class)
        ->call('scanQr', app(PatientCard::class)->qrPayload($patient));
    $response = $this->get($scanner->effects['redirect'])->assertOk();
    preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $matches);
    $snapshot = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
    $state = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect($state['data']['selectedPatientId'])->toBe($patient->patient_id)
        ->and($state['data']['scanPatientId'])->toBe($patient->patient_id)
        ->and($state['data']['selectedService'])->toBe('');

    $confirmation = $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
        'snapshot' => $snapshot, 'updates' => [],
        'calls' => [['path' => '', 'method' => 'addPatient', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect(Queue::count())->toBe(0)->and(DB::table('queue_days')->count())->toBe(0);
    $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
        'snapshot' => $confirmation->json('components.0.snapshot'),
        'updates' => ['selectedService' => 'Vaccine'],
        'calls' => [['path' => '', 'method' => 'addPatient', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect(Queue::sole()->patient_id)->toBe($patient->patient_id)
        ->and(Queue::sole()->service)->toBe('Vaccine')->and(Queue::sole()->queue_number)->toBe(1);
});

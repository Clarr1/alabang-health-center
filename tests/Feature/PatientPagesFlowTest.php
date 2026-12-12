<?php

use App\Livewire\PatientInformationForm;
use App\Livewire\VitalSignsForm;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Services\QueueWorkflow;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

it('saves patient information on one page and vital signs on the next page', function () {
    $user = User::factory()->create();

    $form = Livewire::actingAs($user)
        ->test(PatientInformationForm::class)
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
        ->set('first_name', 'Anna')
        ->set('middle_name', 'Marie')
        ->set('last_name', 'Dela Cruz')
        ->set('birthdate', '1995-02-14')
        ->set('sex', 'Female')
        ->set('address', 'Sample Street 101')
        ->set('contact_number', '09170001111')
        ->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Dela Cruz')
        ->set('registration_date', '2026-09-23')
        ->call('savePatient')
        ->assertHasNoErrors()
        ->assertNoRedirect()
        ->assertDispatched('patient-information-saved', fn (string $event, array $parameters): bool => $parameters === [])
        ->assertSet('patient', null)
        ->assertSet('first_name', '')
        ->assertSet('middle_name', '')
        ->assertSet('last_name', '')
        ->assertSet('birthdate', '')
        ->assertSet('age', '')
        ->assertSet('sex', 'Male')
        ->assertSet('address', '')
        ->assertSet('contact_number', '')
        ->assertSet('emergency_contact_first_name', '')->assertSet('emergency_contact_last_name', '')
        ->assertSet('registration_date', now('Asia/Manila')->toDateString())
        ->assertSee('Patient registered successfully.')
        ->assertDontSee('wire:model="status"', false)
        ->assertDontSee('Livewire.navigate', false);

    $patient = PatientInformation::sole();
    expect($patient->first_name)->toBe('Anna')
        ->and($patient->middle_name)->toBe('Marie')
        ->and($patient->last_name)->toBe('Dela Cruz')
        ->and($patient->sex)->toBe('Female')
        ->and($patient->address)->toBe('Sample Street 101')
        ->and($patient->status)->toBe('Active');
    $form->assertSet('registeredPatientId', $patient->patient_id)
        ->assertSee('Printable healthcare ID')
        ->assertSee(route('patients.card.show', $patient))
        ->assertSee(route('patients.card.download', $patient))
        ->assertSee(route('patients.edit', $patient))
        ->assertSee('No queue number has been assigned.')
        ->call('savePatient')->assertHasNoErrors()
        ->assertNotDispatched('patient-information-saved')
        ->refresh()->assertNotDispatched('patient-information-saved');
    Livewire::actingAs($user)->test(PatientInformationForm::class)
        ->assertSet('registeredPatientId', null)
        ->assertNotDispatched('patient-information-saved');
    expect(PatientInformation::count())->toBe(1);
    expect(Queue::count())->toBe(0);
    $queue = app(QueueWorkflow::class)->addPatient($patient->patient_id);
    app(QueueWorkflow::class)->transition($queue->queue_id, 'Waiting', 'Called');
    app(QueueWorkflow::class)->transition($queue->queue_id, 'Called', 'Vital Signs');

    Livewire::actingAs($user)
        ->test(VitalSignsForm::class, ['patient_id' => $patient->patient_id])
        ->set('blood_pressure', '120/80')
        ->set('temperature', 36.5)
        ->set('pulse_rate', 72)
        ->set('respiratory_rate', 18)
        ->set('height', 160)
        ->set('weight', 55)
        ->call('saveVitalSigns')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('vital_signs', [
        'patient_id' => $patient->patient_id,
        'blood_pressure' => '120/80',
        'recorded_by' => $user->user_id,
    ]);
});

it('searches for a patient and associates vital signs with the selected patient', function () {
    $user = User::factory()->create();
    $patient = PatientInformation::create([
        'first_name' => 'Maria',
        'middle_name' => 'Elena',
        'last_name' => 'Santos',
        'birthdate' => '1998-05-10',
        'age' => 28,
        'sex' => 'Female',
        'address' => 'Sample Address 123',
        'contact_number' => '09171234567',
        'registration_date' => '2026-09-23',
        'status' => 'Active',
    ]);

    Livewire::actingAs($user)
        ->test(VitalSignsForm::class)
        ->set('patientSearch', 'Santos')
        ->assertSee('Maria')
        ->call('selectPatient', $patient->patient_id)
        ->assertSet('patient_id', $patient->patient_id)
        ->set('blood_pressure', '120/80')
        ->call('saveVitalSigns')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('vital_signs', [
        'patient_id' => $patient->patient_id,
        'blood_pressure' => '120/80',
        'recorded_by' => $user->user_id,
    ]);
});

it('preserves patient details when registration validation fails', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(PatientInformationForm::class)
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
        ->set('first_name', 'Anna')
        ->set('sex', 'Female')
        ->set('contact_number', '09170001111')
        ->call('savePatient')
        ->assertHasErrors(['last_name', 'birthdate', 'address'])
        ->assertNoRedirect()
        ->assertNotDispatched('patient-information-saved')
        ->assertSet('first_name', 'Anna')
        ->assertSet('sex', 'Female')
        ->assertSet('contact_number', '09170001111');

    expect(PatientInformation::count())->toBe(0);
});

it('calculates patient age from birthdate using the Manila day', function (string $birthdate, int|string $expectedAge) {
    $this->travelTo(new DateTimeImmutable('2026-10-28 16:15:00 UTC'));

    Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
        ->set('birthdate', $birthdate)->assertSet('age', $expectedAge);
})->with([
    'birthday today in Manila' => ['2000-10-29', 26],
    'birthday tomorrow' => ['2000-10-30', 25],
    'newborn' => ['2026-10-29', 0],
    'invalid date' => ['not-a-date', ''],
    'future date' => ['2026-10-30', ''],
]);

it('validates and reviews registration details without creating a patient until submitted', function () {
    $form = Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
        ->call('reviewDetails')->assertHasErrors(['first_name', 'last_name', 'birthdate', 'address'])
        ->assertSet('showReview', false)
        ->set('first_name', 'ReviewAnna')->set('last_name', 'ReviewSantos')->set('birthdate', '1995-02-14')
        ->set('address', 'Alabang, Muntinlupa City')->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos')
        ->set('contact_number', '09170001111')
        ->call('reviewDetails')->assertHasNoErrors()->assertSet('showReview', true)
        ->assertSee('Review patient details')->assertSee('ReviewAnna')->assertSee('Jose')->assertSee('Santos');

    expect(PatientInformation::count())->toBe(0);
    $form->call('returnToDetails')->assertSet('showReview', false)->assertSet('first_name', 'ReviewAnna')
        ->call('reviewDetails')->set('address', 'Updated Alabang address')->assertSet('showReview', false)
        ->call('reviewDetails')->call('savePatient')->assertHasNoErrors()->assertSet('showReview', false);
    expect(PatientInformation::count())->toBe(1)->and(Queue::count())->toBe(0);
});

it('checks existing patients on continue and waits for acknowledgment before advancing', function () {
    $existing = PatientInformation::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'birthdate' => '1992-05-14']);
    PatientInformation::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'birthdate' => '1993-05-14']);
    $form = Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
        ->set('first_name', ' maria ')->set('last_name', 'SANTOS')->set('birthdate', '1992-05-14')
        ->set('address', 'Alabang')->set('contact_number', '09171234567')
        ->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos')
        ->assertDontSee('Possible existing patient records')->assertDontSee('Duplicate check')
        ->assertSet('duplicatePatientIds', null)
        ->call('continueRegistration')->assertHasNoErrors()->assertSet('registrationStep', 1)
        ->assertDispatched('duplicate-patients-found')
        ->assertSee(route('patients.edit', $existing))
        ->assertDontSee('registration-duplicate-check');

    expect($form->get('duplicatePatients')->modelKeys())->toBe([$existing->patient_id]);
    $form->refresh()->assertSet('registrationStep', 1)->assertNotDispatched('duplicate-patients-found')
        ->call('submitRegistration')->assertHasNoErrors()->assertSet('registrationStep', 1)
        ->assertDispatched('duplicate-patients-found')
        ->call('continueRegistration', true)->assertHasNoErrors()->assertSet('registrationStep', 2);
    expect(PatientInformation::count())->toBe(2);
});

it('clears a duplicate warning when matching details change and checks again on continue', function (string $field, string $value) {
    PatientInformation::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'birthdate' => '1992-05-14']);

    Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->set('first_name', 'Maria')->set('last_name', 'Santos')->set('birthdate', '1992-05-14')
        ->set('address', 'Alabang')->set('contact_number', '09171234567')
        ->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos')
        ->call('continueRegistration')->assertSet('registrationStep', 1)->assertDispatched('duplicate-patients-found')
        ->set($field, $value)->assertSet('duplicatePatientIds', null)->assertDontSee('Possible existing patient records')
        ->assertDontSee('Continue anyway')
        ->call('continueRegistration')->assertHasNoErrors()->assertSet('registrationStep', 2)
        ->assertSet('duplicatePatientIds', [])
        ->call('resetForm')->assertSet('duplicatePatientIds', null);

    expect(PatientInformation::count())->toBe(1);
})->with([
    'first name' => ['first_name', 'Ana'],
    'last name' => ['last_name', 'Reyes'],
    'birthdate' => ['birthdate', '1994-05-14'],
]);

it('validates personal information before checking duplicates on continue', function () {
    Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->call('continueRegistration')->assertHasErrors(['first_name', 'last_name', 'birthdate'])
        ->assertSet('registrationStep', 1)->assertSet('duplicatePatientIds', null)
        ->assertDontSee('Duplicate check: no matching record found');
});

it('asks again if a new matching patient appears before the duplicate modal is confirmed', function () {
    $details = ['first_name' => 'Maria', 'last_name' => 'Santos', 'birthdate' => '1992-05-14'];
    PatientInformation::factory()->create($details);
    $form = Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->set('first_name', 'Maria')->set('last_name', 'Santos')->set('birthdate', '1992-05-14')
        ->set('address', 'Alabang')->set('contact_number', '09171234567')
        ->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos')
        ->call('continueRegistration')->assertSet('registrationStep', 1);

    PatientInformation::factory()->create($details);
    $form->call('continueRegistration', true)->assertSet('registrationStep', 1)
        ->assertDispatched('duplicate-patients-found')
        ->call('continueRegistration', true)->assertSet('registrationStep', 2);
});

it('starts another registration only after explicitly leaving the generated ID screen', function () {
    $form = Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
        ->set('first_name', 'First')->set('last_name', 'Patient')->set('birthdate', '1995-02-14')
        ->set('contact_number', '09171234567')->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos')
        ->set('address', 'Alabang')->call('savePatient')->assertHasNoErrors();
    $firstPatientId = PatientInformation::sole()->patient_id;
    $form->assertSet('registeredPatientId', $firstPatientId)
        ->assertDontSee('wire:submit.prevent="savePatient"', false)
        ->call('resetForm')->assertSet('registeredPatientId', null)
        ->assertSee('Patient Registration')->assertDontSee('Printable healthcare ID')
        ->assertSet('first_name', '')->assertSet('showReview', false)
        ->call('savePatient')->assertHasErrors(['first_name', 'last_name', 'birthdate', 'address'])
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
        ->set('first_name', 'Second')->set('last_name', 'Patient')->set('birthdate', '2000-01-01')
        ->set('contact_number', '09171234567')->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos')
        ->set('address', 'Alabang')->call('savePatient')->assertHasNoErrors();
    expect(PatientInformation::count())->toBe(2)->and(Queue::count())->toBe(0);
    expect($form->get('registeredPatientId'))->not->toBe($firstPatientId);
});

it('prevents changing the registered patient ID from the client', function () {
    $form = Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData());
    expect(fn () => $form->set('registeredPatientId', 999))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('does not expose a generated ID or save a patient when registration is unauthorized', function () {
    Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))
        ->test(PatientInformationForm::class)
        ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())->call('savePatient')->assertForbidden();
    expect(PatientInformation::count())->toBe(0);
});

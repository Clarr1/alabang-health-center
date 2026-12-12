<?php

use App\Livewire\EditPatient;
use App\Livewire\PatientInformationForm;
use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\PatientProfile;
use App\Models\User;
use App\Services\PatientRegistrationSchema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function requiredHouseholdRegistration(): Testable
{
    return Livewire::actingAs(User::factory()->create())->test(PatientInformationForm::class)
        ->set('first_name', 'Maria')->set('last_name', 'Santos')->set('birthdate', '1995-02-14')
        ->set('address', 'Alabang, Muntinlupa City')->set('contact_number', '09171234567')
        ->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos');
}

it('requires a household and relationship before continuing reviewing or directly saving registration', function (string $action) {
    $form = requiredHouseholdRegistration();
    if ($action === 'continueRegistration') {
        $form->call('continueRegistration')->assertSet('registrationStep', 2);
    }
    $form->call($action)->assertHasErrors(['householdMode', 'householdRelationship'])->assertSet('showReview', false);
    expect(PatientInformation::count())->toBe(0)->and(Household::count())->toBe(0)->and(PatientProfile::count())->toBe(0);
})->with(['continueRegistration', 'reviewDetails', 'savePatient']);

it('renders the current registration step and preserves details when navigating back', function () {
    $form = requiredHouseholdRegistration()
        ->assertSeeHtml('id="patient-first_name"')
        ->assertDontSee('Household membership')
        ->assertDontSee('Non-Communicable Diseases (NCD)')
        ->call('continueRegistration')->assertHasNoErrors()->assertSet('registrationStep', 2)
        ->assertDontSeeHtml('id="patient-first_name"')->assertDontSee('Duplicate check')
        ->assertSee('Household membership')
        ->call('continueRegistration')->assertHasErrors(['householdMode', 'householdRelationship'])
        ->assertSet('registrationStep', 2)->assertSee('Household membership')
        ->assertDontSeeHtml('id="patient-first_name"')
        ->set('householdMode', 'new')->set('householdRelationship', 'Mother')
        ->set('householdData', registrationHouseholdData())
        ->call('continueRegistration')->assertHasNoErrors()->assertSet('registrationStep', 3)
        ->assertDontSee('Household membership')->assertDontSee('Non-Communicable Diseases (NCD)')
        ->call('continueRegistration')->assertHasNoErrors()->assertSet('registrationStep', 4)
        ->assertSee('Non-Communicable Diseases (NCD)')
        ->call('goToRegistrationStep', 1)->assertSeeHtml('id="patient-first_name"')
        ->assertSet('first_name', 'Maria')->assertSet('householdRelationship', 'Mother')
        ->assertDontSee('Non-Communicable Diseases (NCD)');

    $form->call('continueRegistration')->assertHasNoErrors()->assertSet('registrationStep', 2)
        ->assertSeeHtml('id="household-relationship"')
        ->call('continueRegistration')->call('continueRegistration')->call('continueRegistration')
        ->assertHasNoErrors()->assertSet('registrationStep', 5)->assertSet('showReview', true)
        ->assertSee('Review patient details')->assertSee('Household Information and Living Conditions')
        ->assertSee('Non-Communicable Diseases (NCD)');
});

it('requires each applicable household and living condition field', function (string $field) {
    requiredHouseholdRegistration()->set('householdMode', 'new')->set('householdRelationship', 'Mother')
        ->set('householdData', registrationHouseholdData([$field => '']))
        ->call('savePatient')->assertHasErrors('householdData.'.$field);
    expect(PatientInformation::count())->toBe(0)->and(Household::count())->toBe(0);
})->with(array_keys(array_filter(PatientRegistrationSchema::householdFields(), fn (array $field): bool => $field['when'] === null)));

it('requires other details only when the corresponding other option is selected', function (string $selection, string $detail) {
    $form = requiredHouseholdRegistration()->set('householdMode', 'new')->set('householdRelationship', 'Mother')
        ->set('householdData', registrationHouseholdData([$selection => 'Other']))
        ->call('savePatient')->assertHasErrors('householdData.'.$detail);
    $form->set('householdData.'.$detail, 'Documented other value')->call('savePatient')->assertHasNoErrors();
    expect(Household::sole()->getAttribute($detail))->toBe('Documented other value');
})->with([['water_source', 'water_source_other'], ['drinking_water', 'drinking_water_other'], ['income_source', 'income_source_other']]);

it('accepts completed required fields including zero values and discards hidden other details', function () {
    $form = requiredHouseholdRegistration()->set('householdMode', 'new')->set('householdRelationship', 'Mother')
        ->set('householdData', registrationHouseholdData(['water_source_other' => 'Hidden water detail', 'drinking_water_other' => 'Hidden drinking detail', 'income_source_other' => 'Hidden income detail']))
        ->call('continueRegistration')->assertSet('registrationStep', 2)->assertSee('Household Information and Living Conditions')
        ->call('continueRegistration')->assertHasNoErrors()->assertSet('registrationStep', 3)
        ->call('reviewDetails')->assertHasNoErrors()->call('savePatient')->assertHasNoErrors();
    $household = Household::sole();
    expect($household->water_source_other)->toBeNull()->and($household->drinking_water_other)->toBeNull()->and($household->income_source_other)->toBeNull()
        ->and((float) $household->average_income)->toBe(0.0)->and((float) $household->residency_years)->toBe(0.0)
        ->and(PatientInformation::sole()->household_id)->toBe($household->getKey());
});

it('reuses complete existing household information without overwriting it', function () {
    $household = Household::factory()->create(registrationHouseholdData());
    $before = $household->fresh()->getAttributes();
    requiredHouseholdRegistration()->call('selectHousehold', $household->getKey())->set('householdRelationship', 'Child')
        ->call('savePatient')->assertHasNoErrors();
    expect(Household::count())->toBe(1)->and($household->fresh()->getAttributes())->toBe($before)
        ->and(PatientInformation::sole()->household_id)->toBe($household->getKey());
});

it('rejects incomplete existing households using stored values and permits completing their shared information', function () {
    $household = Household::factory()->create();
    $familyNumber = $household->family_number;
    $form = requiredHouseholdRegistration()->call('selectHousehold', $household->getKey())->set('householdRelationship', 'Child')
        ->set('householdData', registrationHouseholdData())->call('savePatient')->assertHasErrors('householdData.water_source');
    expect(PatientInformation::count())->toBe(0)->and($household->fresh()->water_source)->toBeNull();
    $form->set('updateHousehold', true)->call('savePatient')->assertHasNoErrors();
    expect($household->fresh()->water_source)->toBe('Individual Connection')->and($household->fresh()->family_number)->toBe($familyNumber)
        ->and(Household::count())->toBe(1)->and(PatientInformation::sole()->household_id)->toBe($household->getKey());
});

it('preserves optional household behavior when editing an existing patient', function () {
    $patient = PatientInformation::factory()->create(['household_id' => null]);
    Livewire::actingAs(User::factory()->create())->test(EditPatient::class, ['patient' => $patient])->call('saveChanges')->assertHasNoErrors();
    expect($patient->fresh()->household_id)->toBeNull();
});

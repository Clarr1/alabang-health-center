<?php

use App\Livewire\EditPatient;
use App\Livewire\PatientInformationForm;
use App\Models\PatientInformation;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function setStructuredEmergencyContact(Testable $form, array $overrides = []): Testable
{
    return $form
        ->set('emergency_contact_first_name', $overrides['first_name'] ?? 'Jose')
        ->set('emergency_contact_last_name', $overrides['last_name'] ?? 'Santos')
        ->set('emergency_contact_middle_initial', $overrides['middle_initial'] ?? 'r');
}

it('rejects missing or invalid contact details before reviewing or saving', function (string $field, mixed $value, string $rule, string $component) {
    $patient = $component === EditPatient::class ? PatientInformation::factory()->create() : null;
    $originalAttributes = $patient?->fresh()->getAttributes();
    $form = Livewire::actingAs(User::factory()->create())
        ->test($component, $patient === null ? [] : ['patient' => $patient])
        ->set('first_name', 'Maria')->set('last_name', 'Santos')->set('birthdate', '1995-02-14')
        ->set('address', 'Alabang, Muntinlupa City')
        ->set('contact_number', '09171234567');
    if ($patient === null) {
        $form->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData());
    }
    setStructuredEmergencyContact($form);
    $form->set($field, $value)->call('reviewDetails')->assertHasErrors([$field => $rule])
        ->assertSet('showReview', false)->assertSet('first_name', 'Maria');

    if ($patient === null) {
        $form->call('continueRegistration')->assertHasErrors([$field => $rule])->assertSet('registrationStep', 1);
    }
    $form->call($patient === null ? 'savePatient' : 'saveChanges')->assertHasErrors([$field => $rule])
        ->assertNotDispatched($patient === null ? 'patient-information-saved' : 'patient-updated');

    expect(PatientInformation::count())->toBe($patient === null ? 0 : 1);
    if ($patient !== null) {
        expect($patient->fresh()->getAttributes())->toBe($originalAttributes);
    }
})->with([
    'missing mobile' => ['contact_number', '', 'required'],
    'malformed mobile' => ['contact_number', 'invalid-number', 'regex'],
    'mobile too long' => ['contact_number', str_repeat('1', 21), 'max'],
    'missing emergency first name' => ['emergency_contact_first_name', '', 'required'],
    'missing emergency last name' => ['emergency_contact_last_name', '', 'required'],
    'invalid middle initial' => ['emergency_contact_middle_initial', '1', 'regex'],
])->with([PatientInformationForm::class, EditPatient::class]);

it('saves and uppercases structured contact details on registration and editing', function (string $component) {
    $patient = $component === EditPatient::class ? PatientInformation::factory()->create() : null;
    $form = Livewire::actingAs(User::factory()->create())
        ->test($component, $patient === null ? [] : ['patient' => $patient])
        ->set('first_name', 'Maria')->set('last_name', 'Santos')->set('birthdate', '1995-02-14')
        ->set('address', 'Alabang, Muntinlupa City')
        ->set('contact_number', '+63 (917) 123-4567');
    if ($patient === null) {
        $form->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData());
    }
    setStructuredEmergencyContact($form);
    $form->call('reviewDetails')->assertHasNoErrors()->assertSet('showReview', true)
        ->assertSee('+63 (917) 123-4567')->assertSee('Jose')->assertSee('Santos')
        ->call($patient === null ? 'savePatient' : 'saveChanges')->assertHasNoErrors();

    $saved = $patient?->fresh() ?? PatientInformation::findOrFail($form->get('registeredPatientId'));
    expect($saved->contact_number)->toBe('+63 (917) 123-4567')
        ->and($saved->emergency_contact_first_name)->toBe('Jose')
        ->and($saved->emergency_contact_last_name)->toBe('Santos')
        ->and($saved->emergency_contact_middle_initial)->toBe('R');
})->with([PatientInformationForm::class, EditPatient::class]);

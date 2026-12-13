<?php

use App\Livewire\EditPatient;
use App\Livewire\PatientInformationForm;
use App\Livewire\PatientProfileForm;
use App\Models\ImmunizationDose;
use App\Models\PatientInformation;
use App\Models\User;
use App\Services\PatientRegistration;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-09 10:00:00 Asia/Manila'));
});

function doseAgeForm(string $component): Testable
{
    $patient = $component === EditPatient::class ? PatientInformation::factory()->create() : null;

    return Livewire::actingAs(User::factory()->create())->test($component, $patient === null ? [] : ['patient' => $patient])
        ->set('householdMode', $patient === null ? 'new' : 'none')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
        ->set('first_name', 'Child')->set('last_name', 'Patient')->set('address', 'Alabang')
        ->set('contact_number', '09171234567')->set('emergency_contact_first_name', 'Jose')
        ->set('emergency_contact_last_name', 'Santos');
}

function registrationAgeDose(): array
{
    return ['vaccine_name' => 'IPV', 'schedule' => 'Other', 'other_schedule' => 'Documented schedule', 'dose' => '1', 'status' => 'Pending'];
}

function doseAgeFormAtImmunization(string $component, string $birthdate): Testable
{
    $form = doseAgeForm($component)->set('birthdate', $birthdate);
    if ($component === PatientInformationForm::class) {
        $form->call('continueRegistration')->assertHasNoErrors()
            ->call('continueRegistration')->assertHasNoErrors()
            ->call('continueRegistration')->assertHasNoErrors()->assertSet('registrationStep', 4);
    }

    return $form;
}

it('shows and saves new doses only at eligible ages in registration and editing', function (string $component, int $age) {
    $form = doseAgeFormAtImmunization($component, now('Asia/Manila')->subYears($age)->toDateString());
    if ($age <= 9) {
        $form->assertSee('wire:key="disclosure-registration-doses"', false)->call('addDose')->set('newDoses', [registrationAgeDose()]);
    } else {
        $form->assertDontSee('wire:key="disclosure-registration-doses"', false)->assertDontSee('Add vaccine / supplement dose');
    }
    $form->call($component === EditPatient::class ? 'saveChanges' : 'savePatient')->assertHasNoErrors();

    expect(PatientInformation::sole()->age)->toBe($age)
        ->and(ImmunizationDose::count())->toBe($age <= 9 ? 1 : 0);
})->with([PatientInformationForm::class, EditPatient::class])->with(range(0, 11));

it('reacts to birthday changes in both directions and discards only unsaved doses', function (string $component) {
    doseAgeFormAtImmunization($component, '2016-12-10')
        ->assertSet('age', 9)->assertSee('wire:key="disclosure-registration-doses"', false)->call('addDose')
        ->set('birthdate', '2016-12-09')->assertSet('age', 10)
        ->assertDontSee('wire:key="disclosure-registration-doses"', false)->assertSet('newDoses', [])->assertSet('newDoseKeys', [])
        ->set('birthdate', '2016-12-10')->assertSee('wire:key="disclosure-registration-doses"', false)->call('addDose')
        ->assertSet('newDoses.0.status', 'Pending');
})->with([PatientInformationForm::class, EditPatient::class]);

it('hides doses until a valid nonfuture birthday is supplied', function (string $component, string $birthdate) {
    doseAgeFormAtImmunization($component, '2017-12-09')->set('birthdate', $birthdate)->assertDontSee('wire:key="disclosure-registration-doses"', false);
})->with([PatientInformationForm::class, EditPatient::class])->with(['', 'invalid', '2026-02-30', '2026-12-10']);

it('rejects directly submitted hidden doses without saving any patient changes', function (string $component, int $age) {
    $form = doseAgeForm($component)->set('birthdate', now('Asia/Manila')->subYears($age)->toDateString());
    $before = PatientInformation::first()?->getAttributes();
    $form->set('newDoses', [registrationAgeDose()])
        ->call($component === EditPatient::class ? 'saveChanges' : 'savePatient')->assertHasErrors(['newDoses' => 'prohibited']);

    expect(PatientInformation::first()?->getAttributes())->toBe($before)
        ->and(ImmunizationDose::count())->toBe(0);
})->with([PatientInformationForm::class, EditPatient::class])->with([10, 11, 40]);

it('rechecks the persisted birthday in the saving service and preserves existing doses', function () {
    $this->actingAs(User::factory()->create());
    $patient = PatientInformation::factory()->create(['birthdate' => '2016-12-09']);
    $dose = ImmunizationDose::factory()->create(['patient_id' => $patient->patient_id]);
    $before = $dose->fresh()->getAttributes();

    expect(fn () => app(PatientRegistration::class)->save($patient, [
        'householdMode' => 'none', 'newDoses' => [registrationAgeDose()],
    ], 0, 0))->toThrow(ValidationException::class);
    expect($patient->registrationProfile()->exists())->toBeFalse()
        ->and($dose->fresh()->getAttributes())->toBe($before)->and(ImmunizationDose::count())->toBe(1);

    Livewire::test(EditPatient::class, ['patient' => $patient])->set('first_name', 'Updated')->call('saveChanges')->assertHasNoErrors();
    Livewire::test(PatientProfileForm::class, ['patientId' => $patient->patient_id])
        ->assertSee('IPV')->call('editProfile')->assertDontSee('wire:key="disclosure-registration-doses"', false)
        ->set('newDoses', [registrationAgeDose()])->call('saveProfile')->assertHasErrors(['newDoses' => 'prohibited']);
    expect($dose->fresh()->getAttributes())->toBe($before)->and(ImmunizationDose::count())->toBe(1);
});

it('rechecks eligibility when a child turns ten while the form is open', function () {
    $this->travelTo(new DateTimeImmutable('2026-12-08 23:59:59 Asia/Manila'));
    $form = doseAgeFormAtImmunization(PatientInformationForm::class, '2016-12-09')
        ->assertSee('wire:key="disclosure-registration-doses"', false)->set('newDoses', [registrationAgeDose()]);
    $this->travel(1)->seconds();
    $form->call('savePatient')->assertHasErrors(['newDoses' => 'prohibited'])->assertDontSee('wire:key="disclosure-registration-doses"', false);
    expect(PatientInformation::count())->toBe(0)->and(ImmunizationDose::count())->toBe(0);
});

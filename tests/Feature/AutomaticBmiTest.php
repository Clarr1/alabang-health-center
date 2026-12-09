<?php

use App\Livewire\PatientVitalSignForm;
use App\Livewire\VitalSignRecords;
use App\Livewire\VitalSignsForm;
use App\Models\PatientInformation;
use App\Models\User;
use App\Models\VitalSign;
use Database\Factories\VitalSignFactory;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function automaticBmiForm(string $component, int $age = 30, string $sex = 'Female'): Testable
{
    $birthdate = now('Asia/Manila')->subYears($age)->toDateString();
    $staff = User::factory()->create();
    if ($component === VitalSignsForm::class) {
        $patient = PatientInformation::factory()->create(['birthdate' => $birthdate, 'sex' => $sex]);

        return Livewire::actingAs($staff)->test($component, ['patient_id' => $patient->patient_id]);
    }

    return Livewire::actingAs($staff)->test($component)
        ->set('first_name', 'BMI')->set('last_name', 'Patient')->set('birthdate', $birthdate)->set('sex', $sex)
        ->set('address', 'Alabang')->set('contact_number', '09171234567')
        ->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos');
}

it('recalculates BMI and classification after either measurement changes', function (string $component) {
    automaticBmiForm($component)->assertSet('bmi', '')->assertSet('bmiCategory', '---')
        ->set('height', 170)->assertSet('bmi', '')->set('weight', 65)->assertSet('bmi', 22.49)->assertSet('bmiCategory', 'Normal')
        ->assertSee('value="22.49"', false)->assertSee('BMI classification:')->assertSee('bg-green-50', false)
        ->set('weight', 90)->assertSet('bmi', 31.14)->assertSet('bmiCategory', 'Obese')
        ->set('height', 180)->assertSet('bmi', 27.78)->assertSet('bmiCategory', 'Overweight')
        ->set('weight', '')->assertSet('bmi', '')->assertSet('bmiCategory', '---')->assertDontSee('BMI classification:');
})->with([VitalSignsForm::class, PatientVitalSignForm::class]);

it('uses the adult category boundaries for the same BMI that is saved', function (float $weight, string $category) {
    $form = automaticBmiForm(VitalSignsForm::class, 20)->set('height', 200)->set('weight', $weight)
        ->assertSet('bmiCategory', $category);
    $displayedBmi = $form->get('bmi');
    $form->call('saveVitalSigns')->assertHasNoErrors();
    $saved = VitalSign::sole();
    expect((float) $saved->bmi)->toBe($displayedBmi)
        ->and(Livewire::test(VitalSignRecords::class)->instance()->categoryFor($saved))->toBe($category);
})->with([[73.96, 'Underweight'], [74.0, 'Normal'], [99.96, 'Normal'], [100.0, 'Overweight'], [119.96, 'Overweight'], [120.0, 'Obese']]);

it('withholds results for empty invalid or out of range measurements', function (string $component, string $field, mixed $value) {
    automaticBmiForm($component)->set('height', 170)->set('weight', 65)
        ->set($field, $value)->assertSet('bmi', '')->assertSet('bmiCategory', '---')->assertDontSee('BMI classification:');
})->with([VitalSignsForm::class, PatientVitalSignForm::class])->with([
    ['height', ''], ['weight', null], ['height', 0], ['weight', 0], ['height', -170], ['weight', -65],
    ['height', 'invalid'], ['weight', 'invalid'], ['height', 19], ['height', 301], ['weight', 0.01], ['weight', 501],
    ['height', '1e999'], ['weight', '1e999'],
]);

it('requires age specific assessment for both sexes under twenty only after calculating BMI', function (string $component, int $age, string $sex) {
    automaticBmiForm($component, $age, $sex)->assertSet('bmiCategory', '---')->assertDontSee('BMI classification:')
        ->set('height', 150)->set('weight', 45)->assertSet('bmi', 20.0)->assertSee('value="20.00"', false)
        ->assertSet('bmiCategory', 'Age-specific assessment required')->assertSee('age- and sex-appropriate growth assessment');
})->with([VitalSignsForm::class, PatientVitalSignForm::class])->with([0, 1, 2, 9, 19])->with(['Male', 'Female']);

it('recalculates submitted BMI on the server and leaves historical measurements intact', function (string $component) {
    $old = VitalSignFactory::new()->create();
    $before = $old->fresh()->getAttributes();
    $form = automaticBmiForm($component)->set('height', 160)->set('weight', 55)->set('bmi', 99);
    $form->call($component === VitalSignsForm::class ? 'saveVitalSigns' : 'save')->assertHasNoErrors();
    $saved = VitalSign::whereKeyNot($old->getKey())->sole();
    expect((float) $saved->bmi)->toBe(21.48)->and((float) $saved->height)->toBe(160.0)->and((float) $saved->weight)->toBe(55.0)
        ->and($old->fresh()->getAttributes())->toBe($before);
})->with([VitalSignsForm::class, PatientVitalSignForm::class]);

it('rejects invalid measurements on submission', function (string $component) {
    automaticBmiForm($component)->set('height', 0)->set('weight', -65)->set('bmi', 22.5)
        ->call($component === VitalSignsForm::class ? 'saveVitalSigns' : 'save')->assertHasErrors(['height', 'weight']);
    expect(VitalSign::count())->toBe(0);
})->with([VitalSignsForm::class, PatientVitalSignForm::class]);

it('updates the classification when the patient birthday or selection changes', function () {
    $young = PatientInformation::factory()->create(['birthdate' => now('Asia/Manila')->subYears(19)->toDateString()]);
    automaticBmiForm(VitalSignsForm::class)->set('height', 160)->set('weight', 55)->assertSet('bmiCategory', 'Normal')
        ->call('selectPatient', $young->patient_id)->assertSet('bmiCategory', 'Age-specific assessment required');
    automaticBmiForm(PatientVitalSignForm::class, 19)->set('height', 160)->set('weight', 55)
        ->assertSet('bmiCategory', 'Age-specific assessment required')
        ->set('birthdate', now('Asia/Manila')->subYears(20)->toDateString())->assertSet('bmiCategory', 'Normal');
});

it('saves the same two decimal BMI for all ages with the appropriate derived classification', function (string $component, int $age) {
    $category = $age >= 20 ? 'Normal' : 'Age-specific assessment required';
    $form = automaticBmiForm($component, $age)->set('height', 170)->set('weight', 65)
        ->assertSet('bmi', 22.49)->assertSee('value="22.49"', false)->assertSet('bmiCategory', $category);
    $form->call($component === VitalSignsForm::class ? 'saveVitalSigns' : 'save')->assertHasNoErrors();
    $record = VitalSign::sole();
    expect((float) $record->bmi)->toBe(22.49)
        ->and(Livewire::test(VitalSignRecords::class)->instance()->categoryFor($record))->toBe($category);
})->with([VitalSignsForm::class, PatientVitalSignForm::class])->with([0, 19, 20]);

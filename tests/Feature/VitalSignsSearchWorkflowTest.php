<?php

use App\Livewire\VitalSignsForm;
use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

it('shows search first and clears measurements when returning to search', function () {
    $patient = PatientInformation::factory()->create();
    $other = PatientInformation::factory()->create();
    $form = Livewire::actingAs(User::factory()->create())->test(VitalSignsForm::class)
        ->assertSee('Search Patient')->assertDontSee('id="vital-height"', false)
        ->call('selectSearchPatient', $patient->patient_id)
        ->assertSee('Change Patient')->assertDontSee('id="patient-search"', false)
        ->assertSee('Any unsaved measurements will be discarded.')
        ->set('height', 160)->set('weight', 55)->assertSet('bmi', 21.48)
        ->call('resetForm')->assertSet('patient_id', null)->assertSet('patient', null)
        ->assertSet('height', '')->assertSet('weight', '')->assertSet('bmi', '')
        ->assertSee('Search Patient')->assertDontSee('id="vital-height"', false)
        ->call('selectSearchPatient', $other->patient_id)->call('saveVitalSigns')->assertHasNoErrors()
        ->assertSee('Vital signs saved successfully.')->assertDispatched('vital-signs-saved')
        ->refresh()->assertNotDispatched('vital-signs-saved')
        ->call('saveVitalSigns')->assertHasErrors('patient_id')->assertNotDispatched('vital-signs-saved');

    expect(VitalSign::sole()->patient_id)->toBe($other->patient_id);
});

it('matches full names family numbers and single digit patient IDs', function () {
    $household = Household::factory()->create(['family_number' => 'FN-SEARCH-123']);
    $patient = PatientInformation::factory()->create([
        'patient_id' => 1, 'first_name' => 'Maria', 'middle_name' => 'Elena',
        'last_name' => 'Santos', 'household_id' => $household->id,
    ]);
    $form = Livewire::actingAs(User::factory()->create())->test(VitalSignsForm::class);

    foreach (['Maria Elena Santos', 'Santos, Maria', 'FN-SEARCH-123', '1'] as $search) {
        $form->set('patientSearch', $search)->assertSee('Maria')->assertSee('FN-SEARCH-123')->assertSee('Select Patient');
        expect($form->get('patientResults')->modelKeys())->toBe([$patient->patient_id]);
    }

    $form->set('patientSearch', 'NoMatchingPatient')->assertSee('No matching patients found.');
    expect(fn () => $form->set('patient_id', 999))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('reuses the selected search patients queue and records staff attribution once', function () {
    $staff = User::factory()->create();
    $queue = Queue::factory()->create(['status' => 'Waiting']);
    Livewire::actingAs($staff)->test(VitalSignsForm::class)
        ->call('selectSearchPatient', $queue->patient_id)->assertSet('queueId', $queue->queue_id)
        ->set('temperature', 99)->call('saveVitalSigns')->assertHasErrors('temperature')
        ->assertNotDispatched('vital-signs-saved')
        ->set('temperature', 36.5)->call('saveVitalSigns')->assertHasNoErrors()
        ->assertDispatched('vital-signs-saved');

    expect($queue->fresh()->status)->toBe('Ready for Consultation')
        ->and(Queue::count())->toBe(1)->and(VitalSign::count())->toBe(1)
        ->and(VitalSign::sole()->recorded_by)->toBe($staff->user_id);
});

it('denies unauthorized page access and actions after a role change', function () {
    $doctor = User::factory()->create(['role' => 'Doctor', 'is_active' => false]);
    $this->actingAs($doctor)->get(route('patient.vital-signs-form'))->assertForbidden();
    $staff = User::factory()->create();
    $form = Livewire::actingAs($staff)->test(VitalSignsForm::class);
    $staff->forceFill(['is_active' => false])->save();
    Livewire::actingAs($staff->fresh());
    $form->call('saveVitalSigns')->assertForbidden();
    expect(VitalSign::count())->toBe(0);
});

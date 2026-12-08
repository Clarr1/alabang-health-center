<?php

use App\Livewire\VitalSignRecords;
use App\Livewire\VitalSignsForm;
use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use Database\Factories\VitalSignFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

it('links to history and displays separate encounters newest first with patient and staff data', function () {
    $staff = User::factory()->create();
    $patient = PatientInformation::factory()->create([
        'first_name' => 'Maria', 'middle_name' => 'Elena', 'last_name' => 'Santos',
        'birthdate' => '1990-01-01', 'household_id' => Household::factory()->create(['family_number' => 'FN-HISTORY'])->id,
    ]);
    $older = VitalSignFactory::new()->create(['patient_id' => $patient->patient_id, 'recorded_by' => $staff->user_id, 'recorded_at' => '2026-11-01 03:00:00']);
    $newer = VitalSignFactory::new()->create(['patient_id' => $patient->patient_id, 'recorded_by' => $staff->user_id, 'recorded_at' => '2026-11-02 03:00:00']);
    Livewire::actingAs($staff)->test(VitalSignsForm::class)
        ->assertSee('View Vital Sign Records')->assertSee(route('vital-signs.records'), false);
    $this->actingAs($staff)->get(route('vital-signs.records'))->assertOk()->assertSee('Vital Sign Records');
    $page = Livewire::test(VitalSignRecords::class)
        ->assertSee('Maria Elena Santos')->assertSee('FN-HISTORY')->assertSee($staff->fullName())
        ->assertSee('120/80 mmHg')->assertSee('36.5 °C')->assertSee('160.0 cm')->assertSee('55.0 kg')->assertSee('21.5 kg/m²')->assertSee('Normal');
    expect($page->get('records')->getCollection()->modelKeys())->toBe([$newer->vital_id, $older->vital_id]);
});

it('searches IDs full names and family numbers and preserves filters across pagination', function () {
    $patient = PatientInformation::factory()->create([
        'patient_id' => 1, 'first_name' => 'Maria', 'middle_name' => 'Elena', 'last_name' => 'Santos',
        'household_id' => Household::factory()->create(['family_number' => 'FN-SEARCH-HISTORY'])->id,
    ]);
    VitalSignFactory::new()->count(17)->create(['patient_id' => $patient->patient_id, 'recorded_at' => '2026-12-01 03:00:00']);
    VitalSignFactory::new()->create();
    $page = Livewire::actingAs(User::factory()->create())->test(VitalSignRecords::class);
    foreach (['1', 'Maria Elena Santos', 'Santos, Maria', 'FN-SEARCH-HISTORY'] as $search) {
        $page->set('search', $search);
        expect($page->get('records')->total())->toBe(17);
    }
    $page->set('from', '2026-12-01')->set('to', '2026-12-01')->call('nextPage')
        ->assertSet('search', 'FN-SEARCH-HISTORY')->assertSet('from', '2026-12-01')->assertSet('to', '2026-12-01');
    expect($page->get('records')->currentPage())->toBe(2)
        ->and($page->get('records')->count())->toBe(2);
    $page->set('perPage', 25);
    expect($page->get('records')->currentPage())->toBe(1)->and($page->get('records')->count())->toBe(17);
    $page->set('search', 'NobodyMatches')->assertSee('No records match the selected filters.')
        ->call('clearFilters')->assertSet('search', '')->assertSet('from', '')->assertSet('to', '')->assertSet('perPage', 15);
});

it('filters inclusive Manila dates across UTC boundaries', function () {
    $before = VitalSignFactory::new()->create(['recorded_at' => '2026-11-30 15:59:59']);
    $start = VitalSignFactory::new()->create(['recorded_at' => '2026-11-30 16:00:00']);
    $end = VitalSignFactory::new()->create(['recorded_at' => '2026-12-01 15:59:59']);
    $after = VitalSignFactory::new()->create(['recorded_at' => '2026-12-01 16:00:00']);
    $page = Livewire::actingAs(User::factory()->create())->test(VitalSignRecords::class)
        ->set('from', '2026-12-01')->set('to', '2026-12-01');
    expect($page->get('records')->getCollection()->modelKeys())->toBe([$end->vital_id, $start->vital_id]);
    expect(VitalSign::count())->toBe(4);
});

it('uses age at recording for adult BMI classifications and filters', function () {
    $adult = PatientInformation::factory()->create(['birthdate' => '1990-01-01']);
    $young = PatientInformation::factory()->create(['birthdate' => '2006-12-02']);
    $page = Livewire::actingAs(User::factory()->create())->test(VitalSignRecords::class);
    foreach (['Underweight' => 18.4, 'Normal' => 18.5, 'Overweight' => 25, 'Obese' => 30] as $category => $bmi) {
        $record = VitalSignFactory::new()->create(['patient_id' => $adult->patient_id, 'bmi' => $bmi, 'recorded_at' => '2026-12-01 00:00:00']);
        VitalSignFactory::new()->create(['patient_id' => $young->patient_id, 'bmi' => $bmi, 'recorded_at' => '2026-12-01 00:00:00']);
        $page->set('bmiCategory', $category)->assertSee($category);
        expect($page->get('records')->getCollection()->modelKeys())->toBe([$record->vital_id]);
    }
    $page->set('bmiCategory', '')->assertSee('Age-specific assessment required');
});

it('shows read only details with optional queue and missing measurements', function () {
    $queue = Queue::factory()->create();
    $record = VitalSignFactory::new()->create([
        'queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id,
        'temperature' => null, 'height' => null, 'weight' => null, 'bmi' => null, 'recorded_at' => null,
        'oxygen_saturation' => 98, 'waistline' => 80, 'pulse_rate' => 75, 'respiratory_rate' => 16,
        'nutritional_status' => 'Clinical assessment', 'nutrition_assessment_method' => 'Clinical nutrition assessment',
    ]);
    $original = $record->fresh()->getAttributes();
    $page = Livewire::actingAs(User::factory()->create())->test(VitalSignRecords::class)
        ->assertSee('Not recorded')->assertSee('Not available')
        ->call('viewDetails', $record->vital_id)->assertSee('Vital Sign Record #'.$record->vital_id)
        ->assertSee(Queue::serviceLabel($queue->service))->assertSee('98.0 %')->assertSee('80.0 cm')->assertSee('75.0 bpm')
        ->assertSee('16.0 breaths/min')->assertSee('Clinical nutrition assessment')
        ->assertDontSee('Delete')->assertDontSee('Edit')
        ->call('closeDetails')->assertSet('selectedRecordId', null);
    expect($record->fresh()->getAttributes())->toBe($original);
    expect(fn () => $page->call('viewDetails', 999999))->toThrow(ModelNotFoundException::class);
});

it('validates date ranges categories and page sizes without changing records', function () {
    VitalSignFactory::new()->create();
    $page = Livewire::actingAs(User::factory()->create())->test(VitalSignRecords::class)
        ->set('from', 'invalid')->assertHasErrors('from')->assertSee('The from field must match the format Y-m-d.')
        ->set('from', '2026-12-02')->set('to', '2026-12-01')->assertHasErrors('to')
        ->call('clearFilters')->set('bmiCategory', 'Invalid')->assertHasErrors('bmiCategory')
        ->call('clearFilters')->set('perPage', 500)->assertHasErrors('perPage')
        ->call('clearFilters')->assertHasNoErrors();
    expect($page->get('records')->total())->toBe(1)->and(VitalSign::count())->toBe(1);
    expect(fn () => $page->set('selectedRecordId', 1))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('shows an empty state', function () {
    Livewire::actingAs(User::factory()->create())->test(VitalSignRecords::class)
        ->assertSee('No vital sign records have been recorded yet.');
});

it('allows existing authorized roles', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))->get(route('vital-signs.records'))->assertOk();
})->with(['Admin', 'Doctor', 'Local Health Unit Staff']);

it('denies guests inactive and unknown roles', function () {
    $this->get(route('vital-signs.records'))->assertRedirect(route('login'));
    foreach ([['role' => 'Doctor', 'is_active' => false], ['role' => 'Unknown']] as $attributes) {
        $user = User::factory()->create();
        $user->forceFill($attributes);
        $this->actingAs($user)->get(route('vital-signs.records'))->assertForbidden();
        Livewire::actingAs($user)->test(VitalSignRecords::class)->assertForbidden();
    }
});

it('rechecks authorization when viewing details after deactivation', function () {
    $staff = User::factory()->create();
    $record = VitalSignFactory::new()->create();
    $page = Livewire::actingAs($staff)->test(VitalSignRecords::class);
    $staff->forceFill(['is_active' => false])->save();
    Livewire::actingAs($staff->fresh());
    $page->call('viewDetails', $record->vital_id)->assertForbidden();
});

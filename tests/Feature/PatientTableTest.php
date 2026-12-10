<?php

use App\Livewire\PatientInformationForm;
use App\Livewire\PatientTable;
use App\Models\PatientInformation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use Livewire\Drawer\Utils;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function createTablePatient(array $attributes = []): PatientInformation
{
    return PatientInformation::create(array_merge([
        'first_name' => 'Maria',
        'middle_name' => 'Elena',
        'last_name' => 'Santos',
        'birthdate' => '1998-05-10',
        'age' => 28,
        'sex' => 'Female',
        'address' => 'Sample Address 123',
        'contact_number' => '09171234567',
        'emergency_contact' => 'Jose Santos',
        'registration_date' => '2026-09-23',
        'status' => 'Active',
    ], $attributes));
}

it('links the patients page to the patient registration form', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('patients.index'))
        ->assertOk()
        ->assertSee('<title>Patient Records | Alabang Health Center</title>', false)
        ->assertSeeLivewire(PatientTable::class)->assertDontSeeLivewire(PatientInformationForm::class)
        ->assertSee('href="'.route('patient.information-form').'" wire:navigate', false)
        ->assertSee('Register patient');

    $this->get(route('patient.information-form'))
        ->assertOk()
        ->assertSee('<title>Patient Registration | Alabang Health Center</title>', false)
        ->assertDontSeeLivewire(PatientTable::class)
        ->assertSeeLivewire(PatientInformationForm::class);
});

it('denies the patient directory and registration to doctors', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']))->get(route('patients.index'))->assertForbidden();
    $this->get(route('patient.information-form'))->assertForbidden();
});

it('shows sex-based avatars in patient details while preserving clinical access controls', function (string $sex, string $role) {
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        Vite::useHotFile(storage_path('framework/form-fixtures.hot'));
    }
    $patient = createTablePatient(['sex' => $sex]);
    $component = Livewire::actingAs(User::factory()->create(['role' => $role]))->test(PatientTable::class)
        ->call('viewPatient', $patient->patient_id)->assertSee('Patient Details')
        ->assertSeeHtml('data-patient-avatar="'.strtolower($sex).'"')
        ->assertSee('Sample Address 123')->assertSee('Jose Santos');
    if ($role === 'Admin') {
        $component->assertSee('Recent Vital Signs')->assertSee('Medical Records');
    } else {
        $component->assertDontSee('Recent Vital Signs')->assertDontSee('Medical Records');
    }
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        $html = preg_replace('/ wire:(snapshot|effects)="[^"]*"/', '', $component->html());
        $html = Utils::insertAttributesIntoHtmlRoot($html, ['wire:snapshot' => json_encode($component->snapshot, JSON_THROW_ON_ERROR), 'wire:effects' => '{}']);
        File::put(storage_path('app/private/form-interaction-patient-details-'.strtolower($sex).'.json'), json_encode([
            'html' => view('layouts.app', ['slot' => new HtmlString($html)])->render(), 'responses' => [],
        ], JSON_THROW_ON_ERROR));
    }
    $component->call('closePatientModal')->assertSet('showPatientModal', false)->assertSet('selectedPatientId', null);
})->with([['Male', 'Local Health Unit Staff'], ['Female', 'Admin']]);

it('searches, paginates, and views a selected patient', function () {
    $user = User::factory()->create();
    $patient = createTablePatient();

    Livewire::actingAs($user)
        ->test(PatientTable::class)
        ->assertSee('Santos')
        ->call('setPage', 2)
        ->set('search', 'Maria')
        ->assertSet('paginators.page', 1)
        ->call('viewPatient', $patient->patient_id)
        ->assertSet('selectedPatientId', $patient->patient_id)
        ->assertSet('showPatientModal', true)
        ->assertSee('Sample Address 123')
        ->call('closePatientModal')
        ->assertSet('showPatientModal', false);
});

it('shows an empty state when no patients match the search', function () {
    $user = User::factory()->create();
    createTablePatient();

    Livewire::actingAs($user)
        ->test(PatientTable::class)
        ->set('search', 'does-not-exist')
        ->assertSee('No patients found.');
});

it('combines database record status and sex filters and resets pagination', function () {
    $user = User::factory()->create();
    PatientInformation::factory()->create(['first_name' => 'Matching', 'status' => 'Inactive', 'sex' => 'Female']);
    PatientInformation::factory()->create(['first_name' => 'OtherStatus', 'status' => 'Active', 'sex' => 'Female']);
    PatientInformation::factory()->create(['first_name' => 'OtherSex', 'status' => 'Inactive', 'sex' => 'Male']);

    Livewire::actingAs($user)->test(PatientTable::class)
        ->assertSee('1 active patient records')
        ->call('setPage', 2)
        ->set('recordStatus', 'Inactive')
        ->assertSet('paginators.page', 1)
        ->set('sex', 'Female')
        ->assertSee('Matching')
        ->assertDontSee('OtherStatus')
        ->assertDontSee('OtherSex')
        ->set('search', 'absent')
        ->assertSee('No patients found.')
        ->call('resetFilters')
        ->assertSet('recordStatus', '')
        ->assertSet('sex', '')
        ->assertSet('search', '')
        ->assertSee('OtherStatus');
});

it('sorts by registration while preserving last visit date filters in Manila', function () {
    $this->travelTo(Carbon::parse('2026-10-28 00:30:00', 'Asia/Manila'));
    $user = User::factory()->create();
    $recent = PatientInformation::factory()->create(['first_name' => 'RecentPatient', 'created_at' => '2026-10-20 09:00:00']);
    $older = PatientInformation::factory()->create(['first_name' => 'OlderPatient', 'created_at' => '2026-10-19 09:00:00']);
    $unvisited = PatientInformation::factory()->create(['first_name' => 'UnvisitedPatient', 'created_at' => '2026-10-21 09:00:00']);
    $vitalSign = $older->vitalSigns()->create(['recorded_by' => $user->user_id, 'recorded_at' => '2026-09-01 09:00:00']);
    $older->medicalRecords()->create([
        'vital_signs_id' => $vitalSign->vital_id,
        'handled_by' => $user->user_id,
        'diagnosis' => 'Routine visit',
        'consultation_date' => '2026-10-22',
        'created_at' => '2026-10-22 10:00:00',
    ]);
    $recent->vitalSigns()->create(['recorded_by' => $user->user_id, 'recorded_at' => '2026-10-28 00:15:00']);

    Livewire::actingAs($user)->test(PatientTable::class)
        ->assertSeeInOrder(['UnvisitedPatient', 'RecentPatient', 'OlderPatient'])
        ->assertSee('28 Oct 2026')
        ->assertSee('22 Oct 2026')
        ->set('lastVisit', 'today')
        ->assertSee('RecentPatient')->assertDontSee('OlderPatient')->assertDontSee('UnvisitedPatient')
        ->set('lastVisit', 'week')
        ->assertSee('RecentPatient')->assertSee('OlderPatient')->assertDontSee('UnvisitedPatient')
        ->set('lastVisit', 'never')
        ->assertSee('UnvisitedPatient')->assertDontSee('RecentPatient')->assertDontSee('OlderPatient');
});

it('paginates real patient counts and resets to the first page when sex changes', function () {
    PatientInformation::factory()->count(11)->create(['sex' => 'Female']);

    Livewire::actingAs(User::factory()->create())->test(PatientTable::class)
        ->assertSee('Showing 1–10 of 11 patients')
        ->call('nextPage')
        ->assertSee('Showing 11–11 of 11 patients')
        ->set('sex', 'Female')
        ->assertSet('paginators.page', 1)
        ->assertSee('Showing 1–10 of 11 patients');
});

it('searches full names, unique IDs, and contact numbers without bypassing filters', function () {
    $patient = PatientInformation::factory()->create([
        'first_name' => 'UniqueMaria', 'middle_name' => 'Elena', 'last_name' => 'Santos',
        'contact_number' => '09998887777', 'sex' => 'Female',
    ]);
    PatientInformation::factory()->create(['first_name' => 'UnrelatedName', 'sex' => 'Male']);

    Livewire::actingAs(User::factory()->create())->test(PatientTable::class)
        ->set('search', 'UniqueMaria Santos')->assertSee('UniqueMaria')->assertDontSee('UnrelatedName')
        ->set('search', 'UniqueMaria Elena Santos')->assertSee('UniqueMaria')
        ->set('search', (string) $patient->patient_id)->assertSee('UniqueMaria')
        ->set('search', '09998887777')->assertSee('UniqueMaria')->assertDontSee('UnrelatedName')
        ->set('sex', 'Male')->assertSee('No patients found.');
});

it('shows successful registrations first after refresh and reopening without requiring clinical visits', function () {
    $this->travelTo(Carbon::parse('2026-12-09 09:00:00', 'Asia/Manila'));
    $staff = User::factory()->create();
    $oldest = PatientInformation::factory()->create(['created_at' => now()->subWeek()]);
    $before = $oldest->fresh()->getAttributes();
    $directory = Livewire::actingAs($staff)->test(PatientTable::class)->assertSee('wire:poll.60s', false);
    $registeredIds = [];
    foreach (['FirstRegistration', 'SecondRegistration'] as $name) {
        $this->travel(1)->minutes();
        $form = Livewire::actingAs($staff)->test(PatientInformationForm::class)
            ->set('householdMode', 'new')->set('householdRelationship', 'Member')->set('householdData', registrationHouseholdData())
            ->set('first_name', $name)->set('last_name', 'TestPatient')->set('birthdate', '1995-02-14')
            ->set('address', 'Alabang, Muntinlupa City')->set('contact_number', '09171234567')
            ->set('emergency_contact_first_name', 'Jose')->set('emergency_contact_last_name', 'Santos')
            ->call('savePatient')->assertHasNoErrors()->assertDispatched('patient-information-saved');
        $registeredIds[] = $form->get('registeredPatientId');
        $directory->dispatch('patient-information-saved')->assertSet('paginators.page', 1);
        expect($directory->get('patients')->first()->patient_id)->toBe(end($registeredIds));
    }
    $expected = [$registeredIds[1], $registeredIds[0], $oldest->patient_id];
    $directory->call('$refresh');
    expect($directory->get('patients')->modelKeys())->toBe($expected)
        ->and(Livewire::actingAs($staff)->test(PatientTable::class)->get('patients')->modelKeys())->toBe($expected)
        ->and(PatientInformation::count())->toBe(3)
        ->and($oldest->fresh()->getAttributes())->toBe($before);
    $this->get(route('patients.index'))->assertOk()->assertSeeInOrder(['SecondRegistration', 'FirstRegistration']);
});

it('keeps registration ordering across pages regardless of IDs names registration dates or later edits', function () {
    $patients = collect();
    foreach (range(1, 12) as $number) {
        $patients->push(PatientInformation::factory()->create([
            'first_name' => 'Registration'.$number, 'last_name' => $number === 1 ? 'Zulu' : 'Alpha',
            'created_at' => Carbon::parse('2026-12-09 09:00:00')->subMinutes($number),
            'updated_at' => Carbon::parse('2026-12-09 09:00:00')->addMinutes($number),
            'registration_date' => '2020-01-01',
        ]));
    }
    $before = $patients->map(fn (PatientInformation $patient): array => $patient->fresh()->getAttributes())->all();
    $page = Livewire::actingAs(User::factory()->create())->test(PatientTable::class);
    expect($page->get('patients')->modelKeys())->toBe($patients->take(10)->pluck('patient_id')->all());
    $page->call('nextPage')->call('$refresh');
    expect($page->get('patients')->modelKeys())->toBe($patients->slice(10)->pluck('patient_id')->all());
    $page->call('previousPage');
    expect($page->get('patients')->modelKeys())->toBe($patients->take(10)->pluck('patient_id')->all())
        ->and($patients->map(fn (PatientInformation $patient): array => $patient->fresh()->getAttributes())->all())->toBe($before);
});

it('uses descending patient IDs to break identical registration timestamps', function () {
    $patients = PatientInformation::factory()->count(3)->create(['created_at' => '2026-12-09 09:00:00']);
    $page = Livewire::actingAs(User::factory()->create())->test(PatientTable::class);
    expect($page->get('patients')->modelKeys())->toBe($patients->reverse()->values()->modelKeys());
});

it('retains registration ordering and active filters when refreshing after a patient is saved', function () {
    $older = PatientInformation::factory()->create(['first_name' => 'MatchingPatient', 'sex' => 'Female', 'status' => 'Active', 'created_at' => '2026-12-08 09:00:00']);
    $newer = PatientInformation::factory()->create(['first_name' => 'MatchingPatient', 'sex' => 'Female', 'status' => 'Active', 'created_at' => '2026-12-09 09:00:00']);
    PatientInformation::factory()->create(['first_name' => 'MatchingPatient', 'sex' => 'Male', 'status' => 'Active']);
    PatientInformation::factory()->create(['first_name' => 'MatchingPatient', 'sex' => 'Female', 'status' => 'Inactive']);
    $page = Livewire::actingAs(User::factory()->create())->test(PatientTable::class)
        ->set('search', 'MatchingPatient')->set('recordStatus', 'Active')->set('sex', 'Female')->set('lastVisit', 'never');
    expect($page->get('patients')->modelKeys())->toBe([$newer->patient_id, $older->patient_id]);
    $page->call('setPage', 2)->dispatch('patient-information-saved')
        ->assertSet('paginators.page', 1)->assertSet('search', 'MatchingPatient')->assertSet('recordStatus', 'Active')
        ->assertSet('sex', 'Female')->assertSet('lastVisit', 'never');
    expect($page->get('patients')->modelKeys())->toBe([$newer->patient_id, $older->patient_id]);
});

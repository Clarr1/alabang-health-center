<?php

use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\User;
use Database\Factories\MedicalRecordFactory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    Vite::useHotFile(storage_path('framework/family-medical-tests.hot'));
});

it('lets medical viewers browse a family and open only that members medical history', function (string $role) {
    $family = Household::factory()->create(['label' => 'Santos Family']);
    $member = PatientInformation::factory()->create(['household_id' => $family->id, 'first_name' => 'Maria']);
    $sibling = PatientInformation::factory()->create(['household_id' => $family->id, 'first_name' => 'Jose']);
    $other = PatientInformation::factory()->create(['first_name' => 'Unrelated patient']);
    MedicalRecordFactory::new()->create(['patient_id' => $member->patient_id, 'diagnosis' => 'Member consultation']);
    MedicalRecordFactory::new()->create(['patient_id' => $sibling->patient_id, 'diagnosis' => 'Sibling consultation']);
    MedicalRecordFactory::new()->create(['patient_id' => $other->patient_id, 'diagnosis' => 'Unrelated private consultation']);
    $this->actingAs(User::factory()->create(['role' => $role]));
    $this->get(route('medical-records.index'))->assertOk()->assertSee('Family medical records')
        ->assertSeeHtml('href="'.route('medical-records.families.index').'"');
    $directory = $this->get(route('medical-records.families.index'))->assertOk()->assertSee($family->family_number)->assertSee('Santos Family');
    $familyPage = $this->get(route('medical-records.families.show', $family))->assertOk()
        ->assertSee('Family member medical records')->assertSee('Maria')->assertSee('Jose')
        ->assertDontSee('Unrelated patient')->assertSee('View medical history');
    $parameters = ['familyHouseholdId' => $family->id, 'record' => $member->patient_id];
    $familyPage->assertSeeHtml('href="'.route('medical-records.families.members.show', $parameters).'"');
    $memberPage = $this->get(route('medical-records.families.members.show', $parameters))->assertOk()
        ->assertSee('Member consultation')->assertDontSee('Sibling consultation')->assertDontSee('Unrelated private consultation')
        ->assertSee('Back to family medical records')->assertSeeHtml('href="'.route('medical-records.families.show', $family).'"');
    $this->get(route('medical-records.families.members.show', ['familyHouseholdId' => $family->id, 'record' => $other->patient_id]))->assertNotFound();
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        foreach (['family-medical-directory' => $directory, 'family-medical-members' => $familyPage, 'family-medical-member' => $memberPage] as $name => $page) {
            File::put(storage_path('app/private/form-interaction-'.$name.'.json'), json_encode(['html' => $page->getContent(), 'responses' => []], JSON_THROW_ON_ERROR));
        }
    }
})->with(['Admin', 'Doctor']);

it('keeps medical family pages restricted to existing medical access roles', function () {
    $family = Household::factory()->create();
    $member = PatientInformation::factory()->create(['household_id' => $family->id]);
    $urls = [route('medical-records.families.index'), route('medical-records.families.show', $family), route('medical-records.families.members.show', ['familyHouseholdId' => $family->id, 'record' => $member->patient_id])];
    foreach ($urls as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }
    $this->actingAs(User::factory()->create(['role' => 'Local Health Unit Staff']));
    foreach ($urls as $url) {
        $this->get($url)->assertForbidden();
    }
});

it('supports family search empty results and missing households', function () {
    $family = Household::factory()->create(['label' => 'Searchable Family']);
    Household::factory()->create(['label' => 'Different Family']);
    $this->actingAs(User::factory()->create(['role' => 'Doctor']))
        ->get(route('medical-records.families.index', ['search' => $family->family_number]))->assertOk()
        ->assertSee('Searchable Family')->assertDontSee('Different Family');
    $this->get(route('medical-records.families.index', ['search' => 'No matching family']))->assertOk()->assertSee('No households found.');
    $this->get(route('medical-records.families.show', 999999))->assertNotFound();
    $this->get(route('medical-records.families.show', $family))->assertOk()->assertSee('No registered members in this household.');
});

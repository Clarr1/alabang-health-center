<?php

use App\Models\PatientInformation;
use App\Models\User;
use Database\Factories\MedicalRecordFactory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;

it('uses the avatar matching the patients recorded sex', function (string $sex, string $avatar) {
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        Vite::useHotFile(storage_path('framework/form-fixtures.hot'));
    }
    $patient = PatientInformation::factory()->create(['sex' => $sex]);
    $response = $this->actingAs(User::factory()->create(['role' => 'Admin']))
        ->get(route('medical-records.show', $patient))->assertOk()
        ->assertSeeHtml('data-patient-avatar="'.$avatar.'"');
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        File::put(storage_path('app/private/form-interaction-patient-avatar-'.$avatar.'.json'), json_encode([
            'html' => $response->getContent(), 'responses' => [],
        ], JSON_THROW_ON_ERROR));
    }
})->with(['male' => ['Male', 'male'], 'female' => ['Female', 'female']]);

it('links to a separate complete history scoped to the selected patient', function (string $role) {
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        Vite::useHotFile(storage_path('framework/form-fixtures.hot'));
    }
    $this->actingAs(User::factory()->create(['role' => $role]));
    $older = MedicalRecordFactory::new()->create(['diagnosis' => 'Earlier patient consultation', 'consultation_date' => '2026-10-01']);
    $newer = MedicalRecordFactory::new()->create(['patient_id' => $older->patient_id, 'diagnosis' => 'Latest patient consultation', 'consultation_date' => '2026-11-01']);
    MedicalRecordFactory::new()->create(['diagnosis' => 'Another patient private consultation']);
    $historyUrl = route('medical-records.history', ['record' => $older->patient_id]);

    $overview = $this->get(route('medical-records.show', $older->patient_id))->assertOk()
        ->assertSee('View full medical history')->assertSeeHtml('href="'.$historyUrl.'"')
        ->assertSee('2 general check-ups')
        ->assertSeeHtml('id="consultation-title-'.$newer->getKey().'"')
        ->assertSeeHtml('id="consultation-title-'.$older->getKey().'"')
        ->assertDontSee('Another patient private consultation')
        ->assertSeeInOrder(['Supplementary addendums', 'View full medical history']);
    expect(substr_count($overview->getContent(), 'wire:key="consultation-row-'))->toBe(2);

    $response = $this->get($historyUrl)->assertOk()
        ->assertSee('Full medical history')->assertSee('Back to patient medical record')
        ->assertSeeInOrder(['Latest patient consultation', 'Earlier patient consultation'])
        ->assertDontSee('Another patient private consultation')->assertDontSee('View full medical history')
        ->assertDontSee('Demographic overview')->assertDontSee('Patient registration profile')
        ->assertSeeHtml('href="'.route('medical-records.show', $older->patient_id).'"')
        ->assertSeeHtml('href="'.route('medical-records.print', ['patient' => $older->patient_id, 'record' => $newer]).'"')
        ->assertSee('View original entry')->assertSee('Supplementary addendums');
    expect(substr_count($response->getContent(), 'wire:key="consultation-row-'))->toBe(2);

    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        File::put(storage_path('app/private/form-interaction-medical-history-overview.json'), json_encode([
            'html' => $overview->getContent(), 'responses' => [],
        ], JSON_THROW_ON_ERROR));
        File::put(storage_path('app/private/form-interaction-full-medical-history.json'), json_encode([
            'html' => $response->getContent(), 'responses' => [],
        ], JSON_THROW_ON_ERROR));
    }
})->with(['Admin', 'Doctor']);

it('shows an empty history for a patient without consultations', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']))
        ->get(route('medical-records.history', PatientInformation::factory()->create()))
        ->assertOk()->assertSee('0 general check-ups')->assertSee('No medical records found.');
});

it('requires authentication and existing medical record viewing permission', function () {
    $patient = PatientInformation::factory()->create();
    $this->get(route('medical-records.history', $patient))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create(['role' => 'Local Health Unit Staff']))
        ->get(route('medical-records.history', $patient))->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'Doctor', 'is_active' => false]))
        ->get(route('medical-records.history', $patient))->assertForbidden();
});

it('returns not found for an unknown patient', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']))
        ->get(route('medical-records.history', 999999))->assertNotFound();
});

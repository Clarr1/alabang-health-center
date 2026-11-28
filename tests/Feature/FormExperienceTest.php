<?php

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;

beforeEach(function () {
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        Vite::useHotFile(storage_path('framework/form-fixtures.hot'));
    }
});

it('renders persistent independently expandable sections and inline errors', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $content = Blade::render(<<<'BLADE'
<div>
    <form id="section-form" action="#" method="post">
        <x-form-progress title="Patient details" />
        <x-disclosure name="test-personal" :open="true" class="patient-card">
            <summary>Patient details</summary>
            <div class="mt-4"><label for="section-name" class="patient-label">Name *</label><input id="section-name" name="name" required class="patient-input w-full"></div>
            <x-disclosure name="test-contact" :open="true" class="mt-4">
                <summary>Contact details</summary>
                <div id="section-contact-field" class="mt-4"><label for="section-phone" class="patient-label">Phone *</label><input id="section-phone" name="phone" required class="patient-input w-full"></div>
            </x-disclosure>
        </x-disclosure>
        <div id="household-layout-fixture" class="patient-card mt-4">
            <p class="text-xs font-semibold">Selected Family Number: FN-0004</p>
            <label id="household-layout-toggle" class="patient-label mt-3"><input id="household-layout-checkbox" type="checkbox" class="mr-2 rounded">Update this household's shared information</label>
            <div class="mt-4"><label for="household-layout-relationship" class="patient-label">Relationship to household (Father, Mother, Child, etc.)</label><input id="household-layout-relationship" class="patient-input w-full"></div>
        </div>
        <x-disclosure name="test-notes" class="patient-card mt-4">
            <summary>Visit notes</summary>
            <div class="mt-4"><label for="section-notes" class="patient-label">Notes</label><textarea id="section-notes" name="notes" class="patient-input w-full"></textarea></div>
        </x-disclosure>
        <button type="submit" class="patient-button">Save</button>
    </form>
    <x-disclosure name="test-error" :reveal="true" class="patient-card mt-4">
        <summary>Validation example</summary>
        <x-input-error :messages="['Check this value.']" />
    </x-disclosure>
</div>
BLADE);
    expect($content)->toContain('form-section', 'wire:ignore.self', 'disclosure-test-contact', 'data-form-error', 'Check this value.');
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        File::ensureDirectoryExists(storage_path('app/private'));
        File::put(storage_path('app/private/form-interaction-sections.json'), json_encode([
            'html' => view('layouts.app', ['slot' => new HtmlString($content)])->render(),
            'responses' => [],
        ], JSON_THROW_ON_ERROR));
    }
});

it('shows the current workflow stage and only permits returning to earlier registration stages', function () {
    $content = Blade::render(<<<'BLADE'
<x-form-progress :steps="[1 => 'Information', 2 => 'Review', 3 => 'Save']" :current="2" action="goToRegistrationStep" label="Registration progress" />
BLADE);
    expect($content)->toContain('Registration progress', 'form-progress-number', 'aria-current="step"', 'goToRegistrationStep(1)')
        ->not->toContain('goToRegistrationStep(2)', 'goToRegistrationStep(3)');
});

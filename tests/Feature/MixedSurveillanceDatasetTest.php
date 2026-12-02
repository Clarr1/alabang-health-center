<?php

use App\Livewire\PatientInformationForm;
use App\Livewire\SyndromicSurveillance;
use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEngine;
use App\Services\SurveillanceTestDataset;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;

it('generates mixed counts with legitimate overlaps families real baselines and replay charts', function () {
    Queue::fake();
    Http::preventStrayRequests();
    config(['textbee.enabled' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    User::factory()->create(['role' => 'Doctor']);
    $administration = app(SurveillanceAdministration::class);
    foreach ([
        'Dengue-like' => ['Fever', 'Headache', 'Body Pain'],
        'Chickenpox-like' => ['Fever', 'Rash'],
        'Malaria-like' => ['Fever', 'Chills', 'Sweating'],
        'No-outbreak respiratory control' => ['Cough', 'Sore Throat'],
        'Background headache' => ['Headache'],
    ] as $name => $symptoms) {
        foreach ($symptoms as $symptom) {
            Symptom::firstOrCreate(['name' => $symptom], ['is_active' => true]);
        }
        $rule = $administration->saveDefinition([
            'name' => 'SEW TEST '.$name, 'description' => 'SIMULATED test rule', 'is_active' => true,
            'symptom_ids' => Symptom::whereIn('name', $symptoms)->pluck('id')->all(), 'minimum_matches' => count($symptoms),
            'applies_from' => now('Asia/Manila')->subWeeks(16)->toDateString(), 'rationale' => 'SIMULATED regression definition only.',
        ]);
        $administration->approve($rule->id);
    }
    $administration->saveSettings(array_replace(SurveillanceSetting::current(), ['settings_reviewed' => true]));
    $before = DB::table('surveillance_settings')->get()->toJson();
    $rules = DB::table('syndrome_rule_versions')->get()->toJson();
    $dataset = app(SurveillanceTestDataset::class);
    $report = $dataset->prepare(true);
    expect(array_column($report['summary'], 'actual_count'))->toBe([9, 9, 12, 15, 18])
        ->and(array_column($report['summary'], 'verification'))->toBe(array_fill(0, 5, 'Pass'))
        ->and(array_column($report['summary'], 'baseline_periods'))->toBe(array_fill(0, 5, 12))
        ->and($report['historical_consultations'])->toBe(900)
        ->and($report['recent_consultations'])->toBe(54)
        ->and(Household::count())->toBe(954)
        ->and(PatientInformation::whereNull('household_id')->count())->toBe(0)
        ->and(PatientInformation::whereNull('residence_verified_by')->count())->toBe(0)
        ->and($report['summary'][4]['outcome'])->toBe('Normal')
        ->and($report['summary'][2]['outcome'])->toBe('Alert')
        ->and(SurveillanceRun::where('is_replay', true)->count())->toBe(3);
    $patient = PatientInformation::firstOrFail();
    $form = app(PatientInformationForm::class);
    $form->birthdate = $patient->birthdate;
    $values = $patient->getAttributes();
    Validator::make($values, $form->rules())->validate();
    $alerts = SurveillanceAlert::count();
    app(SurveillanceEngine::class)->run('console');
    expect(SurveillanceAlert::count())->toBe($alerts)
        ->and(DB::table('surveillance_settings')->get()->toJson())->toBe($before)
        ->and(DB::table('syndrome_rule_versions')->get()->toJson())->toBe($rules)
        ->and(array_sum($report['verification_checks']))->toBe(0);
    Livewire::test(SyndromicSurveillance::class)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => count($charts['trend']['observed']) === 5 && count(array_unique($charts['trend']['observed'])) > 1)
        ->assertSee('Up to 24 saved checks');
    expect($dataset->dashboard()['server_rendered'])->toBeTrue();
    Http::assertNothingSent();
    $plan = $dataset->cleanup($report['batch']);
    expect($plan['dry_run'])->toBeTrue()->and($plan['households'])->toBe(954);
    $removed = $dataset->cleanup($report['batch'], true, preserveAccounts: true);
    File::delete($removed['backup']);
    expect(PatientInformation::count())->toBe(0)->and(Household::count())->toBe(0)->and(User::count())->toBe(2);
});

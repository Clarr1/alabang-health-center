<?php

use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\Symptom;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEmail;
use App\Services\SurveillanceEngine;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 14:30:00', 'UTC'));
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    Queue::fake();
    Http::preventStrayRequests();
    $this->rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'SEW TEST Dengue-like', 'description' => 'Fictional regression definition', 'is_active' => true,
        'symptom_ids' => Symptom::whereIn('name', ['Fever', 'Headache', 'Body Pain'])->pluck('id')->all(), 'minimum_matches' => 3,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'Isolated test-mode regression definition.',
    ]);
    app(SurveillanceAdministration::class)->approve($this->rule->id);
    config(['surveillance.test_mode' => true]);
});

/** @param array<string, mixed> $attributes */
function testModeEncounter(array $attributes = []): MedicalRecord
{
    $record = MedicalRecordFactory::new()->create(array_replace([
        'diagnosis' => 'SEW TEST Dengue-like', 'consultation_notes' => '', 'encounter_at' => now()->subHour(),
    ], $attributes));
    $record->patient->update(['surveillance_residence' => 'Alabang']);
    $symptoms = Symptom::whereIn('name', ['Fever', 'Headache', 'Body Pain'])->get();
    $record->symptoms()->attach($symptoms->mapWithKeys(fn (Symptom $symptom): array => [$symptom->id => ['symptom_name' => $symptom->name]])->all());

    return $record->fresh();
}

it('counts two new SEW Dengue-like encounters and labels their saved run as test data without a dashboard banner', function () {
    $first = testModeEncounter();
    $second = testModeEncounter();
    $run = app(SurveillanceEngine::class)->run('console');
    $result = $run->results()->sole();
    expect($run->status)->toBe('Completed')->and($run->eligible_cases)->toBe(2)
        ->and($run->settings['test_mode'])->toBeTrue()->and($result->observed)->toBe(2)
        ->and($result->calculation['eligibility_policy'])->toBe('synthetic-test-v1')
        ->and($result->cases()->pluck('medical_record_id')->sort()->values()->all())->toBe([$first->getKey(), $second->getKey()]);
    Livewire::test(SyndromicSurveillance::class)->assertDontSee('SEW TEST MODE')
        ->assertViewHas('results', fn ($results): bool => $results->sole()->observed === 2);
    Http::assertNothingSent();
});

it('excludes clinical encounters and out of scope synthetic encounters from test counts', function () {
    testModeEncounter();
    $clinical = testModeEncounter(['diagnosis' => 'Clinical assessment']);
    app(SurveillanceEligibility::class)->review($clinical, 'Clinical', 'Alabang', 'Independent clinical source and residency evidence reviewed.');
    $outside = testModeEncounter();
    $outside->patient->update(['surveillance_residence' => 'Outside Alabang']);
    expect(app(SurveillanceEngine::class)->run('console')->results()->sole()->observed)->toBe(1);
});

it('still requires matching structured symptoms and counts repeat visits in one episode once', function () {
    $first = testModeEncounter();
    testModeEncounter(['patient_id' => $first->patient_id, 'vital_signs_id' => $first->vital_signs_id]);
    $missingSymptoms = testModeEncounter();
    $missingSymptoms->symptoms()->detach();
    expect(app(SurveillanceEngine::class)->run('console')->results()->sole()->observed)->toBe(1);
});

it('counts a new diarrhea consultation in an isolated demo without a seeded record marker', function () {
    config(['surveillance.demo' => true]);
    $administration = app(SurveillanceAdministration::class);
    $symptom = Symptom::where('name', 'Diarrhea')->sole();
    $rule = $administration->saveDefinition([
        'name' => 'SIMULATED Gastrointestinal', 'description' => 'Fictional regression definition', 'is_active' => true,
        'symptom_ids' => [$symptom->id], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(),
        'rationale' => 'Isolated demo diarrhea consultation regression definition.',
    ]);
    $administration->approve($rule->id);
    $seeded = testModeEncounter(['consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST.']);
    $added = testModeEncounter(['diagnosis' => 'Acute gastroenteritis', 'consultation_notes' => null]);
    foreach ([$seeded, $added] as $record) {
        $record->symptoms()->sync([$symptom->id => ['symptom_name' => $symptom->name]]);
    }
    $connection = DB::connection();
    $originalDatabase = $connection->getDatabaseName();
    $connection->setDatabaseName('ahc_surveillance_demo_regression');
    try {
        $run = app(SurveillanceEngine::class)->run('console');
        expect($run->status)->toBe('Completed')
            ->and($run->results()->where('syndrome_category_id', $rule->syndrome_category_id)->sole()->observed)->toBe(2);
        config(['surveillance.test_mode' => false]);
        expect(app(SurveillanceEligibility::class)->decision($added)['reason'])->toBe('explicit_synthetic_source');
        expect(fn () => app(SurveillanceEligibility::class)->review($added, 'Clinical', 'Alabang', 'Demo consultations must remain synthetic when test mode is disabled.'))
            ->toThrow(ValidationException::class);
    } finally {
        $connection->setDatabaseName($originalDatabase);
    }
});

it('requires an isolated database and demo flag before treating unmarked consultations as synthetic', function (bool $demo, string $database) {
    config(['surveillance.demo' => $demo]);
    $record = testModeEncounter(['diagnosis' => 'Acute gastroenteritis', 'consultation_notes' => null]);
    $connection = DB::connection();
    $originalDatabase = $connection->getDatabaseName();
    $connection->setDatabaseName($database);
    try {
        expect(app(SurveillanceEligibility::class)->decision($record)['eligible'])->toBeFalse();
    } finally {
        $connection->setDatabaseName($originalDatabase);
    }
})->with([[true, 'alabang-health-center'], [false, 'ahc_surveillance_demo_regression']]);

it('keeps clinical counts and trends separate when test mode is turned off', function () {
    testModeEncounter();
    $testRun = app(SurveillanceEngine::class)->run('console');
    config(['surveillance.test_mode' => false]);
    Livewire::test(SyndromicSurveillance::class)->assertDontSee('SEW TEST MODE')->assertViewHas('latest', null);
    $clinicalRun = app(SurveillanceEngine::class)->run('console');
    expect($clinicalRun->results()->sole()->observed)->toBe(0);
    Livewire::test(SyndromicSurveillance::class)
        ->assertViewHas('latest', fn ($run): bool => $run->id === $clinicalRun->id)
        ->assertViewHas('trendPoints', fn ($points): bool => $points->every(fn ($point): bool => $point->surveillance_run_id === $clinicalRun->id));
    config(['surveillance.test_mode' => true]);
    Livewire::test(SyndromicSurveillance::class)
        ->assertViewHas('latest', fn ($run): bool => $run->id === $testRun->id)
        ->assertViewHas('trendPoints', fn ($points): bool => $points->every(fn ($point): bool => $point->surveillance_run_id === $testRun->id));
});

it('does not let a clinical run delay the first scheduled test detection', function () {
    testModeEncounter();
    config(['surveillance.test_mode' => false]);
    app(SurveillanceEngine::class)->run('console');
    config(['surveillance.test_mode' => true]);
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::forCurrentMode()->sole()->results()->sole()->observed)->toBe(1);
});

it('ignores test mode in production', function () {
    $record = testModeEncounter();
    app()->instance('env', 'production');
    expect(SurveillanceEligibility::isTestMode())->toBeFalse()
        ->and(app(SurveillanceEligibility::class)->decision($record)['eligible'])->toBeFalse();
});

it('recognizes integrated fictional visits only as synthetic data and prevents clinical attestation', function () {
    $record = testModeEncounter([
        'diagnosis' => 'Acute febrile illness',
        'consultation_notes' => 'FICTIONAL development record. Never use for patient care.',
    ]);
    $eligibility = app(SurveillanceEligibility::class);
    expect($eligibility->decision($record)['eligible'])->toBeTrue();
    config(['surveillance.test_mode' => false]);
    expect($eligibility->decision($record)['reason'])->toBe('explicit_synthetic_source');
    expect(fn () => $eligibility->review($record, 'Clinical', 'Alabang', 'Fictional development records must never receive a clinical attestation.'))
        ->toThrow(ValidationException::class);
    config(['surveillance.test_mode' => true]);
    app()->instance('env', 'production');
    expect(SurveillanceEligibility::isTestMode())->toBeFalse()
        ->and($eligibility->decision($record)['eligible'])->toBeFalse();
});

it('rejects emailing a saved test alert even after test mode is disabled', function () {
    testModeEncounter();
    $run = app(SurveillanceEngine::class)->run('console');
    $result = $run->results()->sole();
    $alert = SurveillanceAlert::create([
        'reference' => 'TEST-EMAIL', 'syndrome' => $result->syndrome_name, 'mode' => 'test', 'snapshot' => [],
        'peak_count' => $result->observed, 'first_detected_at' => now(), 'last_qualifying_at' => now(),
        'detected_at' => now(), 'surveillance_result_id' => $result->id, 'syndrome_category_id' => $result->syndrome_category_id,
    ]);
    config(['surveillance.test_mode' => false]);
    expect(fn () => app(SurveillanceEmail::class)->snapshot($alert))->toThrow(HttpException::class, 'Test-mode alerts cannot be emailed');
    Http::assertNothingSent();
});

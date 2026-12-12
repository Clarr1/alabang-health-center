<?php

use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceRun;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEngine;
use App\Services\SurveillanceTestDataset;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 14:30:00', 'UTC'));
    config(['textbee.enabled' => false, 'surveillance.test_mode' => true]);
    Queue::fake();
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    User::factory()->create(['role' => 'Doctor']);
    foreach (['Febrile Syndrome' => 'Fever', 'Respiratory Syndrome' => 'Cough'] as $category => $symptom) {
        $rule = app(SurveillanceAdministration::class)->saveDefinition([
            'name' => $category, 'description' => 'Isolated graph fixture', 'is_active' => true,
            'symptom_ids' => [Symptom::where('name', $symptom)->value('id')], 'minimum_matches' => 1,
            'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'Isolated graph sample regression rule.',
        ]);
        app(SurveillanceAdministration::class)->approve($rule->id);
    }
});

it('creates marked samples in three real detection stages without changing definitions or duplicating the batch', function () {
    config(['textbee.enabled' => true]);
    $rules = DB::table('syndrome_rule_versions')->get()->toJson();
    $report = app(SurveillanceTestDataset::class)->addGraphSamples();
    expect($report['created_patients'])->toBe(7)
        ->and(array_column($report['stages'], 'counts'))->toBe([
            ['Febrile Syndrome' => 1, 'Respiratory Syndrome' => 1],
            ['Febrile Syndrome' => 2, 'Respiratory Syndrome' => 2],
            ['Febrile Syndrome' => 3, 'Respiratory Syndrome' => 4],
        ])->and($report['skipped_categories'])->toContain('Gastrointestinal Syndrome', 'Rash-Associated Syndrome')
        ->and(MedicalRecord::where('consultation_notes', 'SYNTHETIC SURVEILLANCE BATCH '.$report['batch'])->count())->toBe(7)
        ->and(PatientInformation::whereNotNull('contact_number')->count())->toBe(0)
        ->and(DB::table('syndrome_rule_versions')->get()->toJson())->toBe($rules);
    Livewire::test(SyndromicSurveillance::class)->assertDontSee('SEW TEST MODE')
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['comparison']['observed'] === [3, 4])
        ->assertViewHas('trendPoints', fn ($points): bool => $points->pluck('observed')->all() === [1, 2, 4]);
    expect(app(SurveillanceTestDataset::class)->addGraphSamples()['reused_existing_batch'])->toBeTrue()
        ->and(PatientInformation::count())->toBe(7)->and(SurveillanceRun::count())->toBe(3)
        ->and(config('textbee.enabled'))->toBeTrue();
    Http::assertNothingSent();
});

it('refuses graph samples outside test mode before writing patients', function () {
    config(['surveillance.test_mode' => false]);
    expect(fn () => app(SurveillanceTestDataset::class)->addGraphSamples())->toThrow(RuntimeException::class, 'SURVEILLANCE_TEST_MODE')
        ->and(PatientInformation::count())->toBe(0);
});

it('rolls back all samples when a detection stage cannot complete', function () {
    $this->mock(SurveillanceEngine::class)->shouldReceive('run')->once()->with('console')->andReturnUsing(fn (): SurveillanceRun => SurveillanceRun::create([
        'source' => 'console', 'status' => 'Skipped', 'window_start' => now()->subHours(48), 'window_end' => now(), 'settings' => [],
    ]));
    expect(fn () => app(SurveillanceTestDataset::class)->addGraphSamples())->toThrow(RuntimeException::class, 'rolled back')
        ->and(PatientInformation::count())->toBe(0)->and(MedicalRecord::count())->toBe(0)
        ->and(SurveillanceRun::count())->toBe(0)
        ->and(SurveillanceAudit::where('action', SurveillanceTestDataset::GRAPH_SAMPLE_ACTION)->count())->toBe(0);
});

it('adds normal-view sample records without changing clinical counts or approving missing rules', function () {
    config(['surveillance.test_mode' => false, 'textbee.enabled' => true]);
    SyndromeCategory::factory()->create(['name' => 'Gastrointestinal Syndrome', 'is_active' => true]);
    SyndromeCategory::factory()->create(['name' => 'Rash-Associated Syndrome', 'is_active' => true]);
    $rules = DB::table('syndrome_rule_versions')->get()->toJson();
    $report = app(SurveillanceTestDataset::class)->addSampleRecords();
    expect($report['created_patients'])->toBe(4)->and($report['created_medical_records'])->toBe(4)
        ->and(PatientInformation::where('first_name', 'SAMPLE PATIENT')->count())->toBe(4)
        ->and(MedicalRecord::where('diagnosis', 'like', 'FICTIONAL SAMPLE:%')->count())->toBe(4)
        ->and(DB::table('syndrome_rule_versions')->get()->toJson())->toBe($rules)
        ->and(config('textbee.enabled'))->toBeTrue()->and(config('surveillance.test_mode'))->toBeFalse();
    $run = app(SurveillanceEngine::class)->run('console');
    expect($run->eligible_cases)->toBe(0)->and($run->results()->sum('observed'))->toBe(0)
        ->and(app(SurveillanceTestDataset::class)->addSampleRecords()['reused_existing_batch'])->toBeTrue()
        ->and(MedicalRecord::count())->toBe(4);
    Http::assertNothingSent();
});

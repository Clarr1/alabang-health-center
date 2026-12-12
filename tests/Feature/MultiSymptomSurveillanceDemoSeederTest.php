<?php

use App\Models\MedicalRecord;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use App\Services\SurveillanceEngine;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Database\Seeders\MultiSymptomSurveillanceDemoSeeder;
use Database\Seeders\SurveillanceDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12T06:00:00Z'));
    config(['surveillance.test_mode' => true, 'surveillance.demo' => true]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
});

it('adds multi-symptom categories with usable history without changing existing definitions or duplicating fixtures', function () {
    $this->seed(SurveillanceDemoSeeder::class);
    $originalRules = SyndromeRuleVersion::orderBy('id')->get()->toJson();
    $originalRuleIds = SyndromeRuleVersion::pluck('id');
    $originalSettings = SurveillanceSetting::current();
    $originalRecords = MedicalRecord::orderBy('medical_record_id')->get()->toJson();
    $originalRecordIds = MedicalRecord::pluck('medical_record_id');

    $this->seed(MultiSymptomSurveillanceDemoSeeder::class);
    expect(SyndromeRuleVersion::whereIn('id', $originalRuleIds)->orderBy('id')->get()->toJson())->toBe($originalRules)
        ->and(MedicalRecord::whereIn('medical_record_id', $originalRecordIds)->orderBy('medical_record_id')->get()->toJson())->toBe($originalRecords)
        ->and(SurveillanceSetting::current())->toBe($originalSettings);
    $manifest = SurveillanceAudit::where('action', MultiSymptomSurveillanceDemoSeeder::MARKER)->sole()->details;
    expect($manifest['weeks'])->toBe(15)->and($manifest['rule_ids'])->toHaveCount(3);
    $recordCount = MedicalRecord::count();
    $this->seed(MultiSymptomSurveillanceDemoSeeder::class);
    expect(MedicalRecord::count())->toBe($recordCount)
        ->and(SurveillanceAudit::where('action', MultiSymptomSurveillanceDemoSeeder::MARKER)->count())->toBe(1);

    foreach ([3, 2, 1, 0] as $weeksAgo) {
        $run = $weeksAgo === 0 ? app(SurveillanceEngine::class)->run('console')
            : app(SurveillanceEngine::class)->run('console', CarbonImmutable::now('UTC')->subWeeks($weeksAgo));
        expect($run->status)->toBe('Completed');
        foreach (MultiSymptomSurveillanceDemoSeeder::DEFINITIONS as $name => $definition) {
            $result = $run->results()->where('syndrome_name', $name)->sole();
            expect($result->expected)->toBeGreaterThan(0)
                ->and($result->outcome)->not->toBe('Insufficient Data')
                ->and(count($result->calculation['baseline_periods']))->toBe(12)
                ->and($result->observed)->toBe($weeksAgo === 0 ? $definition['current_cases'] : 1 + $weeksAgo % 2);
        }
    }

    foreach (MultiSymptomSurveillanceDemoSeeder::DEFINITIONS as $name => $definition) {
        $category = SyndromeCategory::where('name', $name)->sole();
        $rule = $category->rules()->with('symptoms')->sole();
        expect($rule->minimum_matches)->toBe(count($definition['symptoms']));
        $partial = MedicalRecordFactory::new()->create(['encounter_at' => now()->subHour()]);
        $partial->symptoms()->attach($rule->symptoms->take($rule->minimum_matches - 1)->mapWithKeys(
            fn ($symptom): array => [$symptom->id => ['symptom_name' => $symptom->name]]
        )->all());
        expect(app(SyndromeClassifier::class)->classify($partial, collect([$category]))->sole()->matches)->toBeFalse();
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

it('rejects multi-symptom fixtures outside an explicitly isolated demo', function (bool $demo, bool $testMode, string $database, string $environment) {
    config(['surveillance.demo' => $demo, 'surveillance.test_mode' => $testMode]);
    app()->instance('env', $environment);
    $connection = DB::connection();
    $originalDatabase = $connection->getDatabaseName();
    $connection->setDatabaseName($database);
    try {
        expect(fn () => app(MultiSymptomSurveillanceDemoSeeder::class)->run())
            ->toThrow(RuntimeException::class, 'isolated demo database');
    } finally {
        $connection->setDatabaseName($originalDatabase);
    }
    expect(MedicalRecord::count())->toBe(0)->and(SyndromeCategory::count())->toBe(0);
})->with([
    [false, true, 'ahc_surveillance_demo_regression', 'testing'],
    [true, false, 'ahc_surveillance_demo_regression', 'testing'],
    [true, true, 'alabang-health-center', 'testing'],
    [true, true, 'ahc_surveillance_demo_regression', 'production'],
]);

it('rolls back new definitions and visits when fixture creation fails', function () {
    $this->seed(SurveillanceDemoSeeder::class);
    $recordCount = MedicalRecord::count();
    $ruleCount = SyndromeRuleVersion::count();
    $runCount = SurveillanceRun::count();
    DB::statement("CREATE TRIGGER fail_multi_symptom_fixture BEFORE INSERT ON medical_records BEGIN SELECT RAISE(ABORT, 'Simulated fixture failure'); END");
    expect(fn () => $this->seed(MultiSymptomSurveillanceDemoSeeder::class))->toThrow(QueryException::class);
    expect(MedicalRecord::count())->toBe($recordCount)->and(SyndromeRuleVersion::count())->toBe($ruleCount)
        ->and(SurveillanceRun::count())->toBe($runCount)
        ->and(SurveillanceAudit::where('action', MultiSymptomSurveillanceDemoSeeder::MARKER)->exists())->toBeFalse();
});

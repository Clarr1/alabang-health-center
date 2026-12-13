<?php

use App\Models\MedicalRecord;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceSetting;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use App\Services\SurveillanceEngine;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Database\Seeders\AdditionalMultiSymptomSurveillanceDemoSeeder;
use Database\Seeders\MultiSymptomSurveillanceDemoSeeder;
use Database\Seeders\SurveillanceDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-13T06:00:00Z'));
    config(['surveillance.test_mode' => true, 'surveillance.demo' => true]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
});

it('adds five categories with eight current cases each and complete historical baselines while preserving existing data', function () {
    $this->seed([SurveillanceDemoSeeder::class, MultiSymptomSurveillanceDemoSeeder::class]);
    $originalRules = SyndromeRuleVersion::orderBy('id')->get();
    $originalRecords = MedicalRecord::orderBy('medical_record_id')->get();
    $originalSettings = SurveillanceSetting::current();

    $this->seed(AdditionalMultiSymptomSurveillanceDemoSeeder::class);

    expect(SyndromeRuleVersion::whereIn('id', $originalRules->modelKeys())->orderBy('id')->get()->toJson())->toBe($originalRules->toJson())
        ->and(MedicalRecord::whereIn('medical_record_id', $originalRecords->modelKeys())->orderBy('medical_record_id')->get()->toJson())->toBe($originalRecords->toJson())
        ->and(SurveillanceSetting::current())->toBe($originalSettings);
    $manifest = SurveillanceAudit::where('action', AdditionalMultiSymptomSurveillanceDemoSeeder::MARKER)->sole()->details;
    expect($manifest['weeks'])->toBe(15)->and($manifest['rule_ids'])->toHaveCount(5)
        ->and(SyndromeCategory::whereIn('name', array_keys(MultiSymptomSurveillanceDemoSeeder::DEFINITIONS + AdditionalMultiSymptomSurveillanceDemoSeeder::DEFINITIONS))->count())->toBe(8);

    $recordCount = MedicalRecord::count();
    $ruleCount = SyndromeRuleVersion::count();
    $this->seed(AdditionalMultiSymptomSurveillanceDemoSeeder::class);
    expect(MedicalRecord::count())->toBe($recordCount)->and(SyndromeRuleVersion::count())->toBe($ruleCount)
        ->and(SurveillanceAudit::where('action', AdditionalMultiSymptomSurveillanceDemoSeeder::MARKER)->count())->toBe(1);

    foreach ([3, 2, 1, 0] as $weeksAgo) {
        $run = app(SurveillanceEngine::class)->run('console', $weeksAgo === 0 ? null : CarbonImmutable::now('UTC')->subWeeks($weeksAgo));
        expect($run->status)->toBe('Completed');
        foreach (AdditionalMultiSymptomSurveillanceDemoSeeder::DEFINITIONS as $name => $definition) {
            $result = $run->results()->where('syndrome_name', $name)->sole();
            $expectedObserved = $weeksAgo === 0 ? 8 : 1 + $weeksAgo % 2;
            if ($name === 'SIMULATED Febrile Body Pain') {
                $expectedObserved += $weeksAgo === 0 ? 2 : 1 + $weeksAgo % 2;
            }
            expect($result->expected)->toBeGreaterThan(0)
                ->and($result->outcome)->not->toBe('Insufficient Data')
                ->and($result->calculation['baseline_periods'])->toHaveCount(12)
                ->and($result->observed)->toBe($expectedObserved);
        }
    }

    foreach (AdditionalMultiSymptomSurveillanceDemoSeeder::DEFINITIONS as $name => $definition) {
        $category = SyndromeCategory::where('name', $name)->sole();
        $rule = $category->rules()->with('symptoms')->sole();
        expect($rule->minimum_matches)->toBe(count($definition['symptoms']))->toBeGreaterThanOrEqual(2);
        $records = MedicalRecord::whereIn('medical_record_id', $manifest['record_ids'])
            ->whereHas('symptoms', fn ($query) => $query->where('name', $definition['symptoms'][0]))
            ->whereHas('symptoms', fn ($query) => $query->where('name', $definition['symptoms'][1]))
            ->with('symptoms')->get();
        expect($records)->toHaveCount(31);
        foreach ($records as $record) {
            expect($record->symptoms->pluck('name')->sort()->values()->all())->toBe(collect($definition['symptoms'])->sort()->values()->all());
        }
        $partial = MedicalRecordFactory::new()->create(['encounter_at' => now()->subHour()]);
        $partial->symptoms()->attach($rule->symptoms->first()->id, ['symptom_name' => $rule->symptoms->first()->name]);
        expect(app(SyndromeClassifier::class)->classify($partial, collect([$category]))->sole()->matches)->toBeFalse();
    }
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

it('rejects additional fixtures outside an isolated demo', function () {
    config(['surveillance.demo' => false]);
    expect(fn () => $this->seed(AdditionalMultiSymptomSurveillanceDemoSeeder::class))
        ->toThrow(RuntimeException::class, 'isolated demo database');
    expect(MedicalRecord::count())->toBe(0)->and(SyndromeCategory::count())->toBe(0);
});

it('rolls back the additional categories and visits if fixture creation fails', function () {
    $this->seed(SurveillanceDemoSeeder::class);
    $recordCount = MedicalRecord::count();
    $ruleCount = SyndromeRuleVersion::count();
    DB::statement("CREATE TRIGGER fail_additional_multi_symptom_fixture BEFORE INSERT ON medical_records BEGIN SELECT RAISE(ABORT, 'Simulated fixture failure'); END");
    expect(fn () => $this->seed(AdditionalMultiSymptomSurveillanceDemoSeeder::class))->toThrow(QueryException::class);
    expect(MedicalRecord::count())->toBe($recordCount)->and(SyndromeRuleVersion::count())->toBe($ruleCount)
        ->and(SurveillanceAudit::where('action', AdditionalMultiSymptomSurveillanceDemoSeeder::MARKER)->exists())->toBeFalse();
});

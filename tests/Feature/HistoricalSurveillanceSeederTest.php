<?php

use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceSetting;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEngine;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HistoricalSurveillanceSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11T06:00:00Z'));
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
});

it('adds twelve stable weeks for the same patients while preserving original visits rules and surveillance history', function () {
    config(['surveillance.test_mode' => true]);
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::where('email', 'admin@gmail.com')->sole());
    $category = SyndromeCategory::firstOrFail();
    app(SurveillanceAdministration::class)->approve($category->rules()->sole()->getKey());
    app(SurveillanceAdministration::class)->toggle($category->getKey());
    $this->travel(2)->minutes();
    app(SurveillanceEngine::class)->run('console');
    $snapshots = [];
    foreach (['patient_information', 'syndrome_categories', 'surveillance_settings', 'surveillance_runs', 'surveillance_results', 'surveillance_classifications', 'surveillance_alerts'] as $table) {
        $snapshots[$table] = DB::table($table)->get()->toJson();
    }
    $originalVisits = MedicalRecord::with('symptoms')->orderBy('medical_record_id')->get()->toJson();
    $originalRules = SyndromeRuleVersion::orderBy('id')->get()->toJson();
    $this->seed(HistoricalSurveillanceSeeder::class);
    $manifest = SurveillanceAudit::where('action', HistoricalSurveillanceSeeder::MARKER)->sole()->details;
    expect(PatientInformation::count())->toBe(25)->and(Queue::count())->toBe(325)
        ->and(VitalSign::count())->toBe(325)->and(MedicalRecord::count())->toBe(325)
        ->and(SyndromeCategory::count())->toBe(10)->and(SyndromeRuleVersion::count())->toBe(20)
        ->and($manifest['record_ids'])->toHaveCount(300)->and($manifest['draft_rule_ids'])->toHaveCount(10)
        ->and(MedicalRecord::whereNotIn('medical_record_id', $manifest['record_ids'])->with('symptoms')->orderBy('medical_record_id')->get()->toJson())->toBe($originalVisits)
        ->and(SyndromeRuleVersion::whereNotIn('id', $manifest['draft_rule_ids'])->orderBy('id')->get()->toJson())->toBe($originalRules);
    foreach ($snapshots as $table => $snapshot) {
        expect(DB::table($table)->get()->toJson())->toBe($snapshot);
    }
    foreach (SyndromeRuleVersion::whereIn('id', $manifest['draft_rule_ids'])->with('symptoms')->get() as $rule) {
        $source = SyndromeRuleVersion::where('syndrome_category_id', $rule->syndrome_category_id)->where('version', $rule->version - 1)->with('symptoms')->sole();
        expect($rule->approved_at)->toBeNull()->and($rule->approved_by)->toBeNull()
            ->and($rule->applies_from->timezone('Asia/Manila')->toDateString())->toBe(HistoricalSurveillanceSeeder::EFFECTIVE_FROM)
            ->and($rule->minimum_matches)->toBe($source->minimum_matches)
            ->and($rule->symptoms->modelKeys())->toBe($source->symptoms->modelKeys());
    }
    $classifier = app(SyndromeClassifier::class);
    foreach (MedicalRecord::whereIn('medical_record_id', $manifest['record_ids'])->with('patient', 'queue', 'vitalSign', 'symptoms')->get() as $record) {
        expect($classifier->isValid($record))->toBeTrue()->and($record->symptoms)->not->toBeEmpty()
            ->and($record->queue->service)->toBe(Queue::CONSULTATION_SERVICE)
            ->and($record->handled_by)->toBe($record->queue->consulting_doctor_id)
            ->and($record->vitalSign->recorded_at->lessThanOrEqualTo($record->created_at))->toBeTrue()
            ->and($record->created_at->lessThanOrEqualTo($record->queue->completed_at))->toBeTrue()
            ->and(app(SurveillanceEligibility::class)->decision($record)['eligible'])->toBeTrue();
    }
    $rerunSnapshots = [];
    foreach (['patient_information', 'queues', 'queue_days', 'vital_signs', 'medical_records', 'medical_record_symptoms', 'syndrome_rule_versions', 'syndrome_rule_symptoms', 'surveillance_events', 'surveillance_classifications'] as $table) {
        $rerunSnapshots[$table] = DB::table($table)->get()->toJson();
    }
    $this->travel(1)->days();
    $this->seed([HistoricalSurveillanceSeeder::class, DatabaseSeeder::class]);
    foreach ($rerunSnapshots as $table => $snapshot) {
        expect(DB::table($table)->get()->toJson())->toBe($snapshot);
    }
    expect(DB::select('PRAGMA foreign_key_check'))->toBe([]);
    Http::assertNothingSent();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

it('evaluates a normal historical window and detects a current test surge after explicit approval without changing thresholds', function () {
    config(['surveillance.test_mode' => true]);
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::where('email', 'admin@gmail.com')->sole());
    $administration = app(SurveillanceAdministration::class);
    foreach (SyndromeCategory::all() as $category) {
        $administration->approve($category->rules()->sole()->getKey());
        $administration->toggle($category->getKey());
    }
    $this->travel(2)->minutes();
    $originalRun = app(SurveillanceEngine::class)->run('console');
    $originalCounts = $originalRun->results->pluck('observed', 'syndrome_category_id')->all();
    $originalClassifications = DB::table('surveillance_classifications')->get();
    $this->seed(HistoricalSurveillanceSeeder::class);
    foreach (SyndromeCategory::all() as $category) {
        $administration->approve($category->rules()->latest('version')->firstOrFail()->getKey());
    }
    $settings = SurveillanceSetting::current();
    $administration->saveSettings(array_replace($settings, ['settings_reviewed' => true]));
    $anchor = CarbonImmutable::parse(SurveillanceAudit::where('action', HistoricalSurveillanceSeeder::MARKER)->sole()->details['anchor']);
    $normal = app(SurveillanceEngine::class)->run('console', $anchor->subWeek());
    foreach ($normal->results as $result) {
        expect($result->outcome)->toBe('Normal')->and(count($result->calculation['baseline_periods']))->toBe(11)
            ->and($result->expected)->not->toBeNull();
    }
    $this->travel(2)->minutes();
    $surge = app(SurveillanceEngine::class)->run('console');
    expect($surge->status)->toBe('Completed')->and($surge->eligible_cases)->toBe(25)
        ->and($surge->results->pluck('observed', 'syndrome_category_id')->all())->toBe($originalCounts)
        ->and(DB::table('surveillance_classifications')->whereIn('id', $originalClassifications->pluck('id'))->get()->toJson())->toBe($originalClassifications->toJson())
        ->and($surge->results->where('outcome', 'Alert')->count())->toBeGreaterThan(0);
    foreach ($surge->results as $result) {
        expect(count($result->calculation['baseline_periods']))->toBe(12)
            ->and($result->expected)->not->toBeNull()->and($result->outcome)->not->toBe('Insufficient Data');
    }
    expect(SurveillanceSetting::current())->toBe(array_replace($settings, ['settings_reviewed' => true]));
    foreach ($surge->results->where('outcome', 'Alert') as $result) {
        expect(SurveillanceAlert::where('surveillance_result_id', $result->getKey())->sole()->mode)->toBe('test');
    }
    config(['surveillance.test_mode' => false]);
    $clinical = app(SurveillanceEngine::class)->run('console');
    expect($clinical->eligible_cases)->toBe(0)->and($clinical->results->sum('observed'))->toBe(0);
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

it('rolls back the historical batch when saving an encounter fails', function () {
    config(['surveillance.test_mode' => true]);
    $this->seed(DatabaseSeeder::class);
    MedicalRecord::creating(function (MedicalRecord $record): void {
        if (str_starts_with($record->consultation_notes, HistoricalSurveillanceSeeder::RECORD_PREFIX)) {
            throw new RuntimeException('Simulated historical encounter failure');
        }
    });
    expect(fn () => $this->seed(HistoricalSurveillanceSeeder::class))->toThrow(RuntimeException::class, 'Simulated historical encounter failure');
    expect(Queue::count())->toBe(25)->and(VitalSign::count())->toBe(25)->and(MedicalRecord::count())->toBe(25)
        ->and(SyndromeRuleVersion::count())->toBe(10)->and(SurveillanceAudit::where('action', HistoricalSurveillanceSeeder::MARKER)->exists())->toBeFalse();
});

it('requires explicit local test mode before writing historical data', function (string $environment, bool $testMode) {
    config(['surveillance.test_mode' => $testMode]);
    app()->instance('env', $environment);
    expect(fn () => app(HistoricalSurveillanceSeeder::class)->run())->toThrow(RuntimeException::class, 'SURVEILLANCE_TEST_MODE=true');
    expect(MedicalRecord::count())->toBe(0)->and(SyndromeRuleVersion::count())->toBe(0);
})->with([['testing', false], ['production', true]]);

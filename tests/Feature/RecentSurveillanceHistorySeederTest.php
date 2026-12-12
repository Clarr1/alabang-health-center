<?php

use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEngine;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RecentSurveillanceHistorySeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11T06:00:00Z'));
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
});

function prepareRecentHistoryFixture(): SurveillanceRun
{
    config(['surveillance.test_mode' => true]);
    test()->seed(DatabaseSeeder::class);
    test()->actingAs(User::where('email', 'admin@gmail.com')->sole());
    $category = SyndromeCategory::where('name', 'Dengue-like Syndrome')->sole();
    $rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => $category->name, 'description' => $category->description, 'is_active' => true,
        'symptom_ids' => $category->rules()->sole()->symptoms->modelKeys(), 'minimum_matches' => 1,
        'applies_from' => '2026-09-01', 'rationale' => 'Test-only explicit approval of existing mapping for past fictional encounters.',
    ], $category->getKey());
    app(SurveillanceAdministration::class)->approve($rule->getKey());
    test()->travel(2)->minutes();

    return app(SurveillanceEngine::class)->run('console');
}

it('creates five past days and visible calculated replay points without changing patients rules or saved observations', function () {
    $ordinary = prepareRecentHistoryFixture();
    $originalRecordIds = MedicalRecord::pluck('medical_record_id');
    $originalRecords = MedicalRecord::with('symptoms')->get()->toJson();
    $snapshots = [];
    foreach (['patient_information', 'syndrome_categories', 'syndrome_rule_versions', 'syndrome_rule_symptoms', 'surveillance_settings', 'surveillance_results'] as $table) {
        $snapshots[$table] = DB::table($table)->get()->toJson();
    }
    $this->seed(RecentSurveillanceHistorySeeder::class);
    $manifest = SurveillanceAudit::where('action', RecentSurveillanceHistorySeeder::MARKER)->sole()->details;
    expect(PatientInformation::count())->toBe(25)->and(Queue::count())->toBe(150)
        ->and(VitalSign::count())->toBe(150)->and(MedicalRecord::count())->toBe(150)
        ->and($manifest['record_ids'])->toHaveCount(125)->and($manifest['run_ids'])->toHaveCount(5)
        ->and(MedicalRecord::whereKey($originalRecordIds)->with('symptoms')->get()->toJson())->toBe($originalRecords)
        ->and(SurveillanceAlert::count())->toBe(0);
    foreach ($snapshots as $table => $snapshot) {
        $query = DB::table($table);
        if ($table === 'surveillance_results') {
            $query->where('surveillance_run_id', $ordinary->getKey());
        }
        expect($query->get()->toJson())->toBe($snapshot);
    }
    $replays = SurveillanceRun::whereKey($manifest['run_ids'])->orderBy('window_end')->with('results')->get();
    expect($replays->map(fn ($run): int => $run->results->sole()->observed)->all())->toBe([1, 3, 5, 7, 9])
        ->and($replays->map(fn ($run): string => $run->window_end->timezone('Asia/Manila')->toDateString())->all())
        ->toBe(['2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10']);
    foreach ($replays as $run) {
        expect($run->status)->toBe('Completed')->and($run->is_replay)->toBeTrue()
            ->and($run->created_at->greaterThan($run->window_end))->toBeTrue();
    }
    foreach (MedicalRecord::whereKey($manifest['record_ids'])->with('queue', 'vitalSign', 'symptoms')->get() as $record) {
        expect(app(SyndromeClassifier::class)->isValid($record))->toBeTrue()->and($record->symptoms)->not->toBeEmpty();
    }
    Livewire::test(SyndromicSurveillance::class)
        ->assertDontSee('Test-mode trends include historical replays')
        ->assertViewHas('latest', fn ($run): bool => $run->getKey() === $ordinary->getKey())
        ->assertViewHas('overviewCharts', fn (array $charts): bool => count(array_filter($charts['trend']['labels'], fn (string $label): bool => str_contains($label, '(replay)'))) === 5)
        ->assertViewHas('trendPoints', fn ($points): bool => $points->whereIn('surveillance_run_id', $manifest['run_ids'])->count() === 5);
    $repeatSnapshots = [];
    foreach (['queues', 'queue_days', 'vital_signs', 'medical_records', 'medical_record_symptoms', 'surveillance_runs', 'surveillance_results', 'surveillance_classifications', 'surveillance_events'] as $table) {
        $repeatSnapshots[$table] = DB::table($table)->get()->toJson();
    }
    $this->travel(1)->days();
    $this->seed(RecentSurveillanceHistorySeeder::class);
    foreach ($repeatSnapshots as $table => $snapshot) {
        expect(DB::table($table)->get()->toJson())->toBe($snapshot);
    }
    config(['surveillance.test_mode' => false]);
    Livewire::test(SyndromicSurveillance::class)->assertDontSee('Test-mode trends include historical replays')
        ->assertViewHas('trendPoints', fn ($points): bool => $points->isEmpty());
    expect(DB::select('PRAGMA foreign_key_check'))->toBe([]);
    Http::assertNothingSent();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

it('rolls back encounters and replay results if detection is busy', function () {
    prepareRecentHistoryFixture();
    $lock = Cache::lock('syndromic-surveillance-detection', 3600);
    $lock->get();
    try {
        expect(fn () => $this->seed(RecentSurveillanceHistorySeeder::class))->toThrow(RuntimeException::class, 'rolled back');
    } finally {
        $lock->release();
    }
    expect(MedicalRecord::count())->toBe(25)->and(Queue::count())->toBe(25)->and(VitalSign::count())->toBe(25)
        ->and(SurveillanceRun::count())->toBe(1)->and(SurveillanceAudit::where('action', RecentSurveillanceHistorySeeder::MARKER)->exists())->toBeFalse();
});

it('rejects recent histories when approved definitions do not cover their dates', function () {
    config(['surveillance.test_mode' => true]);
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::where('email', 'admin@gmail.com')->sole());
    $category = SyndromeCategory::where('name', 'Dengue-like Syndrome')->sole();
    app(SurveillanceAdministration::class)->approve($category->rules()->sole()->getKey());
    app(SurveillanceAdministration::class)->toggle($category->getKey());
    expect(fn () => $this->seed(RecentSurveillanceHistorySeeder::class))->toThrow(RuntimeException::class, 'covering the past five days');
    expect(MedicalRecord::count())->toBe(25)->and(SurveillanceRun::count())->toBe(0);
});

it('requires local test mode for the five-day fixture', function (string $environment, bool $enabled) {
    config(['surveillance.test_mode' => $enabled]);
    app()->instance('env', $environment);
    expect(fn () => app(RecentSurveillanceHistorySeeder::class)->run())->toThrow(RuntimeException::class, 'SURVEILLANCE_TEST_MODE=true');
    expect(MedicalRecord::count())->toBe(0)->and(SurveillanceRun::count())->toBe(0);
})->with([['testing', false], ['production', true]]);

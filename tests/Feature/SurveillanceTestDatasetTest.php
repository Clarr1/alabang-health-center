<?php

use App\Jobs\SendSurveillanceSms;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEngine;
use App\Services\SurveillanceTestDataset;
use App\Services\SyndromeClassifier;
use Database\Factories\PatientInformationFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    config(['textbee.enabled' => false]);
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    User::factory()->create(['role' => 'Doctor']);
});

function approvedRealtimeFixtureCategories(): void
{
    $administration = app(SurveillanceAdministration::class);
    foreach (['Fever', 'Cough', 'Rash', 'Diarrhea', 'Headache'] as $name) {
        $rule = $administration->saveDefinition([
            'name' => 'SEW TEST Existing '.$name, 'description' => 'Isolated regression definition.', 'is_active' => true,
            'symptom_ids' => [Symptom::where('name', $name)->value('id')], 'minimum_matches' => 1,
            'applies_from' => now('Asia/Manila')->subWeeks(15)->toDateString(), 'rationale' => 'Approved regression fixture only.',
        ]);
        $administration->approve($rule->id);
    }
    $administration->saveSettings(array_replace(SurveillanceSetting::current(), ['settings_reviewed' => true]));
}

function approvedFourSyndromeFixtureCategories(): void
{
    $administration = app(SurveillanceAdministration::class);
    foreach ([
        'SEW TEST Malaria-like' => ['Fever', 'Headache'],
        'SEW TEST Chickenpox-like' => ['Fever', 'Rash'],
        'Respiratory Syndrome' => ['Sore Throat'],
        'SEW TEST No-outbreak respiratory control' => ['Cough', 'Sore Throat'],
    ] as $name => $symptoms) {
        $rule = $administration->saveDefinition([
            'name' => $name, 'description' => 'Isolated four-syndrome regression definition.', 'is_active' => true,
            'symptom_ids' => Symptom::whereIn('name', $symptoms)->pluck('id')->all(), 'minimum_matches' => count($symptoms),
            'applies_from' => now('Asia/Manila')->subWeeks(15)->toDateString(), 'rationale' => 'Approved regression fixture only.',
        ]);
        $administration->approve($rule->id);
    }
}

it('adds an idempotent four-syndrome batch using existing rules and counts legitimate overlap', function () {
    approvedFourSyndromeFixtureCategories();
    $genuine = PatientInformationFactory::new()->create();
    $originalPatient = $genuine->fresh()->getAttributes();
    $settings = SurveillanceSetting::current();
    $rules = DB::table('syndrome_rule_versions')->get()->toJson();
    $dataset = app(SurveillanceTestDataset::class);
    $report = $dataset->addFourSyndromeCases();
    $summary = collect($report['summary'])->keyBy('syndrome');

    expect($report['visits'])->toHaveCount(36)
        ->and(collect($report['visits'])->pluck('patient_id')->unique())->toHaveCount(36)
        ->and(collect($report['visits'])->countBy('intended_syndrome')->values()->all())->toBe([9, 9, 9, 9])
        ->and($summary['SEW TEST Malaria-like']['added_case_count'])->toBe(9)
        ->and($summary['SEW TEST Chickenpox-like']['added_case_count'])->toBe(9)
        ->and($summary['Respiratory Syndrome']['added_case_count'])->toBe(18)
        ->and($summary['SEW TEST No-outbreak respiratory control']['added_case_count'])->toBe(9)
        ->and($report['excluded_record_ids'])->toBe([])
        ->and($dataset->addFourSyndromeCases()['reused_existing_batch'])->toBeTrue()
        ->and(PatientInformation::count())->toBe(37)->and(MedicalRecord::count())->toBe(36)
        ->and(SurveillanceRun::count())->toBe(2)
        ->and($genuine->fresh()->getAttributes())->toBe($originalPatient)
        ->and(SurveillanceSetting::current())->toBe($settings)
        ->and(DB::table('syndrome_rule_versions')->get()->toJson())->toBe($rules);
    foreach (MedicalRecord::with('patient', 'queue', 'vitalSign')->get() as $record) {
        expect(app(SyndromeClassifier::class)->isValid($record))->toBeTrue()
            ->and($record->queue->status)->toBe('Completed')
            ->and($record->patient->residence_verified_at)->not->toBeNull()
            ->and($record->patient->residence_verified_by)->not->toBeNull();
    }
    Queue::assertNotPushed(SendSurveillanceSms::class);
    Http::assertNothingSent();
});

it('refuses a four-syndrome batch when a configured target is missing', function () {
    expect(fn () => app(SurveillanceTestDataset::class)->addFourSyndromeCases())
        ->toThrow(RuntimeException::class, 'All four named syndromes');
    expect(PatientInformation::count())->toBe(0)->and(SurveillanceRun::count())->toBe(0);
});

it('refuses a four-syndrome batch with SMS enabled', function () {
    config(['textbee.enabled' => true]);
    expect(fn () => app(SurveillanceTestDataset::class)->addFourSyndromeCases())
        ->toThrow(RuntimeException::class, 'TEXTBEE_ENABLED=false');
    expect(PatientInformation::count())->toBe(0);
});

it('rolls back a four-syndrome batch when detection cannot complete', function () {
    approvedFourSyndromeFixtureCategories();
    $detector = app(SurveillanceEngine::class);
    $engine = $this->mock(SurveillanceEngine::class);
    $engine->shouldReceive('run')->once()->with('console', null)->ordered()->andReturnUsing(fn (): SurveillanceRun => $detector->run('console'));
    $engine->shouldReceive('run')->once()->with('console', null)->ordered()->andReturnUsing(function (): SurveillanceRun {
        expect(PatientInformation::count())->toBe(36)->and(MedicalRecord::count())->toBe(36);

        return SurveillanceRun::create([
            'source' => 'console', 'status' => 'Skipped', 'is_replay' => false,
            'window_start' => now()->subHours(48), 'window_end' => now(), 'settings' => [],
        ]);
    });
    expect(fn () => app(SurveillanceTestDataset::class)->addFourSyndromeCases())
        ->toThrow(RuntimeException::class, 'Detection is busy');
    expect(PatientInformation::count())->toBe(0)->and(SurveillanceRun::count())->toBe(0)
        ->and(SurveillanceAudit::where('action', SurveillanceTestDataset::FOUR_SYNDROME_ACTION)->count())->toBe(0);
});

it('refuses generation with live SMS enabled and leaves all data unchanged', function () {
    config(['textbee.enabled' => true]);
    expect(fn () => app(SurveillanceTestDataset::class)->prepare())->toThrow(RuntimeException::class, 'TEXTBEE_ENABLED=false');
    expect(PatientInformation::count())->toBe(0);
});

it('reports insufficient existing definitions without inventing categories or changing settings', function () {
    $before = SurveillanceSetting::current();
    expect(fn () => app(SurveillanceTestDataset::class)->prepare())->toThrow(RuntimeException::class, 'Fewer than five');
    expect(SyndromeCategory::count())->toBe(0)->and(PatientInformation::count())->toBe(0)
        ->and(SurveillanceSetting::current())->toBe($before);
});

it('preserves the fixture and includes a completed tenth consultation at the next scheduled check', function () {
    approvedRealtimeFixtureCategories();
    $settings = SurveillanceSetting::current();
    $definitions = DB::table('syndrome_rule_versions')->get()->toJson();
    $dataset = app(SurveillanceTestDataset::class);
    $initial = $dataset->prepare();
    $storedManifest = SurveillanceAudit::where('action', SurveillanceTestDataset::ACTION)->firstOrFail()->details;
    expect(strlen(json_encode($storedManifest)))->toBeLessThan(64000)
        ->and($storedManifest)->toHaveKey('visits_gzip_base64');
    expect($initial['synthetic_patients'])->toBe(765)->and($initial['historical_consultations'])->toBe(720)
        ->and(array_column($initial['summary'], 'actual_count'))->toBe([9, 9, 9, 9, 9])
        ->and(array_column($initial['summary'], 'baseline_periods'))->toBe([12, 12, 12, 12, 12])
        ->and(SurveillanceAlert::count())->toBe(5)->and(SurveillanceSetting::current())->toBe($settings)
        ->and(DB::table('syndrome_rule_versions')->get()->toJson())->toBe($definitions);
    $saved = $dataset->live($initial['batch'], $initial['summary'][0]['category_id']);
    expect(SurveillanceRun::count())->toBe(1);
    Queue::assertNotPushed('App\\Jobs\\ProcessSurveillanceConsultation');
    expect(MedicalRecord::findOrFail($saved['saved_consultation']['record_id'])->classifications()->count())->toBe(5);
    $this->travel((int) SurveillanceSetting::current()['frequency_minutes'])->minutes();
    expect(app(SurveillanceEngine::class)->run('scheduled')->status)->toBe('Completed');
    $verified = $dataset->verify($initial['batch']);
    expect($verified['latest_source'])->toBe('scheduled')->and(array_column($verified['summary'], 'actual_count'))->toBe([10, 9, 9, 9, 9])
        ->and($verified['summary'][0]['outcome'])->toBe('Alert')->and(SurveillanceAlert::count())->toBe(5)
        ->and(SurveillanceRun::count())->toBe(2)->and($verified['live_consultations'])->toBe(1);
    expect($verified['verification_checks'])->toBe([
        'historical_cases_in_current_window' => 0, 'cases_outside_saved_window' => 0, 'duplicate_patient_syndrome_episodes' => 0,
    ]);
    Http::assertNothingSent();
});

it('defaults cleanup to a dry run and preserves genuine patients users rules and settings on explicit cleanup', function (bool $preserveAccounts) {
    approvedRealtimeFixtureCategories();
    $genuine = PatientInformationFactory::new()->create();
    $genuineAttributes = $genuine->fresh()->getAttributes();
    $settings = SurveillanceSetting::current();
    $users = User::count();
    $dataset = app(SurveillanceTestDataset::class);
    $initial = $dataset->prepare();
    $credentials = $dataset->browserAccounts($initial['batch']);
    $temporaryUsers = json_decode(File::get($credentials['credentials_file']), true);
    expect(array_column($temporaryUsers, 'role'))->toBe(['Admin', 'Doctor']);
    expect($dataset->browserAccounts($initial['batch'])['credentials_file'])->toBe($credentials['credentials_file'])
        ->and(User::count())->toBe($users + 2);
    $plan = $dataset->cleanup($initial['batch']);
    expect($plan['dry_run'])->toBeTrue()->and($plan['patients'])->toBe(765)->and(PatientInformation::count())->toBe(766);
    $removed = $dataset->cleanup($initial['batch'], true, preserveAccounts: $preserveAccounts);
    expect(PatientInformation::count())->toBe(1)->and(MedicalRecord::count())->toBe(0)
        ->and($genuine->fresh()->getAttributes())->toBe($genuineAttributes)->and(User::count())->toBe($users + 2)
        ->and(User::whereIn('user_id', array_column($temporaryUsers, 'user_id'))->where('is_active', true)->count())->toBe($preserveAccounts ? 2 : 0)
        ->and(SyndromeCategory::count())->toBe(5)->and(SurveillanceSetting::current())->toBe($settings)
        ->and(File::exists($removed['backup']))->toBeTrue();
    File::delete($removed['backup']);
    File::delete($credentials['credentials_file']);
})->with(['preserve existing test accounts' => true, 'retire batch test accounts' => false]);

it('rejects a cleanup manifest that contains an unmarked genuine patient', function () {
    $genuine = PatientInformationFactory::new()->create();
    SurveillanceAudit::create(['action' => SurveillanceTestDataset::ACTION, 'details' => [
        'batch' => 'tampered-fixture', 'database' => DB::connection()->getDatabaseName(),
        'visits' => [['patient_id' => $genuine->getKey()]],
    ]]);
    expect(fn () => app(SurveillanceTestDataset::class)->cleanup('tampered-fixture', true))
        ->toThrow(RuntimeException::class, 'unmarked patient IDs');
    expect($genuine->fresh())->not->toBeNull();
});

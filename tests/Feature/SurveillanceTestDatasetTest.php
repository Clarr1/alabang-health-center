<?php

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

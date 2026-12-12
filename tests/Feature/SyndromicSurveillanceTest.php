<?php

use App\Jobs\GenerateAlertExplanation;
use App\Jobs\SendSurveillanceSms;
use App\Livewire\DetectionSettings;
use App\Livewire\MedicalRecordsForm;
use App\Livewire\SurveillanceWarning;
use App\Livewire\SyndromeManagement;
use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceClassification;
use App\Models\SurveillanceResult;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEngine;
use App\Services\SurveillanceReview;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\PatientInformationFactory;
use Database\Factories\VitalSignFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue as QueueFacade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function simulatedSurveillanceRule(): SyndromeRuleVersion
{
    $admin = User::factory()->create(['role' => 'Admin']);
    test()->actingAs($admin);
    $rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'SIMULATED Febrile', 'description' => 'Test-only definition', 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Fever')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'SIMULATED definition for isolated automated tests only.',
    ]);
    app(SurveillanceAdministration::class)->approve($rule->id);

    return $rule->refresh();
}

function simulatedSurveillanceRecord(CarbonImmutable $time, string $symptom = 'Fever', array $attributes = []): MedicalRecord
{
    $patient = PatientInformationFactory::new()->create(['first_name' => 'SIMULATED', 'surveillance_residence' => 'Alabang']);
    $doctor = User::where('role', 'Doctor')->first() ?? User::factory()->create(['role' => 'Doctor']);
    $vital = VitalSignFactory::new()->create(['patient_id' => $patient->patient_id, 'recorded_by' => $doctor->user_id]);
    $record = MedicalRecordFactory::new()->create(array_merge([
        'vital_signs_id' => $vital->vital_id, 'handled_by' => $doctor->user_id,
        'patient_id' => $patient->patient_id, 'consultation_date' => $time->setTimezone('Asia/Manila')->toDateString(),
        'encounter_at' => $time, 'created_at' => $time, 'diagnosis' => 'SIMULATED clinician wording',
    ], $attributes));
    $catalog = Symptom::where('name', $symptom)->firstOrFail();
    $record->symptoms()->attach($catalog->id, ['symptom_name' => $catalog->name]);
    app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Isolated positive clinical eligibility fixture with independently supplied residency evidence.');

    return $record;
}

it('classifies approved structured symptoms once and preserves snapshots after rule changes', function () {
    $rule = simulatedSurveillanceRule();
    $record = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour());
    $classifier = app(SyndromeClassifier::class);
    expect($classifier->classify($record)->sole()->matches)->toBeTrue();
    $classifier->classify($record);
    expect(SurveillanceClassification::count())->toBe(1)->and($record->fresh()->diagnosis)->toBe('SIMULATED clinician wording');
    $second = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'SIMULATED Febrile', 'description' => null, 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Cough')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'SIMULATED revised definition for regression testing.',
    ], $rule->syndrome_category_id);
    app(SurveillanceAdministration::class)->approve($second->id);
    expect($classifier->classify($record)->sole()->syndrome_rule_version_id)->toBe($rule->id);
    $newRecord = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subMinutes(30));
    expect($classifier->classify($newRecord)->sole()->matches)->toBeFalse();
});

it('ignores free text unreviewed definitions and inactive categories', function () {
    $rule = simulatedSurveillanceRule();
    $unrelated = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour(), 'Cough', ['chief_complaint' => 'Fever fever fever']);
    expect(app(SyndromeClassifier::class)->classify($unrelated)->sole()->matches)->toBeFalse();
    SyndromeCategory::findOrFail($rule->syndrome_category_id)->update(['is_active' => false]);
    expect(app(SyndromeClassifier::class)->classify(simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour())))->toBeEmpty();
});

function simulatedSurveillanceBaseline(int $currentCount = 10, int $historicalCount = 1): SyndromeRuleVersion
{
    test()->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC'));
    $rule = simulatedSurveillanceRule();
    $settings = SurveillanceSetting::current();
    $settings['settings_reviewed'] = true;
    $settings['category_thresholds'] = [$rule->syndrome_category_id => 10];
    app(SurveillanceAdministration::class)->saveSettings($settings);
    for ($week = 1; $week <= 8; $week++) {
        for ($index = 0; $index < 5; $index++) {
            simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subWeeks($week)->subHours(2)->subMinutes($index), $index < $historicalCount ? 'Fever' : 'Cough');
        }
    }
    for ($index = 0; $index < max(5, $currentCount); $index++) {
        simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHours(2)->subMinutes($index), $index < $currentCount ? 'Fever' : 'Cough');
    }

    return $rule;
}

it('generates explainable internal alerts from historical episodes without external notifications and deduplicates reruns', function () {
    QueueFacade::fake([GenerateAlertExplanation::class]);
    Mail::fake();
    Notification::fake();
    Http::preventStrayRequests();
    Http::fake();
    simulatedSurveillanceBaseline();
    $warning = Livewire::test(SurveillanceWarning::class)->assertDontSee('Possible outbreak signal');
    $engine = app(SurveillanceEngine::class);
    $run = $engine->run();
    $result = $run->results()->sole();
    expect($run->status)->toBe('Completed')->and($run->eligible_cases)->toBe(10)
        ->and($result->outcome)->toBe('Alert')->and($result->observed)->toBe(10)
        ->and($result->expected)->toBe(2.0)->and($result->model)->toBe('Poisson')
        ->and($result->cases()->count())->toBe(10)->and($result->calculation['baseline_periods'])->toHaveCount(8)
        ->and($result->reason)->toContain('does not confirm an outbreak');
    $alert = SurveillanceAlert::sole();
    $warning->call('$refresh')->assertViewHas('alert', fn ($row): bool => $row->id === $alert->id)
        ->assertSee('Possible outbreak signal');
    expect($alert->scope)->toBe('Barangay Alabang, Muntinlupa City')->and($alert->status)->toBe('New');
    $engine->run();
    $this->travel(1)->minutes();
    $engine->run();
    expect(SurveillanceAlert::count())->toBe(1)->and(SurveillanceRun::count())->toBe(3);
    QueueFacade::assertPushed(GenerateAlertExplanation::class, 1);
    $this->get(route('surveillance.index'))->assertOk()->assertSee('Qualifying cases')->assertSee('Surveillance: 1 new');
    $this->get(route('surveillance.alerts'))->assertOk()->assertSee('10 / 2.00');
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->assertSee('Counted illness episodes')->assertSee('SIMULATED clinician wording');
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

it('keeps normal counts normal and prevents multiple testing from amplifying marginal signals', function () {
    $rule = simulatedSurveillanceBaseline(1);
    $engine = app(SurveillanceEngine::class);
    expect($engine->run()->results()->sole()->outcome)->toBe('Normal')->and(SurveillanceAlert::count())->toBe(0);
    for ($index = 0; $index < 3; $index++) {
        simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour()->subMinutes($index));
    }
    $settings = SurveillanceSetting::current();
    $settings['alpha'] = 0.04;
    $settings['watch_alpha'] = 0.1;
    app(SurveillanceAdministration::class)->saveSettings($settings);
    $single = $engine->run()->results()->sole();
    $copy = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'SIMULATED second category', 'description' => null, 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Fever')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'SIMULATED multiplicity comparison definition.',
    ]);
    app(SurveillanceAdministration::class)->approve($copy->id);
    $multiple = $engine->run()->results()->where('syndrome_category_id', $rule->syndrome_category_id)->sole();
    expect($multiple->adjusted_probability)->toEqualWithDelta(min(1, 2 * $single->probability), 1e-12)
        ->and($multiple->calculation['family_size'])->toBe(2)
        ->and($single->outcome)->toBe('Watch')->and($multiple->outcome)->toBe('Normal');
});

it('excludes unverified outside canceled invalid and out of window encounters and merges repeat illness visits', function () {
    $rule = simulatedSurveillanceBaseline(1);
    $time = CarbonImmutable::now('UTC')->subHour();
    $outside = simulatedSurveillanceRecord($time);
    $outside->patient->update(['surveillance_residence' => 'Outside Scope']);
    $unverified = simulatedSurveillanceRecord($time);
    $unverified->patient->update(['surveillance_residence' => 'Unverified']);
    $legacy = simulatedSurveillanceRecord($time, 'Fever', ['encounter_at' => null, 'consultation_date' => $time->subDays(5)->toDateString()]);
    simulatedSurveillanceRecord($time->subHours(49));
    simulatedSurveillanceRecord(CarbonImmutable::now('UTC'));
    $cancelled = simulatedSurveillanceRecord($time);
    $queue = Queue::factory()->create(['patient_id' => $cancelled->patient_id, 'status' => 'Cancelled']);
    $cancelled->vitalSign->update(['queue_id' => $queue->getKey()]);
    $cancelled->update(['queue_id' => $queue->getKey()]);
    $original = MedicalRecord::where('encounter_at', '>=', CarbonImmutable::now('UTC')->subHours(48))->where('diagnosis', 'SIMULATED clinician wording')->whereHas('symptoms', fn ($query) => $query->where('name', 'Fever'))->firstOrFail();
    $repeat = MedicalRecordFactory::new()->create([
        'patient_id' => $original->patient_id, 'vital_signs_id' => $original->vital_signs_id, 'handled_by' => $original->handled_by,
        'encounter_at' => $time, 'consultation_date' => $time->setTimezone('Asia/Manila')->toDateString(), 'created_at' => $time,
    ]);
    $repeat->symptoms()->attach(Symptom::where('name', 'Fever')->value('id'), ['symptom_name' => 'Fever']);
    app(SurveillanceEligibility::class)->review($repeat->fresh(), 'Clinical', 'Alabang', 'Isolated reviewed repeat attendance with authorized source and residency evidence.');
    $result = app(SurveillanceEngine::class)->run()->results()->sole();
    expect($result->observed)->toBe(1)->and($result->cases()->count())->toBe(1)
        ->and($result->calculation['current_attendance'])->toBe(6)
        ->and($legacy->fresh()->encounter_at)->toBeNull();
});

it('reports insufficient data for unreliable coverage unreviewed settings and zero baselines', function () {
    simulatedSurveillanceRule();
    simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour());
    $engine = app(SurveillanceEngine::class);
    $result = $engine->run()->results()->sole();
    expect($result->outcome)->toBe('Insufficient Data')->and($result->probability)->toBeNull()
        ->and($result->reason)->toContain('save the monitoring thresholds')
        ->and(SurveillanceAlert::count())->toBe(0);
    $settings = SurveillanceSetting::current();
    $settings['settings_reviewed'] = true;
    app(SurveillanceAdministration::class)->saveSettings($settings);
    expect($engine->run()->results()->sole()->outcome)->toBe('Insufficient Data');
});

it('preserves review history rejects stale reviews and enforces backend roles', function () {
    simulatedSurveillanceBaseline();
    app(SurveillanceEngine::class)->run();
    $alert = SurveillanceAlert::sole();
    $doctor = User::where('role', 'Doctor')->firstOrFail();
    $this->actingAs($doctor);
    $review = app(SurveillanceReview::class);
    $review->record($alert->id, 1, 'Under Review', 'SIMULATED investigation started', null, $doctor->getKey());
    expect(fn () => $review->record($alert->id, 1, 'Resolved', 'SIMULATED stale action', 'Reviewed simulated data.', null))->toThrow(ValidationException::class);
    $review->record($alert->id, 2, 'Resolved', 'SIMULATED investigation complete', 'No outbreak confirmation inferred.', $doctor->getKey());
    expect($alert->fresh()->reviews()->count())->toBe(2)->and($alert->fresh()->status)->toBe('Resolved');
    $this->get(route('surveillance.index'))->assertOk()->assertSee('Surveillance: 0 new');
    $staff = User::factory()->create(['role' => 'Local Health Unit Staff']);
    Livewire::actingAs($staff)->test(SyndromicSurveillance::class)->assertForbidden();
    $this->actingAs($staff)->get(route('surveillance.definitions'))->assertForbidden();
    expect(fn () => $review->record($alert->id, 3, 'Under Review', 'Unauthorized simulated change', null, null))->toThrow(AuthorizationException::class);
    expect($alert->fresh()->reviews()->count())->toBe(2);
});

it('renders definitions enforces manual detection access and validates administrative input', function () {
    simulatedSurveillanceRule();
    $this->get(route('surveillance.definitions'))->assertOk()->assertSee('Approved')->assertSee('Fever');
    $settings = array_replace(SurveillanceSetting::current(), ['alpha' => 0.9, 'settings_reviewed' => true]);
    expect(fn () => app(SurveillanceAdministration::class)->saveSettings($settings))->toThrow(ValidationException::class);
    $doctor = User::factory()->create(['role' => 'Doctor']);
    Livewire::actingAs($doctor)->test(SyndromicSurveillance::class)->call('detect')->assertForbidden();
    Livewire::actingAs($doctor)->test(SyndromeManagement::class)->call('saveDefinition')->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'Doctor', 'is_active' => false]))->get(route('surveillance.index'))->assertForbidden();
});

it('records a failed execution and rolls back partial classifications and results', function () {
    simulatedSurveillanceBaseline();
    DB::statement("CREATE TRIGGER fail_surveillance BEFORE INSERT ON surveillance_results BEGIN SELECT RAISE(ABORT, 'SIMULATED detection storage failure'); END");
    try {
        expect(fn () => app(SurveillanceEngine::class)->run())->toThrow(QueryException::class);
    } finally {
        DB::statement('DROP TRIGGER fail_surveillance');
    }
    expect(SurveillanceRun::sole()->status)->toBe('Failed')
        ->and(SurveillanceResult::count())->toBe(0)->and(SurveillanceClassification::count())->toBe(0)
        ->and(SurveillanceAlert::count())->toBe(0);
    expect(app(SurveillanceEngine::class)->run()->status)->toBe('Completed');
});

it('runs the scheduler command independently of page visits and respects the configured interval', function () {
    simulatedSurveillanceBaseline();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::count())->toBe(1)->and(SurveillanceRun::sole()->source)->toBe('scheduled');
    $this->travel(60)->minutes();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::count())->toBe(2)->and(SurveillanceAlert::count())->toBe(1);
});

it('counts reliable legacy timestamps includes the exact window start and excludes the exact window end', function () {
    simulatedSurveillanceBaseline(1);
    $start = CarbonImmutable::now('UTC')->subHours(48);
    $included = simulatedSurveillanceRecord($start, 'Fever', ['encounter_at' => null]);
    simulatedSurveillanceRecord($start->subSecond());
    simulatedSurveillanceRecord(CarbonImmutable::now('UTC'));
    $result = app(SurveillanceEngine::class)->run()->results()->sole();
    expect($result->observed)->toBe(2)->and($result->cases->pluck('medical_record_id'))->toContain($included->getKey());
});

it('does not use unapproved definitions or multiple symptoms to inflate a syndrome count', function () {
    $rule = simulatedSurveillanceRule();
    $category = SyndromeCategory::findOrFail($rule->syndrome_category_id);
    $newRule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => $category->name, 'description' => null, 'is_active' => true,
        'symptom_ids' => Symptom::whereIn('name', ['Fever', 'Cough'])->pluck('id')->all(), 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'SIMULATED multiple structured symptom mappings.',
    ], $category->id);
    $record = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour(), 'Cough');
    expect(app(SyndromeClassifier::class)->classify($record)->sole()->matches)->toBeFalse();
    app(SurveillanceAdministration::class)->approve($newRule->id);
    $record = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour());
    $record->symptoms()->attach(Symptom::where('name', 'Cough')->value('id'), ['symptom_name' => 'Cough']);
    expect(app(SyndromeClassifier::class)->classify($record)->sole()->matches)->toBeTrue()
        ->and(SurveillanceClassification::where('medical_record_id', $record->getKey())->count())->toBe(1);
});

it('requires adequate current coverage and a nonzero historical rate rather than treating missing data as zero cases', function () {
    simulatedSurveillanceBaseline(1);
    $engine = app(SurveillanceEngine::class);
    $run = $engine->run();
    expect($run->results()->sole()->outcome)->toBe('Normal');
    $historical = MedicalRecord::where('encounter_at', '<', CarbonImmutable::now('UTC')->subDays(3))->pluck('medical_record_id');
    SurveillanceClassification::whereIn('medical_record_id', $historical)->update(['matches' => false]);
    $zero = $engine->run()->results()->sole();
    expect($zero->outcome)->toBe('Insufficient Data')->and($zero->reason)->toContain('no syndrome episodes');
    for ($index = 0; $index < 10; $index++) {
        $record = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour());
        $record->symptoms()->detach();
        app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Isolated reviewed clinical attendance with no structured symptoms recorded.');
    }
    expect($engine->run()->results()->sole()->reason)->toContain('structured-symptom coverage');
});

it('skips overlapping detections and preserves immutable evidence referenced by alerts', function () {
    simulatedSurveillanceBaseline();
    $lock = Cache::lock('syndromic-surveillance-detection', 3600);
    $lock->get();
    try {
        expect(app(SurveillanceEngine::class)->run()->status)->toBe('Skipped');
        Livewire::test(SyndromicSurveillance::class)->call('detect')->assertHasErrors(['detection'])
            ->assertSee('Case counts were not refreshed');
    } finally {
        $lock->release();
    }
    app(SurveillanceEngine::class)->run();
    $alert = SurveillanceAlert::sole();
    $case = $alert->result->cases()->firstOrFail();
    expect(fn () => $case->delete())->toThrow(QueryException::class);
    expect(fn () => $case->record->delete())->toThrow(QueryException::class);
    expect($alert->fresh()->result->cases()->count())->toBe(10);
});

it('can run without approved definitions and retains an administrative execution record', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($admin);
    SyndromeCategory::factory()->create();
    $run = app(SurveillanceEngine::class)->run();
    expect($run->status)->toBe('Completed')->and($run->results()->sole()->outcome)->toBe('Insufficient Data');
    $this->get(route('surveillance.index'))->assertOk()->assertSee('Not enough reliable data');
});

it('excludes legacy intakes explicitly marked synthetic even when the patient residence is verified', function () {
    simulatedSurveillanceBaseline(1);
    $record = MedicalRecord::where('encounter_at', '>=', CarbonImmutable::now('UTC')->subHours(48))
        ->whereHas('symptoms', fn ($query) => $query->where('name', 'Fever'))->firstOrFail();
    $queue = Queue::factory()->create(['patient_id' => $record->patient_id, 'status' => 'Completed']);
    $record->vitalSign->update(['queue_id' => $queue->getKey()]);
    $record->update(['queue_id' => $queue->getKey()]);
    Schema::create('surveillance_intakes', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('queue_id');
        $table->boolean('is_synthetic');
    });
    DB::table('surveillance_intakes')->insert(['queue_id' => $queue->getKey(), 'is_synthetic' => true]);
    try {
        expect(app(SurveillanceEngine::class)->run()->results()->sole()->observed)->toBe(0);
    } finally {
        Schema::drop('surveillance_intakes');
    }
});

it('captures classifications during completed structured consultations without changing the diagnosis', function () {
    simulatedSurveillanceRule();
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $queue = Queue::factory()->create(['status' => 'Ready for Consultation']);
    $queue->patient->update(['surveillance_residence' => 'Alabang']);
    VitalSignFactory::new()->create(['patient_id' => $queue->patient_id, 'queue_id' => $queue->getKey(), 'recorded_by' => $doctor->getKey()]);
    Livewire::actingAs($doctor)->test(MedicalRecordsForm::class)->call('startConsultation', $queue->getKey())
        ->call('selectSymptom', Symptom::where('name', 'Fever')->value('id'))
        ->set('diagnosis', 'SIMULATED clinical diagnosis')->set('treatment', 'SIMULATED treatment')
        ->set('consultation_notes', 'SIMULATED clinical notes')->set('prescriptionDecision', 'no')->call('saveMedicalRecord')->assertHasNoErrors();
    $record = MedicalRecord::sole();
    expect($record->encounter_at)->not->toBeNull()->and($record->diagnosis)->toBe('SIMULATED clinical diagnosis')
        ->and(SurveillanceClassification::sole()->matches)->toBeTrue()->and($queue->fresh()->status)->toBe('Completed');
});

it('requires verified residence and clears verification when the address changes', function () {
    simulatedSurveillanceRule();
    $patient = PatientInformationFactory::new()->create();
    expect($patient->fresh()->surveillance_residence)->toBe('Unverified')->and($patient->residence_verified_at)->toBeNull();
    $patient->update(['surveillance_residence' => 'Alabang']);
    expect($patient->fresh()->residence_verified_by)->toBe(auth()->id())->and($patient->residence_verified_at)->not->toBeNull();
    $patient->update(['address' => 'SIMULATED changed address']);
    expect($patient->fresh()->surveillance_residence)->toBe('Unverified')->and($patient->residence_verified_at)->toBeNull();
});

it('deduplicates an overlapping investigation even when a later disjoint investigation exists', function () {
    simulatedSurveillanceBaseline();
    $originalEnd = CarbonImmutable::now('UTC');
    $engine = app(SurveillanceEngine::class);
    $engine->run();
    $this->travel(7)->days();
    for ($index = 0; $index < 15; $index++) {
        simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHours(2)->subMinutes($index));
    }
    $engine->run();
    expect(SurveillanceAlert::count())->toBe(2);
    simulatedSurveillanceRecord($originalEnd->addMinutes(20));
    $result = $engine->run('manual', $originalEnd->addMinutes(30))->results()->sole();
    expect($result->outcome)->toBe('Alert')->and(SurveillanceAlert::count())->toBe(2);
});

it('keeps the eligible-patient total for the full window when a definition starts partway through it', function () {
    test()->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC'));
    $admin = User::factory()->create(['role' => 'Admin']);
    test()->actingAs($admin);
    $rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'SIMULATED new category', 'description' => null, 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Fever')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->toDateString(), 'rationale' => 'SIMULATED definition beginning today only.',
    ]);
    app(SurveillanceAdministration::class)->approve($rule->id);
    simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHours(24));
    simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour());
    $run = app(SurveillanceEngine::class)->run();
    expect($run->eligible_cases)->toBe(2)->and($run->results()->sole()->observed)->toBe(1);
});

it('applies each sensitivity to the existing corrected detection results without changing the baseline', function (string $sensitivity, string $outcome) {
    simulatedSurveillanceBaseline(4);
    app(SurveillanceAdministration::class)->saveSensitivity($sensitivity, true);
    $run = app(SurveillanceEngine::class)->run();
    $result = $run->results()->sole();
    expect($result->observed)->toBe(4)->and($result->expected)->toBe(1.0)
        ->and($result->model)->toBe('Poisson')->and($result->outcome)->toBe($outcome)
        ->and($run->window_start->diffInHours($run->window_end))->toBe(48.0)
        ->and($result->adjusted_probability)->toEqualWithDelta(0.0189881568761538, 1e-12)
        ->and(SurveillanceAlert::count())->toBe($outcome === 'Signal' ? 1 : 0);
})->with([['low', 'Normal'], ['balanced', 'Watch'], ['high', 'Signal']]);

it('organizes surveillance pages and retains alert details and investigation history', function () {
    simulatedSurveillanceBaseline();
    app(SurveillanceEngine::class)->run();
    $alert = SurveillanceAlert::sole();
    app(SurveillanceReview::class)->record($alert->id, 1, 'Under Review', 'SIMULATED review retained in history', null, auth()->id());
    $this->get(route('surveillance.index'))->assertOk()->assertSee('alerts requiring review')->assertDontSee('Adjusted probability');
    $this->get(route('surveillance.settings'))->assertOk()->assertSee('Minimum qualifying cases')->assertDontSee('setting-window_hours');
    $this->get(route('surveillance.definitions'))->assertOk()->assertSee('Syndrome Categories')->assertDontSee('saveSettings');
    $this->get(route('surveillance.history'))->assertOk()->assertSee('Current and expected case trends');
    $this->get(route('surveillance.alerts'))->assertOk()->assertSee($alert->reference);
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->assertSee('What to review next')->assertSee('Technical Details')->assertSee('SIMULATED review retained in history')
        ->assertViewHas('activeAlerts', 1)->assertViewHas('awaitingReview', 0);
});

it('automatically alerts at the minimum and labels below minimum safeguards separately', function (int $currentCases, bool $thresholdReached, string $outcome, int $internalSignals) {
    Mail::fake();
    Notification::fake();
    Http::preventStrayRequests();
    Http::fake();
    $rule = simulatedSurveillanceBaseline($currentCases);
    app(SurveillanceAdministration::class)->saveThreshold(['category_id' => $rule->syndrome_category_id, 'minimum_cases' => 20, 'is_active' => true]);

    $run = app(SurveillanceEngine::class)->run();

    $result = $run->results()->sole();
    expect($result->observed)->toBe($currentCases)->and($result->outcome)->toBe($outcome)
        ->and($result->calculation['minimum_case_threshold'])->toBe(20)
        ->and($result->calculation['threshold_reached'])->toBe($thresholdReached)
        ->and($result->calculation['evaluation_path'])->toBe($thresholdReached ? 'threshold_triggered' : 'below_threshold_safeguard')
        ->and($result->model)->toBe('Poisson')->and($result->probability)->not->toBeNull()
        ->and($run->window_start->diffInHours($run->window_end))->toBe(48.0);
    $this->assertDatabaseCount('surveillance_alerts', $internalSignals);
    Livewire::test(SyndromicSurveillance::class)->assertViewHas('qualifyingCases', $currentCases)
        ->assertViewHas('thresholdsReached', $thresholdReached ? 1 : 0)->assertViewHas('monitoredCategories', 1);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
    Http::assertNothingSent();
})->with([
    'below minimum and stable' => [1, false, 'Normal', 0],
    'below minimum but statistically unusual' => [10, false, 'Signal', 1],
    'one below minimum' => [19, false, 'Signal', 1],
    'exactly at minimum' => [20, true, 'Alert', 1],
    'above minimum' => [25, true, 'Alert', 1],
]);

it('generates an alert when the minimum is reached without a statistically unusual increase', function () {
    $rule = simulatedSurveillanceBaseline(20, 5);
    app(SurveillanceAdministration::class)->saveThreshold(['category_id' => $rule->syndrome_category_id, 'minimum_cases' => 20, 'is_active' => true]);

    $result = app(SurveillanceEngine::class)->run()->results()->sole();

    expect($result->observed)->toBe(20)->and($result->expected)->toBe(20.0)
        ->and($result->calculation['threshold_reached'])->toBeTrue()->and($result->outcome)->toBe('Alert')
        ->and($result->calculation['alert_trigger'])->toBe('case_threshold');
    $this->assertDatabaseCount('surveillance_alerts', 1);
    $this->get(route('surveillance.index'))->assertOk()->assertSee('Alert');
});

it('retains prior alert evidence settings and reviews when a changed minimum affects later evaluations', function () {
    $rule = simulatedSurveillanceBaseline();
    $administration = app(SurveillanceAdministration::class);
    $administration->saveThreshold(['category_id' => $rule->syndrome_category_id, 'minimum_cases' => 10, 'is_active' => true]);
    $engine = app(SurveillanceEngine::class);
    $originalRun = $engine->run();
    $alert = SurveillanceAlert::sole();
    app(SurveillanceReview::class)->record($alert->id, 1, 'Under Review', 'SIMULATED investigation preserved after settings change', null, auth()->id());
    $savedResult = $alert->result->toArray();
    $savedAlert = collect($alert->fresh()->toArray())->except(['latest_monitoring', 'updated_at'])->all();

    $administration->saveThreshold(['category_id' => $rule->syndrome_category_id, 'minimum_cases' => 20, 'is_active' => true]);
    $laterResult = $engine->run()->results()->sole();

    expect($laterResult->outcome)->toBe('Signal')->and($laterResult->calculation['minimum_case_threshold'])->toBe(20)
        ->and(collect($alert->fresh()->toArray())->except(['latest_monitoring', 'updated_at'])->all())->toBe($savedAlert)->and($alert->result->fresh()->toArray())->toBe($savedResult)
        ->and($alert->fresh()->latest_monitoring['outcome'])->toBe('Signal')
        ->and($originalRun->fresh()->settings['category_thresholds'][$rule->syndrome_category_id])->toBe(10);
    $this->assertDatabaseCount('surveillance_alerts', 1);
    $this->assertDatabaseCount('surveillance_alert_reviews', 1);
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->assertSee('Minimum case requirement')->assertSee('SIMULATED investigation preserved after settings change');
});

it('preserves statistical safeguards and reviews for a below minimum signal', function () {
    $rule = simulatedSurveillanceBaseline();
    app(SurveillanceAdministration::class)->saveThreshold(['category_id' => $rule->syndrome_category_id, 'minimum_cases' => 20, 'is_active' => true]);
    app(SurveillanceEngine::class)->run();
    $alert = SurveillanceAlert::sole();

    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->assertSee('Below-Minimum Unusual Increase')->set('notes', 'SIMULATED below minimum signal reviewed')
        ->call('saveReview')->assertHasNoErrors()->assertSee('SIMULATED below minimum signal reviewed');

    expect($alert->fresh()->status)->toBe('Under Review')->and($alert->snapshot['signal_type'])->toBe('below_threshold_safeguard');
    $this->assertDatabaseCount('surveillance_alert_reviews', 1);
    $this->get(route('surveillance.alerts'))->assertOk()->assertSee('Below-minimum statistical signal');
});

it('stops evaluating a disabled category while retaining its old alerts and results', function () {
    $rule = simulatedSurveillanceBaseline();
    $engine = app(SurveillanceEngine::class);
    $original = $engine->run();
    app(SurveillanceAdministration::class)->saveThreshold(['category_id' => $rule->syndrome_category_id, 'minimum_cases' => 20, 'is_active' => false]);

    $run = $engine->run();

    expect($run->status)->toBe('Completed')->and($run->results()->count())->toBe(0)
        ->and($original->results()->sole()->observed)->toBe(10);
    $this->assertDatabaseCount('surveillance_alerts', 1);
});

it('alerts at the minimum without history and updates monitoring when cases expire', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC'));
    $rule = simulatedSurveillanceRule();
    app(SurveillanceAdministration::class)->saveThreshold(['category_id' => $rule->syndrome_category_id, 'minimum_cases' => 5, 'is_active' => true]);
    for ($index = 0; $index < 5; $index++) {
        simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour()->subMinutes($index));
    }

    $result = app(SurveillanceEngine::class)->run()->results()->sole();

    expect($result->observed)->toBe(5)->and($result->calculation['threshold_reached'])->toBeTrue()
        ->and($result->outcome)->toBe('Alert')->and($result->expected)->toBeNull()->and($result->probability)->toBeNull();
    $this->assertDatabaseCount('surveillance_alerts', 1);
    app(SurveillanceEngine::class)->run();
    $this->assertDatabaseCount('surveillance_alerts', 1);

    $this->travel(49)->hours();
    app(SurveillanceEngine::class)->run();
    expect(SurveillanceAlert::sole()->latest_monitoring['outcome'])->toBe('Insufficient Data');
});

it('recalculates counts and threshold attainment as the rolling window advances', function () {
    $rule = simulatedSurveillanceBaseline(1);
    app(SurveillanceAdministration::class)->saveThreshold(['category_id' => $rule->syndrome_category_id, 'minimum_cases' => 2, 'is_active' => true]);
    simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHours(48));
    $engine = app(SurveillanceEngine::class);
    $first = $engine->run();
    $this->travel(1)->minutes();

    $next = $engine->run();

    expect($first->results()->sole()->observed)->toBe(2)->and($first->results()->sole()->calculation['threshold_reached'])->toBeTrue()
        ->and($next->results()->sole()->observed)->toBe(1)->and($next->results()->sole()->calculation['threshold_reached'])->toBeFalse()
        ->and($next->window_end->diffInMinutes($first->window_end, true))->toBe(1.0);
});

it('excludes drafts incomplete consultations and mismatched clinical records from threshold counts', function () {
    simulatedSurveillanceBaseline(1);
    $time = CarbonImmutable::now('UTC')->subHour();
    simulatedSurveillanceRecord($time, attributes: ['diagnosis' => '']);
    $draft = simulatedSurveillanceRecord($time);
    $queue = Queue::factory()->create(['patient_id' => $draft->patient_id, 'status' => 'Ready for Consultation']);
    $draft->vitalSign->update(['queue_id' => $queue->getKey()]);
    $draft->update(['queue_id' => $queue->getKey()]);
    $mismatched = simulatedSurveillanceRecord($time);
    $mismatched->update(['vital_signs_id' => $draft->vital_signs_id]);

    $result = app(SurveillanceEngine::class)->run()->results()->sole();

    expect($result->observed)->toBe(1)->and($result->cases()->count())->toBe(1);
});

it('does not duplicate episodes or overwrite saved clinical evidence after a consultation edit', function () {
    simulatedSurveillanceBaseline();
    $engine = app(SurveillanceEngine::class);
    $engine->run();
    $alert = SurveillanceAlert::sole();
    $case = $alert->result->cases()->firstOrFail();
    $evidence = $case->evidence;
    $case->record->update(['diagnosis' => 'SIMULATED amended diagnosis', 'chief_complaint' => 'SIMULATED amended complaint']);
    $case->record->symptoms()->attach(Symptom::where('name', 'Cough')->value('id'), ['symptom_name' => 'Cough']);

    $result = $engine->run()->results()->sole();

    expect($result->observed)->toBe(9)->and($result->cases()->count())->toBe(9)
        ->and($case->fresh()->evidence)->toBe($evidence)
        ->and(SurveillanceClassification::where('medical_record_id', $case->medical_record_id)->count())->toBe(1);
    $this->assertDatabaseCount('surveillance_alerts', 1);
});

it('renders preserved historical alerts without inventing a minimum that was never recorded', function () {
    simulatedSurveillanceBaseline();
    app(SurveillanceEngine::class)->run();
    $alert = SurveillanceAlert::sole();
    $calculation = $alert->result->calculation;
    unset($calculation['minimum_case_threshold'], $calculation['threshold_reached'], $calculation['evaluation_path']);
    $alert->result->update(['calculation' => $calculation]);

    $this->get(route('surveillance.index'))->assertOk()->assertSee('Legacy result');
    $this->get(route('surveillance.alerts'))->assertOk()->assertSee('Historical statistical alert');
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->assertSee('Not recorded for this historical alert')->assertSee('SIMULATED clinician wording');

    expect($alert->result->fresh()->calculation)->toBe($calculation);
});

it('provides actual saved counts minimums and expected values to the Overview charts', function () {
    QueueFacade::fake([GenerateAlertExplanation::class]);
    $rule = simulatedSurveillanceBaseline();
    app(SurveillanceEngine::class)->run();

    Livewire::test(SyndromicSurveillance::class)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['comparison'] === [
            'labels' => ['SIMULATED Febrile'], 'observed' => [10], 'expected' => [2.0], 'outcomes' => ['Alert'],
        ] && $charts['trend']['observed'] === [10] && $charts['trend']['expected'] === [2.0] && $charts['trend']['minimum'] === [10])
        ->assertViewHas('focusedResult', fn (SurveillanceResult $result): bool => $result->syndrome_category_id === $rule->syndrome_category_id)
        ->assertViewHas('recentAlerts', fn ($alerts): bool => $alerts->count() === 1)
        ->assertSee('Case pattern over time')->assertSee('Cases across syndrome categories');
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        Vite::useHotFile(storage_path('framework/form-fixtures.hot'));
        File::put(storage_path('app/private/form-interaction-surveillance-overview.json'), json_encode([
            'html' => $this->get(route('surveillance.index'))->assertOk()->getContent(),
            'responses' => [],
        ], JSON_THROW_ON_ERROR));
    }
});

it('updates the Overview snapshot and trend data when date and syndrome filters change', function () {
    QueueFacade::fake([GenerateAlertExplanation::class]);
    $rule = simulatedSurveillanceBaseline();
    $engine = app(SurveillanceEngine::class);
    $first = $engine->run();
    $this->travel(1)->days();
    simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour());
    $second = $engine->run();

    Livewire::test(SyndromicSurveillance::class)->assertViewHas('latest', fn (SurveillanceRun $run): bool => $run->id === $second->id)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [10, 11])
        ->set('to', '2026-11-09')->assertHasNoErrors()
        ->assertViewHas('latest', fn (SurveillanceRun $run): bool => $run->id === $first->id)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [10])
        ->set('syndromeFilter', (string) $rule->syndrome_category_id)->assertViewHas('qualifyingCases', 10)
        ->set('from', '2026-11-08')->set('to', '2026-11-08')->assertHasNoErrors()
        ->assertViewHas('latest', null)->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['comparison']['labels'] === [] && $charts['trend']['observed'] === [])
        ->assertSee('No completed checks in this view')->call('clearFilters')->assertSet('trendCategoryId', '')
        ->assertViewHas('latest', fn (SurveillanceRun $run): bool => $run->id === $second->id);
});

it('shows honest empty chart states when there are no saved results', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));

    Livewire::test(SyndromicSurveillance::class)->assertSee('No completed checks in this view')
        ->assertSee('No alerts match this view')->assertDontSee('<canvas', false)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['comparison']['observed'] === [] && $charts['trend']['observed'] === []);
});

it('keeps insufficient historical comparisons as missing chart values for clinicians', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC'));
    simulatedSurveillanceRule();
    app(SurveillanceEngine::class)->run();
    $staff = User::factory()->create(['role' => 'Local Health Unit Staff']);

    Livewire::actingAs(User::factory()->create(['role' => 'Doctor']))->test(SyndromicSurveillance::class)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['comparison']['expected'] === [null] && $charts['trend']['expected'] === [null])
        ->assertSee('Not enough reliable data')->assertDontSee('Review alert')->assertDontSee('Check for case increases');
});

it('keeps chart payloads synchronized through trend selection category filtering and empty results', function () {
    simulatedSurveillanceBaseline();
    $administration = app(SurveillanceAdministration::class);
    $respiratory = $administration->saveDefinition([
        'name' => 'SIMULATED Respiratory', 'description' => 'Fictional chart integration fixture', 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Cough')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'SIMULATED chart integration fixture; not a clinical definition.',
    ]);
    $administration->approve($respiratory->id);
    app(SurveillanceEngine::class)->run();
    $component = Livewire::test(SyndromicSurveillance::class);
    $initialHtml = $component->html();
    $responses = [];

    $component->set('trendCategoryId', (string) $respiratory->syndrome_category_id)->assertHasNoErrors()
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['name'] === 'SIMULATED Respiratory' && $charts['trend']['observed'] === [0]);
    $responses[] = ['snapshot' => json_encode($component->snapshot), 'effects' => $component->effects];
    $component->set('syndromeFilter', (string) $respiratory->syndrome_category_id)->assertSet('trendCategoryId', '')
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['comparison']['labels'] === ['SIMULATED Respiratory']);
    $responses[] = ['snapshot' => json_encode($component->snapshot), 'effects' => $component->effects];
    $component->set('from', '2026-11-08')->assertHasNoErrors();
    $responses[] = ['snapshot' => json_encode($component->snapshot), 'effects' => $component->effects];
    $component->set('to', '2026-11-08')->assertHasNoErrors()->assertSee('No completed checks in this view')
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['comparison']['observed'] === []);
    $responses[] = ['snapshot' => json_encode($component->snapshot), 'effects' => $component->effects];
    $component->call('clearFilters')->assertHasNoErrors()
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['comparison']['observed'] === [10, 0]);
    $responses[] = ['snapshot' => json_encode($component->snapshot), 'effects' => $component->effects];
    $component->call('$refresh')->assertHasNoErrors();
    $responses[] = ['snapshot' => json_encode($component->snapshot), 'effects' => $component->effects];

    if (getenv('SURVEILLANCE_OVERVIEW_PREVIEW')) {
        $directory = storage_path('framework/testing/surveillance-overview');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/page.html', Blade::render('<x-app-layout>{!! $componentHtml !!}</x-app-layout>', ['componentHtml' => $initialHtml]));
        File::put($directory.'/responses.json', json_encode($responses, JSON_THROW_ON_ERROR));
        File::put($directory.'/metadata.json', json_encode(['component_id' => $component->id(), 'respiratory_category_id' => $respiratory->syndrome_category_id], JSON_THROW_ON_ERROR));
    }
});

it('renders saved history with the shared Chart.js renderer and preserves missing comparisons', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC'));
    simulatedSurveillanceRule();
    app(SurveillanceEngine::class)->run();

    $this->get(route('surveillance.history'))->assertOk()
        ->assertSee('surveillanceCharts(', false)
        ->assertSee('history-chart-', false)
        ->assertSee('<canvas', false)
        ->assertDontSee('<polyline', false)
        ->assertSee('View exact chart values')
        ->assertSee('Not enough data');
});

it('does not fabricate a history chart when no saved checks exist', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));

    $this->get(route('surveillance.history'))->assertOk()
        ->assertSee('No recorded syndrome trends available.')
        ->assertDontSee('<canvas', false);
});

it('refreshes saved malaria counts after a completed consultation while enforcing residence eligibility', function (string $residence, int $expectedCount) {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 10:00:00', 'UTC'));
    $admin = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($admin);
    $symptoms = collect(['Fever', 'Chills', 'Sweating'])->map(fn (string $name): Symptom => Symptom::firstOrCreate(['name' => $name]));
    $rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'SEW TEST Malaria-like', 'description' => 'Fictional regression definition', 'is_active' => true,
        'symptom_ids' => $symptoms->pluck('id')->all(), 'minimum_matches' => 3,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'Fictional regression test only.',
    ]);
    app(SurveillanceAdministration::class)->approve($rule->id);
    for ($index = 0; $index < 9; $index++) {
        $record = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour()->subMinutes($index));
        foreach ($symptoms->where('name', '!=', 'Fever') as $symptom) {
            $record->symptoms()->attach($symptom->id, ['symptom_name' => $symptom->name]);
        }
        app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Isolated reviewed clinical encounter after all structured symptoms were recorded.');
    }
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $queue = Queue::factory()->create(['status' => 'Ready for Consultation']);
    $queue->patient->update(['surveillance_residence' => $residence]);
    VitalSignFactory::new()->create(['patient_id' => $queue->patient_id, 'queue_id' => $queue->getKey(), 'recorded_by' => $doctor->getKey()]);
    expect(app(SurveillanceEngine::class)->run()->results()->sole()->observed)->toBe(9);
    Livewire::test(SyndromicSurveillance::class)->assertDontSee('New completed general check-ups are awaiting a detection check.');
    $this->travel(2)->minutes();
    $consultation = Livewire::actingAs($doctor)->test(MedicalRecordsForm::class)->call('startConsultation', $queue->getKey());
    foreach ($symptoms as $symptom) {
        $consultation->call('selectSymptom', $symptom->id);
    }
    $consultation->set('diagnosis', 'SIMULATED clinical diagnosis')->set('treatment', 'SIMULATED treatment')
        ->set('consultation_notes', 'SIMULATED clinical notes')->set('prescriptionDecision', 'no')->call('saveMedicalRecord')->assertHasNoErrors();
    $record = $queue->fresh()->medicalRecord;
    if ($residence === 'Alabang') {
        app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Isolated verified clinical consultation and independently reviewed Alabang residency.');
    }
    expect($record->symptoms()->count())->toBe(3)
        ->and(SurveillanceClassification::where('medical_record_id', $record->getKey())->sole()->matches)->toBeTrue()
        ->and(SurveillanceResult::latest('id')->first()->observed)->toBe(9);
    $this->actingAs($admin);
    $overview = Livewire::test(SyndromicSurveillance::class)
        ->assertSee('New completed general check-ups are awaiting a detection check.')->assertSee('Refresh case counts');
    $this->travel(1)->minutes();
    $overview->call('detect')->assertHasNoErrors()
        ->assertDontSee('New completed general check-ups are awaiting a detection check.');
    expect(SurveillanceResult::latest('id')->first()->observed)->toBe($expectedCount);
})->with([
    'verified Alabang consultation increases nine to ten' => ['Alabang', 10],
    'unverified consultation remains excluded' => ['Unverified', 9],
]);

it('reuses batch loaded classification evidence without per-record database queries', function () {
    simulatedSurveillanceRule();
    $record = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour());
    $classifier = app(SyndromeClassifier::class);
    $classifier->classify($record);
    $record = $record->fresh()->load('symptoms', 'queue', 'vitalSign', 'classifications', 'addendums');
    $categories = SyndromeCategory::where('is_active', true)->with('rules.symptoms')->get();
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $cases = $classifier->classify($record, $categories);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    expect($cases->sole()->matches)->toBeTrue()->and($queries)->toBeEmpty();
});

it('does not queue SMS from scheduled detection even for a new statistically significant alert', function (int $currentCount, int $expectedMessages) {
    QueueFacade::fake();
    simulatedSurveillanceBaseline($currentCount);
    config(['textbee.enabled' => true, 'textbee.api_key' => 'test-key', 'textbee.device_id' => 'test-device']);
    Http::preventStrayRequests();
    Http::fake();
    app(SurveillanceEngine::class)->run('scheduled');
    app(SurveillanceEngine::class)->run('scheduled');
    QueueFacade::assertNotPushed(SendSurveillanceSms::class);
    Http::assertNothingSent();
})->with(['ordinary monitoring' => [1, 0], 'significant increase' => [10, 1]]);

function simulatedSymptomCorrection(MedicalRecord $record, string $value, string $status = 'approved', string $type = 'correction'): MedicalRecordAddendum
{
    return MedicalRecordAddendum::create([
        'medical_record_id' => $record->getKey(), 'patient_id' => $record->patient_id, 'user_id' => auth()->id(),
        'addendum_type' => $type, 'reason' => 'SIMULATED symptom correction', 'content' => 'SIMULATED corrected symptom list',
        'corrected_field' => 'symptoms', 'corrected_value' => $value, 'status' => $status,
        'approved_by' => $status === 'approved' ? auth()->id() : null, 'approved_at' => $status === 'approved' ? now() : null,
    ]);
}

it('expires rolling cases without new consultations and retains the investigation and original snapshot', function () {
    QueueFacade::fake();
    simulatedSurveillanceBaseline();
    $engine = app(SurveillanceEngine::class);
    $original = $engine->run()->results()->sole();
    $alert = SurveillanceAlert::sole();
    app(SurveillanceReview::class)->record($alert->id, 1, 'Under Review', 'SIMULATED investigation remains open', null, auth()->id());
    $snapshot = $alert->snapshot;
    $recordCount = MedicalRecord::count();
    $this->travel(46)->hours();
    $this->travel(5)->minutes();
    $latest = $engine->run()->results()->sole();
    expect($latest->observed)->toBe(0)->and(MedicalRecord::count())->toBe($recordCount)
        ->and($alert->fresh()->latest_monitoring['observed'])->toBe(0)
        ->and($alert->fresh()->latest_monitoring['latest_case_at'])->toBeNull()
        ->and($alert->fresh()->snapshot)->toBe($snapshot)->and($original->fresh()->observed)->toBe(10)
        ->and($alert->fresh()->surveillance_result_id)->toBe($original->id)
        ->and($alert->fresh()->status)->toBe('Under Review')->and($alert->fresh()->reviews()->count())->toBe(1)
        ->and($alert->fresh()->peak_count)->toBe(10)->and(SurveillanceAlert::count())->toBe(1);
});

it('updates ongoing monitoring and peak counts without sending SMS and remembers overlapping case chains', function () {
    QueueFacade::fake();
    Http::preventStrayRequests();
    simulatedSurveillanceBaseline();
    config(['textbee.enabled' => true, 'textbee.api_key' => 'test-key', 'textbee.device_id' => 'test-device']);
    $engine = app(SurveillanceEngine::class);
    $engine->run();
    $alert = SurveillanceAlert::sole();
    $snapshot = $alert->snapshot;
    $sms = $alert->sms_notification;
    $this->travel(45)->hours();
    for ($index = 0; $index < 12; $index++) {
        simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subMinutes(10 + $index));
    }
    $engine->run();
    expect($alert->fresh()->latest_monitoring['observed'])->toBe(22)->and($alert->fresh()->peak_count)->toBe(22);
    $this->travel(2)->hours();
    $engine->run();
    expect($alert->fresh()->latest_monitoring['observed'])->toBe(12)
        ->and($alert->fresh()->snapshot)->toBe($snapshot)->and($alert->fresh()->sms_notification)->toBe($sms)
        ->and(SurveillanceAlert::count())->toBe(1);
    QueueFacade::assertNotPushed(SendSurveillanceSms::class);
    Http::assertNothingSent();
});

it('allows a disjoint new incident without sending SMS while the old investigation remains open', function () {
    QueueFacade::fake();
    Http::preventStrayRequests();
    simulatedSurveillanceBaseline();
    config(['textbee.enabled' => true, 'textbee.api_key' => 'test-key', 'textbee.device_id' => 'test-device']);
    $engine = app(SurveillanceEngine::class);
    $engine->run();
    $old = SurveillanceAlert::sole();
    $this->travel(7)->days();
    for ($index = 0; $index < 15; $index++) {
        simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHours(2)->subMinutes($index));
    }
    $engine->run();
    expect(SurveillanceAlert::count())->toBe(2)->and($old->fresh()->latest_monitoring['observed'])->toBe(0)
        ->and($old->fresh()->status)->toBe('New');
    QueueFacade::assertNotPushed(SendSurveillanceSms::class);
    Http::assertNothingSent();
});

it('supports five minute automatic detection and preserves an explicitly configured interval', function () {
    QueueFacade::fake();
    simulatedSurveillanceBaseline();
    expect(SurveillanceSetting::current()['frequency_minutes'])->toBe(5);
    Livewire::test(DetectionSettings::class)->set('frequencyMinutes', '5')->call('saveFrequency')->assertHasNoErrors();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    $this->travel(4)->minutes();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::count())->toBe(1);
    $this->travel(1)->minutes();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::count())->toBe(2);
    Livewire::test(DetectionSettings::class)->set('frequencyMinutes', '60')->call('saveFrequency')->assertHasNoErrors();
    expect(SurveillanceSetting::current()['frequency_minutes'])->toBe(60);
    $this->travel(5)->minutes();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::count())->toBe(2);
    expect(fn () => app(SurveillanceAdministration::class)->saveFrequency(2))->toThrow(ValidationException::class);
});

it('supports one minute automatic detection and preserves it when reviewing sensitivity', function () {
    QueueFacade::fake();
    simulatedSurveillanceBaseline();
    Livewire::test(DetectionSettings::class)->assertSee('Every 1 minute')
        ->set('frequencyMinutes', '1')->call('saveFrequency')->assertHasNoErrors();
    app(SurveillanceAdministration::class)->saveSensitivity('balanced', true);
    expect(SurveillanceSetting::current()['frequency_minutes'])->toBe(1);

    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    $this->travel(59)->seconds();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::count())->toBe(1);
    $this->travel(1)->seconds();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::count())->toBe(2);
});

it('reports live freshness independently of filters and polling never runs detection', function () {
    QueueFacade::fake();
    simulatedSurveillanceBaseline();
    $run = app(SurveillanceEngine::class)->run();
    $component = Livewire::test(SyndromicSurveillance::class)->assertViewHas('detectionStatus', 'Completed')
        ->assertSee($run->finished_at->setTimezone('Asia/Manila')->format('d M Y, H:i'))
        ->assertSee('Every 5 minutes')->assertSee('Last successful detection')
        ->set('from', '2020-01-01')->set('to', '2020-01-02')->assertViewHas('successfulDetection', fn ($saved) => $saved->id === $run->id);
    $this->travel(7)->minutes();
    $component->call('$refresh')->assertViewHas('detectionStatus', 'Overdue')->assertSee('Surveillance detection is overdue.');
    expect(SurveillanceRun::count())->toBe(1);
    $failed = SurveillanceRun::create(['source' => 'scheduled', 'window_start' => now()->subHours(48), 'window_end' => now(), 'settings' => [], 'status' => 'Failed']);
    $component->call('$refresh')->assertViewHas('detectionStatus', 'Failed');
    $failed->update(['status' => 'Running']);
    $component->call('$refresh')->assertViewHas('detectionStatus', 'Running');
});

it('recovers an interrupted run after lock expiry without allowing overlapping aggregation', function () {
    QueueFacade::fake();
    simulatedSurveillanceBaseline();
    $stale = SurveillanceRun::create(['source' => 'scheduled', 'window_start' => now()->subHours(48), 'window_end' => now(), 'settings' => [], 'status' => 'Running']);
    $lock = Cache::lock('syndromic-surveillance-detection', 3600);
    expect($lock->get())->toBeTrue();
    try {
        expect(app(SurveillanceEngine::class)->run('scheduled')->status)->toBe('Skipped');
        expect(SurveillanceResult::count())->toBe(0)->and(Cache::lock('syndromic-surveillance-detection', 3600)->get())->toBeFalse();
    } finally {
        $lock->release();
    }
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect($stale->fresh()->status)->toBe('Failed')->and(SurveillanceResult::count())->toBe(1);
});

it('replaces approved effective symptoms and freezes original and baseline evidence before corrections', function () {
    QueueFacade::fake();
    simulatedSurveillanceBaseline();
    $engine = app(SurveillanceEngine::class);
    $original = $engine->run()->results()->sole();
    $alert = SurveillanceAlert::sole();
    $calculation = $original->calculation;
    $snapshot = $alert->snapshot;
    $record = $original->cases->first()->record;
    $baselineId = $calculation['baseline_periods'][0]['episode_classification_ids'][0];
    $baselineRecord = SurveillanceClassification::findOrFail($baselineId)->record;
    simulatedSymptomCorrection($record, 'Cough');
    simulatedSymptomCorrection($baselineRecord, 'Cough');
    $latest = $engine->run()->results()->sole();
    expect($latest->observed)->toBe(9)->and($record->fresh()->symptoms->pluck('name')->all())->toBe(['Fever'])
        ->and($record->classifications()->sole()->matches)->toBeTrue()
        ->and($original->fresh()->calculation)->toBe($calculation)
        ->and($alert->fresh()->snapshot)->toBe($snapshot)->and($alert->fresh()->latest_monitoring['observed'])->toBe(9)
        ->and($latest->calculation['classification_evidence'])->not->toHaveKey($record->classifications()->sole()->id);
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)->assertSee('SIMULATED clinician wording')->assertSee('Original detected cases');
});

it('uses corrected symptoms without original structured symptoms and respects the latest approved correction', function () {
    simulatedSurveillanceRule();
    $record = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour(), 'Cough');
    $record->symptoms()->detach();
    simulatedSymptomCorrection($record, 'Fever');
    expect(app(SyndromeClassifier::class)->classify($record->fresh())->sole()->matches)->toBeTrue();
    simulatedSymptomCorrection($record, 'Cough');
    expect(app(SyndromeClassifier::class)->classify($record->fresh())->sole()->matches)->toBeFalse();
    expect($record->classifications()->count())->toBe(1)->and($record->addendums()->count())->toBe(2);
});

it('ignores pending corrections and supplementary symptom addendums', function (string $status, string $type) {
    simulatedSurveillanceRule();
    $record = simulatedSurveillanceRecord(CarbonImmutable::now('UTC')->subHour());
    simulatedSymptomCorrection($record, 'Cough', $status, $type);
    expect(app(SyndromeClassifier::class)->classify($record->fresh())->sole()->matches)->toBeTrue();
})->with([['pending', 'correction'], ['approved', 'supplementary']]);

it('stores historical replay results without changing live incidents freshness or sending notifications', function () {
    QueueFacade::fake();
    Http::preventStrayRequests();
    simulatedSurveillanceBaseline();
    config(['textbee.enabled' => true, 'textbee.api_key' => 'test-key', 'textbee.device_id' => 'test-device']);
    $this->artisan('surveillance:detect', ['--at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z')])->assertSuccessful();
    $replay = SurveillanceRun::sole();
    expect($replay->is_replay)->toBeTrue()->and($replay->results()->sole()->outcome)->toBe('Alert')->and(SurveillanceAlert::count())->toBe(0);
    QueueFacade::assertNothingPushed();
    $live = app(SurveillanceEngine::class)->run('scheduled');
    $alert = SurveillanceAlert::sole();
    $monitoring = $alert->latest_monitoring;
    app(SurveillanceEngine::class)->run('console', CarbonImmutable::now('UTC')->subMinute());
    expect($alert->fresh()->latest_monitoring)->toBe($monitoring);
    Livewire::test(SyndromicSurveillance::class)->assertViewHas('successfulDetection', fn ($saved) => $saved->id === $live->id);
    QueueFacade::assertNotPushed(SendSurveillanceSms::class);
    Http::assertNothingSent();
});

it('backfills legacy result evidence without changing counts references settings or original alerts', function () {
    QueueFacade::fake();
    simulatedSurveillanceBaseline();
    app(SurveillanceAdministration::class)->saveFrequency(60);
    $original = app(SurveillanceEngine::class)->run()->results()->sole();
    $alert = SurveillanceAlert::sole();
    $snapshot = $alert->snapshot;
    $calculation = $original->calculation;
    unset($calculation['classification_evidence']);
    $original->update(['calculation' => $calculation]);
    $migration = require database_path('migrations/2026_12_01_143012_add_monitoring_state_to_surveillance_tables.php');
    $migration->down();
    $migration->up();
    $preserved = $original->fresh()->calculation;
    expect($preserved['classification_evidence'])->toHaveCount(18)
        ->and($preserved['baseline_periods'])->toBe($calculation['baseline_periods'])
        ->and($original->fresh()->observed)->toBe(10)->and($original->fresh()->cases()->count())->toBe(10)
        ->and($alert->fresh()->snapshot)->toBe($snapshot)->and(SurveillanceSetting::current()['frequency_minutes'])->toBe(60);
    simulatedSymptomCorrection($original->cases->first()->record, 'Cough');
    app(SurveillanceEngine::class)->run();
    expect($original->fresh()->calculation)->toBe($preserved);
});

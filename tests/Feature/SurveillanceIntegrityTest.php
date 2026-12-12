<?php

use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceClassification;
use App\Models\Symptom;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEngine;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 03:10:00', 'UTC'));
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    Queue::fake();
    Http::preventStrayRequests();
    $this->integrityRule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'Integrity regression', 'description' => null, 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Fever')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'Isolated surveillance integrity test.',
    ]);
    app(SurveillanceAdministration::class)->approve($this->integrityRule->id);
});

/** @param array<string, mixed> $attributes */
function integrityRecord(array $attributes = []): MedicalRecord
{
    $record = MedicalRecordFactory::new()->create(array_replace([
        'diagnosis' => 'Clinical assessment', 'consultation_notes' => '', 'encounter_at' => now()->subHour(),
    ], $attributes));
    $record->patient->update(['surveillance_residence' => 'Alabang']);
    $symptom = Symptom::where('name', 'Fever')->firstOrFail();
    $record->symptoms()->attach($symptom->id, ['symptom_name' => $symptom->name]);

    return $record->fresh();
}

it('excludes explicitly synthetic encounters from actual detection without deleting their evidence', function (array $markers) {
    $record = integrityRecord($markers);
    $run = app(SurveillanceEngine::class)->run('scheduled');
    expect($run->results()->sole()->observed)->toBe(0)
        ->and(MedicalRecord::find($record->getKey()))->not->toBeNull();
})->with([
    'batch' => [['consultation_notes' => 'SYNTHETIC SURVEILLANCE BATCH sewrt-verified']],
    'legacy' => [['consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST. Never use for actual patient care.']],
    'known assessment' => [['diagnosis' => 'FICTIONAL surveillance software assessment']],
    'marked diagnosis' => [['diagnosis' => 'SEW TEST development assessment']],
]);

it('does not treat an unmarked encounter or an old residency timestamp as positive clinical provenance', function () {
    $record = integrityRecord();
    $decision = app(SurveillanceEligibility::class)->decision($record);
    expect($decision['eligible'])->toBeFalse();
    expect(app(SurveillanceEngine::class)->run('scheduled')->eligible_cases)->toBe(0);
});

it('allows an explicitly reviewed clinical encounter without rewriting conflicting residency fields', function () {
    $record = integrityRecord();
    $record->patient->forceFill(['surveillance_residence' => 'Unverified', 'residence_verified_at' => null, 'residence_verified_by' => null])->saveQuietly();
    $record = $record->fresh();
    $before = $record->patient->getRawOriginal();
    $review = app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Verified encounter source and residency against independent records.');
    $record = $record->fresh();
    expect(app(SurveillanceEligibility::class)->decision($record)['eligible'])->toBeTrue()
        ->and($record->patient->getRawOriginal())->toBe($before)
        ->and($review->actor_id)->toBe(auth()->id());
    expect(app(SurveillanceEngine::class)->run('scheduled')->results()->sole()->observed)->toBe(1);
});

it('invalidates eligibility reviews after source residency or approved correction changes', function () {
    $record = integrityRecord();
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Verified source and residency with authorized supporting evidence.');
    $record->patient->update(['address' => 'Changed address requiring another review']);
    expect(app(SurveillanceEligibility::class)->decision($record->fresh())['eligible'])->toBeFalse();
});

it('does not infer synthetic encounters from a patient name and rejects contradictory source attestations', function () {
    $record = integrityRecord();
    $record->patient->update(['first_name' => 'SEW TEST']);
    app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Independently reviewed clinical encounter and residency evidence.');
    expect(app(SurveillanceEligibility::class)->decision($record->fresh())['eligible'])->toBeTrue();
    $record->update(['diagnosis' => 'FICTIONAL surveillance software assessment']);
    app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Attempted clinical attestation of an explicit fictional encounter.');
})->throws(ValidationException::class);

it('preserves saved classifications and snapshots when an approved correction requires a historical revision', function () {
    $record = integrityRecord();
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Independently verified clinical encounter and residency evidence.');
    $run = app(SurveillanceEngine::class)->run('scheduled');
    $classification = SurveillanceClassification::sole();
    $original = $classification->getRawOriginal();
    $snapshot = $run->results()->sole()->getRawOriginal();
    MedicalRecordAddendum::create([
        'medical_record_id' => $record->getKey(), 'patient_id' => $record->patient_id, 'user_id' => auth()->id(),
        'addendum_type' => 'correction', 'corrected_field' => 'symptoms', 'corrected_value' => 'Cough',
        'reason' => 'Approved clinical correction for regression coverage', 'status' => 'approved',
        'content' => 'Approved symptom correction.',
        'approved_by' => auth()->id(), 'approved_at' => now(),
    ]);
    expect(app(SyndromeClassifier::class)->classify($record->fresh()))->toBeEmpty()
        ->and($classification->fresh()->getRawOriginal())->toBe($original)
        ->and($run->results()->sole()->getRawOriginal())->toBe($snapshot);
    expect(app(SurveillanceEligibility::class)->decision($record->fresh())['eligible'])->toBeFalse();
});

it('does not count old classifications as symptom coverage when current structured evidence is missing', function () {
    $record = integrityRecord();
    app(SyndromeClassifier::class)->classify($record);
    $record->symptoms()->detach();
    app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Independently reviewed clinical attendance and residency evidence.');
    $result = app(SurveillanceEngine::class)->run('scheduled')->results()->sole();
    expect($result->calculation['current_coverage'])->toBe(0)
        ->and(SurveillanceClassification::count())->toBe(1);
});

it('keeps historical observations visible when their case links are incomplete and browsing is read only', function () {
    $record = integrityRecord();
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Independently verified clinical encounter and residency evidence.');
    $result = app(SurveillanceEngine::class)->run('scheduled')->results()->sole();
    $result->cases()->detach();
    $before = DB::table('surveillance_results')->get()->toJson();
    $this->get(route('surveillance.history'))->assertOk()->assertSee('Saved observations');
    Livewire::test(SyndromicSurveillance::class)->assertSee('Syndrome monitoring')->assertDontSee('Detection Reliability Details');
    expect(DB::table('surveillance_results')->get()->toJson())->toBe($before)
        ->and($result->fresh()->observed)->toBe(1);
});

it('requires authorized evidence and creates an append only review trail', function () {
    $record = integrityRecord();
    $service = app(SurveillanceEligibility::class);
    $first = $service->review($record, 'Clinical', 'Alabang', 'Source and residency reviewed using independent authorized evidence.');
    $second = $service->review($record->fresh(), 'Unverified', 'Unverified', 'Previous evidence requires another authorized verification review.');
    expect($second->id)->toBeGreaterThan($first->id)
        ->and(SurveillanceAudit::find($first->id))->not->toBeNull()
        ->and($service->decision($record->fresh())['eligible'])->toBeFalse();
    $this->actingAs(User::factory()->create(['role' => 'Local Health Unit Staff']));
    $service->review($record, 'Clinical', 'Alabang', 'Unauthorized eligibility review must not be accepted by this service.');
})->throws(AuthorizationException::class);

it('previews reviews without writes and requires explicit execution before appending one', function () {
    $record = integrityRecord();
    $arguments = ['record' => $record->getKey(), '--reviewer' => auth()->id(), '--provenance' => 'Clinical',
        '--residence' => 'Alabang', '--basis' => 'Independent source documents and residency evidence were reviewed.'];
    $this->artisan('surveillance:review-eligibility', $arguments)->assertSuccessful();
    expect(SurveillanceAudit::where('action', SurveillanceEligibility::REVIEW_ACTION)->count())->toBe(0);
    $this->artisan('surveillance:review-eligibility', $arguments + ['--execute' => true])->assertSuccessful();
    expect(SurveillanceAudit::where('action', SurveillanceEligibility::REVIEW_ACTION)->count())->toBe(1)
        ->and(app(SurveillanceEligibility::class)->decision($record->fresh())['eligible'])->toBeTrue();
});

it('protects review evidence from updates and deletions', function (string $operation) {
    $review = app(SurveillanceEligibility::class)->review(integrityRecord(), 'Clinical', 'Alabang', 'Independent source documents and residency evidence were reviewed.');
    if ($operation === 'delete') {
        $review->delete();
    } else {
        $review->update(['details' => []]);
    }
})->with(['update', 'delete'])->throws(LogicException::class);

it('does not reuse an older definition as valid current coverage or overwrite its original rule reference', function () {
    $record = integrityRecord();
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Independent source documents and residency evidence were reviewed.');
    $original = app(SyndromeClassifier::class)->classify($record)->sole();
    $before = $original->getRawOriginal();
    $newRule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'Integrity regression', 'description' => null, 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Cough')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'Isolated replacement definition testing historical provenance.',
    ], $this->integrityRule->syndrome_category_id);
    app(SurveillanceAdministration::class)->approve($newRule->id);
    $result = app(SurveillanceEngine::class)->run('scheduled')->results()->sole();
    expect($result->observed)->toBe(0)->and($result->calculation['current_coverage'])->toBe(0)
        ->and($original->fresh()->getRawOriginal())->toBe($before);
});

it('does not reuse a saved match after structured symptoms change even after source review is renewed', function () {
    $record = integrityRecord();
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Independent source documents and residency evidence were reviewed.');
    app(SurveillanceEngine::class)->run('scheduled');
    $classification = SurveillanceClassification::sole();
    $before = $classification->getRawOriginal();
    $cough = Symptom::where('name', 'Cough')->firstOrFail();
    $record->symptoms()->sync([$cough->id => ['symptom_name' => $cough->name]]);
    app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Source and residency reviewed again after the clinical record changed.');
    $result = app(SurveillanceEngine::class)->run('console')->results()->sole();
    expect($result->observed)->toBe(0)->and($result->calculation['current_coverage'])->toBe(0)
        ->and($classification->fresh()->getRawOriginal())->toBe($before);
});

it('preserves classifications referenced only by historical baseline evidence after case links are absent', function () {
    $record = integrityRecord();
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Independent source documents and residency evidence were reviewed.');
    $result = app(SurveillanceEngine::class)->run('scheduled')->results()->sole();
    $classification = SurveillanceClassification::sole();
    $before = $classification->getRawOriginal();
    $result->cases()->detach();
    $result->update(['calculation' => ['baseline_periods' => [['episode_classification_ids' => [$classification->id]]]]]);
    MedicalRecordAddendum::create([
        'medical_record_id' => $record->getKey(), 'patient_id' => $record->patient_id, 'user_id' => auth()->id(),
        'addendum_type' => 'correction', 'corrected_field' => 'symptoms', 'corrected_value' => 'Cough',
        'reason' => 'Approved clinical correction for baseline preservation testing', 'content' => 'Approved correction.',
        'status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now(),
    ]);
    expect(app(SyndromeClassifier::class)->classify($record->fresh()))->toBeEmpty()
        ->and($classification->fresh()->getRawOriginal())->toBe($before);
});

it('counts identical approved rule versions without rewriting saved classifications or results', function () {
    $record = integrityRecord();
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Independent encounter source and residency evidence reviewed.');
    $originalRun = app(SurveillanceEngine::class)->run('console');
    $classification = SurveillanceClassification::sole();
    $classificationBefore = $classification->getRawOriginal();
    $resultBefore = $originalRun->results()->sole()->getRawOriginal();
    $newRule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'Integrity regression', 'description' => null, 'is_active' => true,
        'symptom_ids' => $this->integrityRule->symptoms->modelKeys(), 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(16)->toDateString(),
        'rationale' => 'Identical mapping with an earlier effective date for reviewed historical comparison.',
    ], $this->integrityRule->syndrome_category_id);
    app(SurveillanceAdministration::class)->approve($newRule->id);
    $result = app(SurveillanceEngine::class)->run('console')->results()->sole();
    expect($result->observed)->toBe(1)->and($result->calculation['current_coverage'])->toEqual(1)
        ->and($result->syndrome_rule_version_id)->toBe($newRule->id)
        ->and($result->calculation['compatible_rule_version_ids'])->toEqualCanonicalizing([$this->integrityRule->id, $newRule->id])
        ->and($result->cases()->sole()->getKey())->toBe($classification->getKey())
        ->and($classification->fresh()->getRawOriginal())->toBe($classificationBefore)
        ->and($originalRun->results()->sole()->getRawOriginal())->toBe($resultBefore)
        ->and($result->calculation['classification_evidence'][$classification->getKey()]['syndrome_rule_version_id'])->toBe($this->integrityRule->id);
});

it('does not combine versions with changed minimum matches or saved symptom labels', function (string $change) {
    $administration = app(SurveillanceAdministration::class);
    $symptomIds = Symptom::whereIn('name', ['Fever', 'Cough'])->pluck('id')->all();
    $data = [
        'name' => 'Integrity regression', 'description' => null, 'is_active' => true,
        'symptom_ids' => $symptomIds, 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(),
        'rationale' => 'Rule equivalence regression using two structured symptoms.',
    ];
    $oldRule = $administration->saveDefinition($data, $this->integrityRule->syndrome_category_id);
    $administration->approve($oldRule->id);
    $record = integrityRecord();
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Independent encounter source and residency evidence reviewed.');
    app(SurveillanceEngine::class)->run('console');
    $classification = SurveillanceClassification::sole();
    $before = $classification->getRawOriginal();
    $newRule = $administration->saveDefinition(array_replace($data, ['minimum_matches' => $change === 'minimum' ? 2 : 1]), $this->integrityRule->syndrome_category_id);
    if ($change === 'label') {
        $newRule->symptoms()->updateExistingPivot($symptomIds[0], ['symptom_name' => 'Changed symptom interpretation']);
    }
    $administration->approve($newRule->id);
    $result = app(SurveillanceEngine::class)->run('console')->results()->sole();
    expect($result->observed)->toBe(0)->and($result->calculation['current_coverage'])->toEqual(0)
        ->and($result->calculation['compatible_rule_version_ids'])->toBe([$newRule->id])
        ->and($classification->fresh()->getRawOriginal())->toBe($before);
})->with(['minimum', 'label']);

it('honors the selected effective date even when an older mapping is identical', function () {
    $record = integrityRecord([
        'encounter_at' => now()->subDay(), 'consultation_date' => now('Asia/Manila')->subDay()->toDateString(),
    ]);
    app(SurveillanceEligibility::class)->review($record, 'Clinical', 'Alabang', 'Independent encounter source and residency evidence reviewed.');
    app(SurveillanceEngine::class)->run('console');
    $newRule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'Integrity regression', 'description' => null, 'is_active' => true,
        'symptom_ids' => $this->integrityRule->symptoms->modelKeys(), 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->toDateString(), 'rationale' => 'Identical mapping with later applicability must exclude older encounters.',
    ], $this->integrityRule->syndrome_category_id);
    app(SurveillanceAdministration::class)->approve($newRule->id);
    $result = app(SurveillanceEngine::class)->run('console')->results()->sole();
    expect($result->observed)->toBe(0)->and($result->calculation['current_coverage'])->toEqual(0);
});

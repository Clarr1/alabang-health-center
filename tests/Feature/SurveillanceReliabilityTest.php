<?php

use App\Livewire\SyndromicSurveillance;
use App\Models\SurveillanceResult;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEngine;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 03:10:00', 'UTC'));
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    Queue::fake();
    Http::preventStrayRequests();
});

/**
 * @param  array<string, mixed>  $calculation
 * @param  array<string, mixed>  $settings
 */
function reliabilitySnapshot(array $calculation = [], array $settings = [], bool $selectedRule = true, ?float $expected = null): SurveillanceResult
{
    $category = SyndromeCategory::factory()->create();
    $rule = SyndromeRuleVersion::create([
        'syndrome_category_id' => $category->id, 'version' => 1, 'minimum_matches' => 1,
        'applies_from' => now()->subWeeks(14), 'approved_at' => $selectedRule ? now()->subWeek() : null,
        'approved_by' => $selectedRule ? auth()->id() : null, 'rationale' => 'Isolated diagnostic regression definition',
    ]);
    $run = SurveillanceRun::create([
        'source' => 'scheduled', 'status' => 'Completed', 'window_start' => now()->subHours(48), 'window_end' => now(),
        'settings' => array_replace(config('surveillance.defaults'), ['settings_reviewed' => true], $settings),
        'eligible_cases' => 99, 'finished_at' => now(),
    ]);

    return $run->results()->create([
        'syndrome_category_id' => $category->id, 'syndrome_rule_version_id' => $selectedRule ? $rule->id : null,
        'syndrome_name' => $category->name, 'observed' => 0, 'expected' => $expected,
        'outcome' => $expected === null ? 'Insufficient Data' : 'Normal',
        'reason' => $selectedRule ? 'Current attendance or structured-symptom coverage is below the configured reliability requirement.'
            : 'A healthcare professional must approve a syndrome definition before detection.',
        'calculation' => array_replace([
            'current_attendance' => 2, 'current_coverage' => 1,
            'baseline_periods' => array_fill(0, 4, ['count' => 0, 'coverage' => 1]), 'rejected_periods' => 8,
            'minimum_case_threshold' => 10, 'threshold_reached' => false,
            'classification_evidence' => ['private' => ['diagnosis' => 'DO NOT EXPOSE THIS CLINICAL EVIDENCE']],
        ], $calculation),
    ]);
}

it('shows a simple monitoring status while retaining saved reliability evidence', function () {
    $result = reliabilitySnapshot();
    $page = Livewire::test(SyndromicSurveillance::class)
        ->assertSee('Not enough data')->assertSee('Not enough reliable data')->assertSee('View trend')
        ->assertDontSee('Detection Reliability Details')->assertDontSee('2 / 5 required')->assertDontSee('4 / 8 required')
        ->assertDontSee('Current eligible encounters')->assertDontSee('Current structured-symptom coverage')
        ->assertDontSee('Qualifying historical periods')->assertDontSee('Matching baseline episodes')
        ->assertDontSee('DO NOT EXPOSE THIS CLINICAL EVIDENCE');
    $details = $page->viewData('reliabilityDetails')->get($result->id);
    $checks = collect($details['checks'])->keyBy('label');
    expect($details['expected_explanation'])->toContain('No matching historical episodes', 'Expected value unavailable')
        ->and($checks['Current structured-symptom coverage']['value'])->toBe('100% / 80% required')
        ->and($details['failures'])->toHaveCount(3)
        ->and($checks['Current eligible encounters']['state'])->toBe('Failed')
        ->and($checks['Historical baseline coverage']['state'])->toBe('Passed')
        ->and($checks['Rejected historical period details']['state'])->toBe('Unavailable');
    expect($page->viewData('results')->sole()->calculation)->not->toHaveKey('classification_evidence');
});

it('uses saved settings rather than todays thresholds and retains each saved historical coverage', function () {
    $result = reliabilitySnapshot([
        'current_attendance' => 6, 'current_coverage' => 0.65,
        'baseline_periods' => [['count' => 2, 'coverage' => 0.85], ['count' => 1, 'coverage' => 0.95]],
    ], ['minimum_attendance' => 7, 'minimum_periods' => 4, 'minimum_coverage' => 0.9]);
    $page = Livewire::test(SyndromicSurveillance::class)->assertSee('Not enough data');
    $checks = collect($page->viewData('reliabilityDetails')->get($result->id)['checks'])->keyBy('label');
    expect($checks['Current eligible encounters']['value'])->toBe('6 / 7 required')
        ->and($checks['Qualifying historical periods']['value'])->toBe('2 / 4 required')
        ->and($checks['Current structured-symptom coverage']['value'])->toBe('65% / 90% required')
        ->and($checks['Historical baseline coverage']['value'])->toBe('Period 1: 85%; Period 2: 95% / 90% required per period')
        ->and($checks['Historical baseline coverage']['state'])->toBe('Failed')
        ->and($checks['Matching baseline episodes']['value'])->toBe('3');
});

it('explains unapproved and missing definitions without marking dependent checks as failed', function (bool $deleteDraft) {
    $result = reliabilitySnapshot(selectedRule: false);
    if ($deleteDraft) {
        SyndromeRuleVersion::where('syndrome_category_id', $result->syndrome_category_id)->delete();
    }
    $page = Livewire::test(SyndromicSurveillance::class)->assertSee('Not enough data');
    $checks = collect($page->viewData('reliabilityDetails')->get($result->id)['checks'])->keyBy('label');
    expect($checks['Approved, effective definition']['explanation'])->toContain('No approved and currently effective definition', 'Unapproved definitions cannot be used')
        ->and($checks['Approved, effective definition']['state'])->toBe('Failed')
        ->and($checks['Qualifying historical periods']['state'])->toBe('Not applicable')
        ->and($checks['Matching baseline episodes']['state'])->toBe('Not applicable');
})->with([false, true]);

it('keeps missing legacy evidence unavailable rather than filling it with zeros or current settings', function () {
    $result = reliabilitySnapshot();
    $result->update(['calculation' => [], 'syndrome_rule_version_id' => null, 'reason' => 'Legacy evidence was not retained.']);
    $result->run->update(['settings' => []]);
    $page = Livewire::test(SyndromicSurveillance::class)->assertSee('Not enough data')->assertDontSee('0 / 5 required');
    $details = $page->viewData('reliabilityDetails')->get($result->id);
    expect($details['stored_reason'])->toBe('Legacy evidence was not retained.')
        ->and(collect($details['checks'])->firstWhere('label', 'Current eligible encounters')['explanation'])->toContain('Unique patient counts are not substituted')
        ->and($details['failures'])->toBe([])
        ->and(collect($details['checks'])->firstWhere('label', 'Approved, effective definition')['state'])->toBe('Unavailable');
});

it('does not invent historical coverage when no periods qualified or when coverage evidence is incomplete', function (array $periods) {
    $result = reliabilitySnapshot(['baseline_periods' => $periods]);
    $page = Livewire::test(SyndromicSurveillance::class)->assertSee('Not enough data');
    $checks = collect($page->viewData('reliabilityDetails')->get($result->id)['checks'])->keyBy('label');
    expect($checks['Historical baseline coverage']['value'])->toBe('No saved coverage measurements')
        ->and($checks['Historical baseline coverage']['state'])->toBe('Unavailable')
        ->and($checks['Qualifying historical periods']['value'])->toBe(count($periods).' / 8 required');
})->with(['no accepted periods' => [[]], 'missing coverage' => [[['count' => 1]]]]);

it('reports a saved expected value without turning below-minimum case counts into a reliability failure', function () {
    $result = reliabilitySnapshot([
        'current_attendance' => 5, 'current_coverage' => 0.8, 'rejected_periods' => 0,
        'baseline_periods' => array_fill(0, 8, ['count' => 1, 'coverage' => 0.8]),
    ], expected: 1.0);
    $page = Livewire::test(SyndromicSurveillance::class)->assertSee('1.00');
    expect($page->viewData('reliabilityDetails')->get($result->id)['expected_explanation'])->toBe('The expected value was calculated and saved with this check.');
    expect($page->viewData('reliabilityDetails')->get($result->id)['failures'])->toBe([]);
});

it('matches the actual detector evaluation and browsing does not mutate results alerts or history', function () {
    $rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'Diagnostic evaluator regression', 'description' => null, 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Fever')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'Isolated diagnostic evaluation test.',
    ]);
    app(SurveillanceAdministration::class)->approve($rule->id);
    $settings = SurveillanceSetting::current();
    app(SurveillanceAdministration::class)->saveSettings(array_replace($settings, ['settings_reviewed' => true]));
    for ($index = 0; $index < 2; $index++) {
        $record = MedicalRecordFactory::new()->create();
        $record->patient->update(['surveillance_residence' => 'Alabang']);
        $symptom = Symptom::where('name', 'Fever')->firstOrFail();
        $record->symptoms()->attach($symptom->id, ['symptom_name' => $symptom->name]);
    }
    $run = app(SurveillanceEngine::class)->run('scheduled');
    $result = $run->results()->sole();
    $tables = ['surveillance_results', 'surveillance_runs', 'surveillance_alerts', 'surveillance_classifications', 'surveillance_result_cases', 'surveillance_events', 'surveillance_settings', 'syndrome_rule_versions'];
    $before = collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->toJson()]);
    $page = Livewire::test(SyndromicSurveillance::class);
    $checks = collect($page->viewData('reliabilityDetails')->get($result->id)['checks'])->keyBy('label');
    expect($checks['Current eligible encounters']['value'])->toBe($result->calculation['current_attendance'].' / 5 required')
        ->and($checks['Qualifying historical periods']['value'])->toBe(count($result->calculation['baseline_periods']).' / 8 required')
        ->and($result->expected)->toBeNull()->and($result->outcome)->toBe('Insufficient Data');
    $page->call('$refresh');
    foreach ($before as $table => $contents) {
        expect(DB::table($table)->get()->toJson())->toBe($contents);
    }
    Http::assertNothingSent();
});

it('keeps reliability explanations within existing surveillance permissions', function () {
    reliabilitySnapshot();
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $this->get(route('surveillance.index'))->assertOk()->assertSee('Syndrome monitoring')->assertDontSee('Detection Reliability Details');
    $this->actingAs(User::factory()->create(['role' => 'Local Health Unit Staff']));
    $this->get(route('surveillance.index'))->assertForbidden();
    Livewire::test(SyndromicSurveillance::class)->assertForbidden();
});

it('loads definition metadata in one query across multiple syndrome reliability panels', function () {
    $first = reliabilitySnapshot();
    $second = reliabilitySnapshot();
    $second->run->results()->save($first->replicate(['chart_summary']));
    $ruleQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$ruleQueries): void {
        if (str_contains($query->sql, 'syndrome_rule_versions')) {
            $ruleQueries++;
        }
    });

    Livewire::test(SyndromicSurveillance::class)->assertViewHas('reliabilityDetails', fn ($details): bool => $details->count() === 2);
    expect($ruleQueries)->toBe(1);
});

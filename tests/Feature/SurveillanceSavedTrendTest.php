<?php

use App\Livewire\SyndromicSurveillance;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

class SurveillanceHistoryTestComponent extends SyndromicSurveillance
{
    public function mount(?int $alertId = null): void
    {
        parent::mount($alertId);
        $this->section = 'history';
    }
}

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $runAttributes
 */
function savedTrendSnapshot(SyndromeCategory $category, CarbonImmutable $end, int $observed, array $attributes = [], array $runAttributes = []): SurveillanceRun
{
    $run = SurveillanceRun::create(array_replace([
        'source' => 'scheduled', 'status' => 'Completed', 'window_start' => $end->subHours(48),
        'window_end' => $end, 'settings' => [], 'finished_at' => $end,
    ], $runAttributes));
    $run->results()->create(array_replace([
        'syndrome_category_id' => $category->id, 'syndrome_name' => $category->name,
        'observed' => $observed, 'expected' => 2.0, 'outcome' => 'Watch',
        'reason' => 'SIMULATED regression fixture',
        'calculation' => ['minimum_case_threshold' => 10, 'threshold_reached' => $observed >= 10],
    ], $attributes));

    return $run;
}

it('keeps the earlier increase visible through unchanged checks and still plots decreases', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'SIMULATED stable trend', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    savedTrendSnapshot($category, $end, 3);
    savedTrendSnapshot($category, $end->addMinute(), 12);
    $page = Livewire::test(SyndromicSurveillance::class);
    $originalCharts = $page->viewData('overviewCharts');
    for ($minute = 2; $minute <= 125; $minute++) {
        $latest = savedTrendSnapshot($category, $end->addMinutes($minute), 12);
    }

    $page->call('$refresh')->assertViewHas('overviewCharts', $originalCharts)
        ->assertViewHas('latest', fn (SurveillanceRun $run): bool => $run->id === $latest->id);
    expect(SurveillanceRun::count())->toBe(126);

    savedTrendSnapshot($category, $end->addMinutes(126), 4);
    $page->call('$refresh')->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [3, 12, 4]);
    $page->set('from', '2026-11-09')->set('to', '2026-11-09')
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [3, 12, 4]);
});

it('preserves changes in comparisons thresholds and warnings even when counts are unchanged', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'SIMULATED changing comparison', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    savedTrendSnapshot($category, $end, 12);
    savedTrendSnapshot($category, $end->addMinute(), 12, ['expected' => null]);
    savedTrendSnapshot($category, $end->addMinutes(2), 12, ['expected' => null]);
    savedTrendSnapshot($category, $end->addMinutes(3), 12, ['expected' => null, 'outcome' => 'Alert']);
    $lastCategoryRun = savedTrendSnapshot($category, $end->addMinutes(4), 12, [
        'expected' => null, 'outcome' => 'Alert',
        'calculation' => ['minimum_case_threshold' => 11, 'threshold_reached' => true],
    ]);
    $otherCategory = SyndromeCategory::create(['name' => 'SIMULATED other trend', 'is_active' => true]);
    savedTrendSnapshot($otherCategory, $end->addMinutes(5), 12);
    $lastRun = savedTrendSnapshot($otherCategory, $end->addMinutes(6), 12);
    $lastRun->results()->save($lastCategoryRun->results()->first()->replicate(['chart_summary']));

    Livewire::test(SyndromicSurveillance::class)->set('syndromeFilter', (string) $category->id)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['expected'] === [2.0, null, null, null]
            && $charts['trend']['minimum'] === [10, 10, 10, 11]
            && $charts['trend']['outcomes'] === ['Watch', 'Watch', 'Alert', 'Alert']);
    Livewire::test(SyndromicSurveillance::class)->set('syndromeFilter', (string) $otherCategory->id)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [12]);
});

it('plots saved 48-hour checks with their original counts comparisons and minimums', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'SIMULATED saved trend', 'is_active' => true]);
    foreach ([3, 42, 0] as $index => $observed) {
        $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC')->addDays($index);
        $run = SurveillanceRun::create([
            'source' => 'console', 'status' => 'Completed', 'window_start' => $end->subHours(48),
            'window_end' => $end, 'settings' => [], 'finished_at' => $end,
        ]);
        $run->results()->create([
            'syndrome_category_id' => $category->id, 'syndrome_name' => $category->name,
            'observed' => $observed, 'expected' => $index === 2 ? null : 2.0,
            'outcome' => 'Insufficient Data', 'reason' => 'SIMULATED regression fixture',
            'calculation' => ['minimum_case_threshold' => 10, 'threshold_reached' => $observed >= 10],
        ]);
    }

    Livewire::test(SyndromicSurveillance::class)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [3, 42, 0]
            && $charts['trend']['expected'] === [2.0, 2.0, null]
            && $charts['trend']['minimum'] === [10, 10, 10]
            && $charts['trend']['labels'] === ['09 Nov 2026 18:00', '10 Nov 2026 18:00', '11 Nov 2026 18:00'])
        ->assertSee('Up to 24 saved changes')
        ->assertSee('What this pattern means')
        ->assertSee('Each point is a rolling 48-hour count');
});

it('keeps compact chart summaries synchronized without discarding calculation evidence', function () {
    $category = SyndromeCategory::create(['name' => 'SIMULATED compact summary', 'is_active' => true]);
    $calculation = ['minimum_case_threshold' => 10, 'threshold_reached' => false, 'classification_evidence' => ['preserved' => str_repeat('evidence ', 1000)]];
    $run = savedTrendSnapshot($category, CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC'), 3, ['calculation' => $calculation]);
    $result = $run->results()->sole();
    $summary = json_decode($result->chart_summary, true);
    expect($summary['observed'])->toBe(3)->and($summary['minimum'])->toBe(10)
        ->and($summary)->not->toHaveKey('classification_evidence');

    $calculation['minimum_case_threshold'] = 12;
    $calculation['threshold_reached'] = true;
    DB::table('surveillance_results')->where('id', $result->id)->update([
        'observed' => 15, 'expected' => null, 'outcome' => 'Alert', 'calculation' => json_encode($calculation),
    ]);
    $result->refresh();
    $summary = json_decode($result->chart_summary, true);
    expect($summary['observed'])->toBe(15)->and($summary['expected'])->toBeNull()
        ->and($summary['outcome'])->toBe('Alert')->and($summary['minimum'])->toBe(12)
        ->and((bool) $summary['threshold_reached'])->toBeTrue()
        ->and($result->calculation)->toBe($calculation);
});

it('applies syndrome and date filters before limiting saved chart changes', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'SIMULATED selected history', 'is_active' => true]);
    $other = SyndromeCategory::create(['name' => 'SIMULATED busy history', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    savedTrendSnapshot($category, $end, 3);
    $selectedRun = savedTrendSnapshot($category, $end->addDay(), 12);
    for ($minute = 0; $minute < 125; $minute++) {
        $latest = savedTrendSnapshot($other, $end->addDays(2)->addMinutes($minute), $minute);
    }
    $latest->results()->save($selectedRun->results()->sole()->replicate(['chart_summary']));

    Livewire::test(SyndromicSurveillance::class)->set('syndromeFilter', (string) $category->id)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [3, 12])
        ->set('from', '2026-11-10')->set('to', '2026-11-10')
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [12]);
});

it('applies overview trend focus before limits independently of other syndrome activity', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'Quiet syndrome', 'is_active' => true]);
    $other = SyndromeCategory::create(['name' => 'Busy syndrome', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    savedTrendSnapshot($category, $end, 3);
    $selected = savedTrendSnapshot($category, $end->addDay(), 12);
    for ($minute = 0; $minute < 125; $minute++) {
        $latest = savedTrendSnapshot($other, $end->addDays(2)->addMinutes($minute), $minute);
    }
    $latest->results()->save($selected->results()->sole()->replicate(['chart_summary']));

    Livewire::test(SyndromicSurveillance::class)->set('trendCategoryId', (string) $category->id)
        ->assertSet('syndromeFilter', '')
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [3, 12])
        ->assertViewHas('trends', fn ($trends): bool => $trends->keys()->all() === [$category->id])
        ->set('from', '2026-11-10')->set('to', '2026-11-10')
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [12]);
});

it('orders backdated history by window and result id and groups renamed snapshots by category', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'Current syndrome name', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    $later = savedTrendSnapshot($category, $end->addDays(2), 4);
    $oldest = savedTrendSnapshot($category, $end, 1, ['syndrome_name' => 'Previous syndrome name']);
    $replay = savedTrendSnapshot($category, $end->addDay(), 2, [], ['source' => 'console', 'is_replay' => true]);
    $sameTime = savedTrendSnapshot($category, $end->addDay(), 3, ['expected' => null], ['source' => 'console', 'is_replay' => true]);
    $latest = savedTrendSnapshot($category, $end->addDays(3), 5);
    $expectedIds = collect([$oldest, $replay, $sameTime, $later, $latest])->map(fn ($run): int => $run->results()->sole()->id)->all();

    $page = Livewire::test(SurveillanceHistoryTestComponent::class)
        ->assertViewHas('trends', fn ($trends): bool => $trends->count() === 1
            && $trends->get($category->id)->pluck('id')->all() === $expectedIds)
        ->assertViewHas('observations', fn ($observations): bool => $observations->pluck('id')->all() === array_reverse($expectedIds))
        ->assertSee('Historical replay')->assertSee('Ordinary detection')->assertSee('Not available');
    $page->set('observationType', 'replay')
        ->assertViewHas('observations', fn ($observations): bool => $observations->pluck('observed')->all() === [3, 2])
        ->assertViewHas('runs', fn ($runs): bool => $runs->pluck('id')->all() === [$sameTime->id, $replay->id]);
    $page->set('observationType', 'ordinary')
        ->assertViewHas('observations', fn ($observations): bool => $observations->pluck('observed')->all() === [5, 4, 1]);
    Livewire::test(SyndromicSurveillance::class)
        ->assertViewHas('latest', fn ($run): bool => $run->id === $latest->id)
        ->assertViewHas('overviewCharts', fn (array $charts): bool => $charts['trend']['observed'] === [1, 4, 5]);
    $this->get(route('surveillance.history'))->assertOk()->assertSee('Saved observations')->assertSee('Historical replay');
});

it('limits changes by observation date rather than insertion order', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'Backdated series', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    for ($minute = 0; $minute < 125; $minute++) {
        savedTrendSnapshot($category, $end->addMinutes($minute), $minute);
    }
    savedTrendSnapshot($category, $end->subDay(), 999, [], ['is_replay' => true]);

    Livewire::test(SurveillanceHistoryTestComponent::class)->set('syndromeFilter', (string) $category->id)
        ->assertViewHas('trends', fn ($trends): bool => $trends->get($category->id)->pluck('observed')->all() === range(5, 124));
});

it('paginates unchanged observations and checks independently without modifying saved surveillance data', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'Unchanged observations', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    $ids = [];
    for ($index = 0; $index < 45; $index++) {
        $run = savedTrendSnapshot($category, $end, 7, ['expected' => null]);
        $ids[] = $run->results()->sole()->id;
    }
    $tables = ['surveillance_runs', 'surveillance_results', 'surveillance_classifications', 'surveillance_result_cases',
        'surveillance_alerts', 'syndrome_rule_versions', 'syndrome_rule_symptoms', 'surveillance_settings'];
    $before = collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->toJson()]);

    $page = Livewire::test(SurveillanceHistoryTestComponent::class)
        ->assertViewHas('observations', fn ($observations): bool => $observations->total() === 45
            && $observations->count() === 20 && $observations->pluck('expected')->every(fn ($value): bool => $value === null))
        ->assertViewHas('trends', fn ($trends): bool => $trends->get($category->id)->count() === 1);
    $seen = $page->viewData('observations')->pluck('id')->all();
    $page->call('nextPage', 'observationsPage')->assertViewHas('runs', fn ($runs): bool => $runs->currentPage() === 1);
    $seen = array_merge($seen, $page->viewData('observations')->pluck('id')->all());
    $page->call('nextPage', 'observationsPage');
    $seen = array_merge($seen, $page->viewData('observations')->pluck('id')->all());
    expect($seen)->toBe(array_reverse($ids))->and(array_unique($seen))->toHaveCount(45);

    $runIds = $page->viewData('runs')->pluck('id')->all();
    $page->call('nextPage', 'runsPage')->assertViewHas('observations', fn ($observations): bool => $observations->currentPage() === 3);
    $runIds = array_merge($runIds, $page->viewData('runs')->pluck('id')->all());
    $page->call('nextPage', 'runsPage');
    $runIds = array_merge($runIds, $page->viewData('runs')->pluck('id')->all());
    expect($runIds)->toBe(SurveillanceRun::orderByDesc('id')->pluck('id')->all());
    $page->set('syndromeFilter', (string) $category->id)
        ->assertViewHas('observations', fn ($observations): bool => $observations->currentPage() === 1)
        ->assertViewHas('runs', fn ($runs): bool => $runs->currentPage() === 1)
        ->call('nextPage', 'observationsPage')->call('nextPage', 'runsPage')->call('clearFilters')
        ->assertViewHas('observations', fn ($observations): bool => $observations->currentPage() === 1)
        ->assertViewHas('runs', fn ($runs): bool => $runs->currentPage() === 1);

    foreach ($before as $table => $contents) {
        expect(DB::table($table)->get()->toJson())->toBe($contents);
    }
});

it('filters saved observations and run history using Manila window dates syndrome and replay metadata', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'Date filtered category', 'is_active' => true]);
    $other = SyndromeCategory::create(['name' => 'Other category', 'is_active' => true]);
    $midnight = CarbonImmutable::parse('2026-11-10 00:00:00', 'Asia/Manila')->utc();
    savedTrendSnapshot($category, $midnight->subSecond(), 1);
    $first = savedTrendSnapshot($category, $midnight, 2);
    $last = savedTrendSnapshot($category, $midnight->addDay()->subSecond(), 3, [], ['is_replay' => true]);
    savedTrendSnapshot($category, $midnight->addDay(), 4);
    savedTrendSnapshot($other, $midnight, 5);
    savedTrendSnapshot($category, $midnight, 6, [], ['status' => 'Failed']);

    Livewire::test(SurveillanceHistoryTestComponent::class)->set('syndromeFilter', (string) $category->id)
        ->set('from', '2026-11-10')->set('to', '2026-11-10')
        ->assertViewHas('observations', fn ($observations): bool => $observations->pluck('observed')->all() === [3, 2])
        ->assertViewHas('trends', fn ($trends): bool => $trends->get($category->id)->pluck('observed')->all() === [2, 3])
        ->set('observationType', 'replay')
        ->assertViewHas('observations', fn ($observations): bool => $observations->sole()->surveillance_run_id === $last->id)
        ->assertViewHas('runs', fn ($runs): bool => $runs->pluck('id')->all() === [$last->id])
        ->set('observationType', 'ordinary')
        ->assertViewHas('observations', fn ($observations): bool => $observations->sole()->surveillance_run_id === $first->id);
});

it('preserves surveillance history permissions and keeps execution details restricted to administrators', function () {
    $category = SyndromeCategory::create(['name' => 'Restricted history', 'is_active' => true]);
    savedTrendSnapshot($category, CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC'), 2);
    $this->get(route('surveillance.history'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $this->get(route('surveillance.history'))->assertOk()->assertSee('Saved observations')->assertDontSee('Recent detection checks');
    Livewire::test(SurveillanceHistoryTestComponent::class)->assertViewHas('runs', fn ($runs): bool => $runs === null)
        ->assertViewHas('observations', fn ($observations): bool => $observations->total() === 1)
        ->call('detect')->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'Local Health Unit Staff']));
    $this->get(route('surveillance.history'))->assertForbidden();
    Livewire::test(SurveillanceHistoryTestComponent::class)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'Doctor', 'is_active' => false]));
    $this->get(route('surveillance.history'))->assertForbidden();
});

it('searches saved syndrome names as the search changes and resets observation pagination', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $category = SyndromeCategory::create(['name' => 'Febrile', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    for ($index = 0; $index < 21; $index++) {
        savedTrendSnapshot($category, $end->addMinutes($index), 3);
    }
    savedTrendSnapshot($category, $end, 2, ['syndrome_name' => 'Saved Respiratory classification']);

    $page = Livewire::test(SurveillanceHistoryTestComponent::class)
        ->assertSee('Search observations')
        ->assertSee('wire:model.live.debounce.300ms="observationSearch"', false)
        ->call('nextPage', 'observationsPage')
        ->set('observationSearch', ' Respiratory ')
        ->assertHasNoErrors()
        ->assertViewHas('observations', fn ($observations): bool => $observations->currentPage() === 1
            && $observations->sole()->syndrome_name === 'Saved Respiratory classification')
        ->set('observationSearch', 'No matching syndrome')
        ->assertSee('No saved observations match these filters.')
        ->assertViewHas('observations', fn ($observations): bool => $observations->total() === 0)
        ->set('observationSearch', 'Febrile')
        ->assertViewHas('observations', fn ($observations): bool => $observations->total() === 21)
        ->set('observationSearch', '')
        ->assertViewHas('observations', fn ($observations): bool => $observations->total() === 22)
        ->call('clearFilters')->assertSet('observationSearch', '')
        ->assertViewHas('observations', fn ($observations): bool => $observations->total() === 22);

    $page->set('observationSearch', str_repeat('a', 256))
        ->assertHasErrors(['observationSearch' => 'max']);
});

it('keeps ordinary and replay observations distinct even when their chart states are identical', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::create(['name' => 'Replay provenance', 'is_active' => true]);
    $end = CarbonImmutable::parse('2026-11-09 10:00:00', 'UTC');
    savedTrendSnapshot($category, $end, 3);
    savedTrendSnapshot($category, $end->addMinute(), 3, [], ['source' => 'console', 'is_replay' => true]);
    savedTrendSnapshot($category, $end->addMinutes(2), 3, [], ['source' => 'console', 'is_replay' => true]);

    Livewire::test(SurveillanceHistoryTestComponent::class)
        ->assertViewHas('trends', fn ($trends): bool => $trends->get($category->id)->pluck('observed')->all() === [3, 3])
        ->assertViewHas('observations', fn ($observations): bool => $observations->total() === 3)
        ->set('observationType', 'replay')
        ->assertViewHas('observations', fn ($observations): bool => $observations->total() === 2);
});

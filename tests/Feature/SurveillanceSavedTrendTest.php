<?php

use App\Livewire\SyndromicSurveillance;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** @param array<string, mixed> $attributes */
function savedTrendSnapshot(SyndromeCategory $category, CarbonImmutable $end, int $observed, array $attributes = []): SurveillanceRun
{
    $run = SurveillanceRun::create([
        'source' => 'scheduled', 'status' => 'Completed', 'window_start' => $end->subHours(48),
        'window_end' => $end, 'settings' => [], 'finished_at' => $end,
    ]);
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

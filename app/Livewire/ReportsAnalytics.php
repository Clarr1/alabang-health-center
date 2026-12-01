<?php

namespace App\Livewire;

use App\Services\HealthCenterReport;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Reports & Analytics')]
class ReportsAnalytics extends Component
{
    public string $period = 'month';

    public string $from = '';

    public string $to = '';

    #[Locked]
    public string $appliedFrom = '';

    #[Locked]
    public string $appliedTo = '';

    #[Locked]
    public int $revision = 0;

    /** @var array<string, array{from: string, to: string}> */
    public array $chartFilters = [];

    /** @var array<string, array{from: string, to: string, revision: int}> */
    #[Locked]
    public array $chartRanges = [];

    public function mount(): void
    {
        Gate::authorize('reports-view');
        $this->applyPreset();
    }

    public function updatedPeriod(): void
    {
        Gate::authorize('reports-view');
        $this->validate(['period' => ['required', Rule::in(['today', 'week', 'month', 'year', 'custom'])]]);
        if ($this->period !== 'custom') {
            $this->applyPreset();
        }
    }

    private function applyPreset(): void
    {
        $range = app(HealthCenterReport::class)->preset($this->period);
        $this->from = $range['from'];
        $this->to = $range['to'];
        $this->generate();
    }

    public function generate(): void
    {
        Gate::authorize('reports-view');
        app(HealthCenterReport::class)->range($this->from, $this->to);
        $this->resetValidation();
        $this->appliedFrom = $this->from;
        $this->appliedTo = $this->to;
        $this->revision++;
        $this->chartRanges = [];
        $this->chartFilters = array_fill_keys(HealthCenterReport::CHART_KEYS, ['from' => $this->from, 'to' => $this->to]);
        unset($this->report, $this->chartReports);
    }

    public function applyChartFilter(string $chart): void
    {
        Gate::authorize('reports-view');
        validator(['chart' => $chart], ['chart' => ['required', Rule::in(HealthCenterReport::CHART_KEYS)]])->validate();
        $this->validate([
            "chartFilters.$chart.from" => ['required', 'string'],
            "chartFilters.$chart.to" => ['required', 'string'],
        ]);
        $range = $this->chartFilters[$chart];
        try {
            app(HealthCenterReport::class)->range($range['from'], $range['to']);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn (array $messages, string $field): array => ["chartFilters.$chart.$field" => $messages])->all());
        }
        $this->resetValidation(["chartFilters.$chart.from", "chartFilters.$chart.to"]);
        $this->chartRanges[$chart] = ['from' => $range['from'], 'to' => $range['to'], 'revision' => ($this->chartRanges[$chart]['revision'] ?? 0) + 1];
        unset($this->chartReports);
    }

    public function resetChartFilter(string $chart): void
    {
        Gate::authorize('reports-view');
        validator(['chart' => $chart], ['chart' => ['required', Rule::in(HealthCenterReport::CHART_KEYS)]])->validate();
        $this->chartFilters[$chart] = ['from' => $this->appliedFrom, 'to' => $this->appliedTo];
        $this->applyChartFilter($chart);
    }

    #[Computed]
    /** @return array<string, array<string, mixed>> */
    public function chartReports(): array
    {
        Gate::authorize('reports-view');
        $reports = [$this->appliedFrom.'|'.$this->appliedTo => $this->report];
        $charts = [];
        foreach (HealthCenterReport::CHART_KEYS as $key) {
            $range = $this->chartRanges[$key] ?? ['from' => $this->appliedFrom, 'to' => $this->appliedTo, 'revision' => 0];
            $cacheKey = $range['from'].'|'.$range['to'];
            $reports[$cacheKey] ??= app(HealthCenterReport::class)->build($range['from'], $range['to']);
            $charts[$key] = [...$range, 'chart' => $reports[$cacheKey]['charts'][$key], 'rangeLabel' => $reports[$cacheKey]['rangeLabel']];
        }

        return $charts;
    }

    #[Computed]
    /** @return array<string, mixed> */
    public function report(): array
    {
        return app(HealthCenterReport::class)->build($this->appliedFrom, $this->appliedTo);
    }

    public function render(): View
    {
        Gate::authorize('reports-view');

        return view('livewire.reports-analytics');
    }
}

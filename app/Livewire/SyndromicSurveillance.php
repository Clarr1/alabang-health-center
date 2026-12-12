<?php

namespace App\Livewire;

use App\Models\MedicalRecord;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceResult;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\AlertExplanation;
use App\Services\DemoNotifications;
use App\Services\DemoSurveillanceSms;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEmail;
use App\Services\SurveillanceEngine;
use App\Services\SurveillanceReliability;
use App\Services\SurveillanceReview;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

#[Layout('layouts.app')]
#[Title('Syndromic Surveillance')]
class SyndromicSurveillance extends Component
{
    use WithPagination;

    #[Locked]
    public string $section = 'overview';

    public string $syndromeFilter = '';

    public string $trendCategoryId = '';

    public string $statusFilter = '';

    public string $observationType = '';

    public string $observationSearch = '';

    #[Locked]
    public string $appliedObservationSearch = '';

    public string $from = '';

    public string $to = '';

    #[Locked]
    public ?int $selectedAlertId = null;

    #[Locked]
    public int $reviewVersion = 0;

    public string $reviewStatus = 'Under Review';

    public string $notes = '';

    public string $outcome = '';

    public string $reviewerId = '';

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $emailConfirmation = null;

    public function sendDemoSms(): void
    {
        abort_if($this->selectedAlertId === null, 404);
        app(DemoSurveillanceSms::class)->enqueue($this->selectedAlertId);
        session()->flash('surveillance-status', 'Demo syndrome SMS queued for the configured presentation number.');
    }

    public function refreshDemoSms(): void
    {
        abort_if($this->selectedAlertId === null, 404);
        app(DemoSurveillanceSms::class)->refresh($this->selectedAlertId);
    }

    public function prepareEmail(): void
    {
        Gate::authorize('surveillance-notify');
        abort_if($this->selectedAlertId === null, 404);
        $this->emailConfirmation = app(SurveillanceEmail::class)->confirmation($this->selectedAlertId);
    }

    public function cancelEmail(): void
    {
        $this->emailConfirmation = null;
    }

    public function sendAlert(): void
    {
        Gate::authorize('surveillance-notify');
        abort_if($this->selectedAlertId === null || $this->emailConfirmation === null, 422);
        app(SurveillanceEmail::class)->enqueue($this->selectedAlertId, $this->emailConfirmation);
        $history = SurveillanceAlert::findOrFail($this->selectedAlertId)->email_notifications;
        $attempt = $history[$this->emailConfirmation['token']];
        $this->emailConfirmation = null;
        session()->flash('surveillance-status', $attempt['status'] === 'Failed' ? $attempt['failure'] : 'Email queued. Review notification history for provider acceptance and delivery status.');
    }

    public function mount(?int $alertId = null): void
    {
        Gate::authorize('surveillance-view');
        $this->section = match (request()->route()?->getName()) {
            'surveillance.alerts' => 'alerts',
            'surveillance.investigation' => 'investigation',
            'surveillance.history' => 'history',
            default => 'overview',
        };
        if ($this->section === 'investigation') {
            abort_if($alertId === null, 404);
            $this->openAlert($alertId);
        }
        if ($this->section === 'alerts' && request()->integer('alert') > 0) {
            $this->openAlert(request()->integer('alert'));
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'syndromeFilter' => ['nullable', 'integer', 'exists:syndrome_categories,id'],
            'trendCategoryId' => ['nullable', 'integer', 'exists:syndrome_categories,id'],
            'statusFilter' => ['nullable', Rule::in(SurveillanceAlert::STATUSES)],
            'observationType' => ['nullable', Rule::in(['ordinary', 'replay'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->validDate($this->from), ['after_or_equal:from'])],
        ];
    }

    public function updated(string $property): void
    {
        Gate::authorize('surveillance-view');
        if ($property === 'observationSearch') {
            $this->searchObservations();

            return;
        }

        if (array_key_exists($property, $this->rules())) {
            if ($property === 'syndromeFilter') {
                $this->trendCategoryId = '';
            }
            $this->resetPage();
            $this->resetPage('observationsPage');
            $this->resetPage('runsPage');
            $this->validateOnly($property);
        }
    }

    public function searchObservations(): void
    {
        Gate::authorize('surveillance-view');
        $this->validate(['observationSearch' => ['nullable', 'string', 'max:255']]);
        $this->appliedObservationSearch = trim($this->observationSearch);
        $this->resetPage('observationsPage');
    }

    public function clearFilters(): void
    {
        Gate::authorize('surveillance-view');
        $this->reset('syndromeFilter', 'trendCategoryId', 'statusFilter', 'observationType', 'observationSearch', 'appliedObservationSearch', 'from', 'to');
        $this->resetPage();
        $this->resetPage('observationsPage');
        $this->resetPage('runsPage');
        $this->resetValidation();
    }

    public function detect(): void
    {
        Gate::authorize('surveillance-manage');
        try {
            $run = app(SurveillanceEngine::class)->run('manual');
            if ($run->status === 'Skipped') {
                $this->addError('detection', 'Case counts were not refreshed because another detection holds the run lock. Check Surveillance History for a running or interrupted check.');

                return;
            }
            session()->flash('surveillance-status', "Case increase check #{$run->id}: {$run->status}.");
        } catch (Throwable $exception) {
            $this->addError('detection', 'Detection failed. The failure was recorded; review the execution log.');
        }
    }

    public function openAlert(int $id): void
    {
        Gate::authorize('surveillance-review');
        $alert = SurveillanceAlert::whereNotNull('surveillance_result_id')->findOrFail($id);
        $this->emailConfirmation = null;
        $this->selectedAlertId = $id;
        $this->reviewVersion = $alert->version;
        $this->reviewStatus = 'Under Review';
        $this->reviewerId = (string) ($alert->assigned_to ?? auth()->id());
        $this->notes = '';
        $this->outcome = '';
        $this->resetValidation();
        $this->dispatch('surveillance-alert-opened');
    }

    public function retryExplanation(int $alertId): void
    {
        app(AlertExplanation::class)->retry($alertId);
    }

    public function regenerateExplanation(int $alertId, string $generationToken): void
    {
        app(AlertExplanation::class)->regenerate($alertId, $generationToken);
    }

    public function closeAlert(): void
    {
        $this->emailConfirmation = null;
        if ($this->section === 'investigation') {
            $this->redirectRoute('surveillance.alerts', navigate: true);

            return;
        }
        $this->selectedAlertId = null;
    }

    public function saveReview(): void
    {
        Gate::authorize('surveillance-review');
        abort_if($this->selectedAlertId === null, 404);
        $this->validate(['reviewerId' => ['nullable', 'integer']]);
        $alert = app(SurveillanceReview::class)->record(
            $this->selectedAlertId, $this->reviewVersion, $this->reviewStatus, $this->notes,
            $this->outcome ?: null, $this->reviewerId !== '' ? (int) $this->reviewerId : null,
        );
        $this->reviewVersion = $alert->version;
        $this->reset('notes', 'outcome');
        $this->reviewStatus = app(SurveillanceReview::class)->allowedStatuses($alert->status)[0];
        session()->flash('surveillance-status', 'Investigation action saved to the alert history.');
    }

    private function dateFilters(Builder $query, string $column): Builder
    {
        if ($this->validDate($this->from)) {
            $query->where($column, '>=', CarbonImmutable::parse($this->from, 'Asia/Manila')->utc());
        }
        if ($this->validDate($this->to)) {
            $query->where($column, '<', CarbonImmutable::parse($this->to, 'Asia/Manila')->addDay()->utc());
        }

        return $query;
    }

    private function validDate(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 && CarbonImmutable::hasFormat($date, 'Y-m-d');
    }

    private function observationTypeFilter(Builder $query, string $column): Builder
    {
        return $query->when(in_array($this->observationType, ['ordinary', 'replay'], true),
            fn (Builder $query): Builder => $query->where($column, $this->observationType === 'replay'));
    }

    public function render(): View
    {
        Gate::authorize('surveillance-view');
        if ($this->section === 'investigation') {
            Gate::authorize('surveillance-review');
            abort_if($this->selectedAlertId === null, 404);
        }
        $summaryColumns = ['id', 'surveillance_run_id', 'syndrome_category_id', 'syndrome_name', 'observed', 'expected', 'outcome',
            DB::raw("json_object('minimum_case_threshold', json_extract(chart_summary, '$.minimum'), 'threshold_reached', json_extract(chart_summary, '$.threshold_reached')) as calculation"),
        ];
        $latestQuery = SurveillanceRun::forCurrentMode()->where('status', 'Completed')->where('is_replay', false);
        if ($this->section === 'overview') {
            $latestQuery = $this->dateFilters($latestQuery, 'window_end');
        }
        $latest = $latestQuery->latest('window_end')->latest('id')->with(['results' => function (HasMany $query) use ($summaryColumns): void {
            $query->select($summaryColumns);
            if ($this->section === 'overview') {
                $query->addSelect('syndrome_rule_version_id', 'reason')->addSelect(app(SurveillanceReliability::class)->selectColumns())
                    ->with('rule:id,version,applies_from,approved_at');
            }
        }])->first();
        $results = $latest?->results->when(ctype_digit($this->syndromeFilter), fn ($rows) => $rows->where('syndrome_category_id', $this->syndromeFilter)) ?? collect();
        $alerts = $this->dateFilters(SurveillanceAlert::whereNotNull('surveillance_result_id'), 'detected_at')
            ->whereHas('result.run', fn (Builder $query): Builder => $query->forCurrentMode())
            ->when(ctype_digit($this->syndromeFilter), fn (Builder $query): Builder => $query->where('syndrome_category_id', $this->syndromeFilter))
            ->when(in_array($this->statusFilter, SurveillanceAlert::STATUSES, true), fn (Builder $query): Builder => $query->where('status', $this->statusFilter));
        $selected = $this->selectedAlertId !== null && Gate::allows('surveillance-review')
            ? SurveillanceAlert::with('result.run', 'result.cases.record.patient', 'reviews.user', 'reviewer')->findOrFail($this->selectedAlertId) : null;
        $focusedResult = $results->firstWhere('syndrome_category_id', $this->trendCategoryId)
            ?? $results->sortByDesc(fn (SurveillanceResult $result): int => (match ($result->outcome) {
                'Alert' => 4, 'Signal' => 3, 'Watch' => 2, 'Insufficient Data' => 1, default => 0,
            }) * 100000 + $result->observed)->first();
        $trendSnapshots = $this->dateFilters(SurveillanceResult::query()
            ->whereHas('run', fn (Builder $query): Builder => $query->forCurrentMode())
            ->join('surveillance_runs', 'surveillance_runs.id', '=', 'surveillance_results.surveillance_run_id')
            ->when(ctype_digit($this->syndromeFilter), fn (Builder $query): Builder => $query->where('syndrome_category_id', $this->syndromeFilter))
            ->when($this->section === 'overview', fn (Builder $query): Builder => $query
                ->where('syndrome_category_id', $focusedResult?->syndrome_category_id)
                ->when(! SurveillanceEligibility::isTestMode(), fn (Builder $query): Builder => $query->where('surveillance_runs.is_replay', false)))
            ->where('surveillance_runs.status', 'Completed'), 'surveillance_runs.window_end')
            ->select('surveillance_results.id', 'syndrome_category_id', 'surveillance_runs.window_end', 'surveillance_runs.is_replay')
            ->selectRaw('chart_summary as chart_state');
        if ($this->section === 'history') {
            $this->observationTypeFilter($trendSnapshots, 'surveillance_runs.is_replay');
        }
        $trendChanges = DB::query()->fromSub($trendSnapshots, 'snapshots')->select('id', 'window_end', 'chart_state')
            ->selectRaw('lag(chart_state) over (partition by syndrome_category_id, is_replay order by window_end, id) as previous_chart_state');
        $changedResultIds = DB::query()->fromSub($trendChanges, 'changes')->select('id')
            ->where(fn ($query) => $query->whereNull('previous_chart_state')->orWhereColumn('chart_state', '<>', 'previous_chart_state'))
            ->orderByDesc('window_end')->orderByDesc('id')->limit(120)->pluck('id');
        $trends = SurveillanceResult::select($summaryColumns)->with('run')->whereIn('id', $changedResultIds)
            ->get()->sortBy([
                fn (SurveillanceResult $first, SurveillanceResult $second): int => $first->run->window_end <=> $second->run->window_end,
                ['id', 'asc'],
            ])->groupBy('syndrome_category_id');
        $runs = SurveillanceRun::forCurrentMode()->with(['results' => function (HasMany $results) use ($summaryColumns): void {
            $results->select($summaryColumns);
            if (ctype_digit($this->syndromeFilter)) {
                $results->where('syndrome_category_id', $this->syndromeFilter);
            }
        }]);
        $runs->when(ctype_digit($this->syndromeFilter), fn (Builder $query): Builder => $query
            ->whereHas('results', fn (Builder $results): Builder => $results->where('syndrome_category_id', $this->syndromeFilter)));
        $observations = $this->dateFilters(SurveillanceResult::query()
            ->whereHas('run', fn (Builder $query): Builder => $query->forCurrentMode())
            ->join('surveillance_runs', 'surveillance_runs.id', '=', 'surveillance_results.surveillance_run_id')
            ->where('surveillance_runs.status', 'Completed')
            ->when(ctype_digit($this->syndromeFilter), fn (Builder $query): Builder => $query->where('syndrome_category_id', $this->syndromeFilter)), 'surveillance_runs.window_end')
            ->select(array_map(fn (mixed $column): mixed => is_string($column) ? 'surveillance_results.'.$column : $column, $summaryColumns))
            ->addSelect('surveillance_results.created_at')
            ->with('run:id,source,is_replay,window_start,window_end,created_at,settings');
        $trendPoints = $focusedResult ? $trends->flatten(1)->where('syndrome_category_id', $focusedResult->syndrome_category_id)
            ->sortBy(fn (SurveillanceResult $result): string => $result->run->window_end->format('Y-m-d H:i:s').sprintf('%020d', $result->id))->take(-24)->values() : collect();
        $overviewCharts = [
            'comparison' => [
                'labels' => $results->pluck('syndrome_name')->values()->all(),
                'observed' => $results->pluck('observed')->values()->all(),
                'expected' => $results->pluck('expected')->values()->all(),
                'outcomes' => $results->pluck('outcome')->values()->all(),
            ],
            'trend' => [
                'name' => $focusedResult?->syndrome_name,
                'labels' => $trendPoints->map(fn (SurveillanceResult $result): string => $result->run->window_end->setTimezone('Asia/Manila')->format('d M Y H:i').($result->run->is_replay ? ' (replay)' : ''))->all(),
                'observed' => $trendPoints->pluck('observed')->all(),
                'expected' => $trendPoints->pluck('expected')->all(),
                'minimum' => $trendPoints->map(fn (SurveillanceResult $result): ?int => $result->calculation['minimum_case_threshold'] ?? null)->all(),
                'outcomes' => $trendPoints->pluck('outcome')->all(),
            ],
        ];

        $frequency = (int) SurveillanceSetting::current()['frequency_minutes'];
        $successfulDetection = SurveillanceRun::forCurrentMode()->where('is_replay', false)->where('status', 'Completed')->latest('id')->first();
        $attempt = SurveillanceRun::forCurrentMode()->where('is_replay', false)->whereIn('status', ['Running', 'Completed', 'Failed'])->latest('id')->first();
        $nextDetection = $successfulDetection?->created_at->toImmutable()->addMinutes($frequency);
        $isOverdue = $nextDetection === null || now()->gt($nextDetection->addMinute());
        $detectionStatus = match (true) {
            $attempt?->status === 'Running' && $attempt->created_at->gt(now()->subHour()) => 'Running',
            in_array($attempt?->status, ['Failed', 'Running'], true) => 'Failed',
            $isOverdue => 'Overdue',
            default => 'Completed',
        };

        return view('livewire.syndromic-surveillance', [
            'isTestMode' => SurveillanceEligibility::isTestMode(),
            'demoNotificationsEnabled' => app(DemoNotifications::class)->enabled(),
            'successfulDetection' => $successfulDetection, 'detectionFrequency' => $frequency, 'nextDetection' => $nextDetection,
            'detectionStatus' => $detectionStatus, 'isDetectionOverdue' => $isOverdue,
            'latest' => $latest,
            'hasPendingConsultations' => $this->section === 'overview' && MedicalRecord::query()
                ->whereHas('queue', fn (Builder $query): Builder => $query->where('status', 'Completed'))
                ->when($latest !== null, fn (Builder $query): Builder => $query->where(function (Builder $query) use ($latest): void {
                    $query->where('created_at', '>=', $latest->window_end)
                        ->orWhereHas('queue', fn (Builder $query): Builder => $query->where('completed_at', '>=', $latest->window_end));
                }))
                ->exists(),
            'focusedResult' => $focusedResult, 'trendPoints' => $trendPoints, 'overviewCharts' => $overviewCharts,
            'recentAlerts' => $this->section === 'overview' ? (clone $alerts)->with(['result' => fn ($query) => $query->select($summaryColumns)])
                ->latest('detected_at')->latest('id')->limit(4)->get() : collect(),
            'qualifyingCases' => $latest ? DB::table('surveillance_result_cases')
                ->join('surveillance_classifications', 'surveillance_classifications.id', '=', 'surveillance_result_cases.surveillance_classification_id')
                ->whereIn('surveillance_result_id', $results->modelKeys())
                ->distinct()->count('medical_record_id') : null,
            'thresholdsReached' => $latest ? $results->filter(fn (SurveillanceResult $result): bool => (bool) ($result->calculation['threshold_reached'] ?? false))->count() : null,
            'monitoredCategories' => SyndromeCategory::where('is_active', true)->count(),
            'results' => $results,
            'reliabilityDetails' => $this->section === 'overview' && $latest ? $results->mapWithKeys(fn (SurveillanceResult $result): array => [
                $result->id => app(SurveillanceReliability::class)->explain($result, $latest),
            ]) : collect(),
            'alerts' => $alerts->with(['result' => fn ($query) => $query->select($summaryColumns), 'result.run', 'reviewer'])->latest('id')->paginate(10),
            'categories' => SyndromeCategory::orderBy('name')->get(), 'selected' => $selected,
            'reviewStatuses' => $selected ? app(SurveillanceReview::class)->allowedStatuses($selected->status) : [],
            'activeAlerts' => SurveillanceAlert::whereHas('result.run', fn (Builder $query): Builder => $query->forCurrentMode())->whereIn('status', ['New', 'Under Review', 'Escalated'])->count(),
            'awaitingReview' => SurveillanceAlert::whereHas('result.run', fn (Builder $query): Builder => $query->forCurrentMode())->whereIn('status', ['New', 'Escalated'])->count(),
            'reviewers' => Gate::allows('surveillance-review') ? User::where('is_active', true)->whereIn('role', ['Admin', 'Doctor'])->orderBy('name')->get() : collect(),
            'observations' => $this->section === 'history' ? $this->observationTypeFilter($observations, 'surveillance_runs.is_replay')
                ->when($this->appliedObservationSearch !== '', fn (Builder $query): Builder => $query->where('surveillance_results.syndrome_name', 'like', '%'.$this->appliedObservationSearch.'%'))
                ->orderByDesc('surveillance_runs.window_end')->orderByDesc('surveillance_results.id')->paginate(20, ['*'], 'observationsPage') : null,
            'runs' => $this->section === 'history' && Gate::allows('surveillance-manage') ? $this->observationTypeFilter($this->dateFilters($runs, 'window_end'), 'is_replay')
                ->latest('window_end')->latest('id')->paginate(20, ['*'], 'runsPage') : null,
            'trends' => $trends,
            'legacyAlerts' => Gate::allows('surveillance-review') ? SurveillanceAlert::whereNull('surveillance_result_id')->latest('id')->limit(20)->get() : collect(),
        ])->title(match ($this->section) {
            'alerts' => 'Surveillance Alerts',
            'investigation' => 'Alert Investigation',
            'history' => 'Surveillance History',
            default => 'Syndromic Surveillance',
        });
    }
}

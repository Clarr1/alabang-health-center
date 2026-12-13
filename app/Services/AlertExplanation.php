<?php

namespace App\Services;

use App\Jobs\GenerateAlertExplanation;
use App\Models\SurveillanceAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

class AlertExplanation
{
    public function retry(int $alertId): void
    {
        Gate::authorize('surveillance-review');
        SurveillanceAlert::whereNotNull('surveillance_result_id')->findOrFail($alertId);
        $this->enqueue($alertId, true);
    }

    public function regenerate(int $alertId, string $generationToken): void
    {
        Gate::authorize('surveillance-review');
        SurveillanceAlert::whereNotNull('surveillance_result_id')->findOrFail($alertId);
        $this->dispatch(SurveillanceAlert::whereKey($alertId)->where('ai_status', 'completed')
            ->where('ai_generation_token', $generationToken !== '' ? $generationToken : null));
    }

    public function enqueue(int $alertId, bool $retry = false): void
    {
        $query = SurveillanceAlert::whereKey($alertId)->whereNotNull('surveillance_result_id');
        if ($retry) {
            $query->where('ai_status', 'failed');
        } else {
            $query->whereNull('ai_status');
        }
        $this->dispatch($query);
    }

    private function dispatch(Builder $query): void
    {
        $alert = $query->first();
        if ($alert === null) {
            return;
        }
        if (($error = DemoSafety::explanationError($alert)) !== null) {
            $query->update(['ai_status' => 'failed', 'ai_error' => $error]);

            return;
        }
        $token = (string) Str::uuid();
        $alertId = $query->value('id');
        if ($alertId === null || $query->update([
            'ai_status' => 'pending', 'ai_generation_token' => $token, 'ai_error' => null,
        ]) !== 1) {
            return;
        }

        try {
            Bus::dispatch(new GenerateAlertExplanation((int) $alertId, $token));
        } catch (Throwable) {
            SurveillanceAlert::whereKey($alertId)->where('ai_generation_token', $token)
                ->where('ai_status', 'pending')->update([
                    'ai_status' => 'failed',
                    'ai_error' => 'Queue dispatch failed. Check the database queue configuration, then retry generation.',
                ]);
        }
    }

    /**
     * Only approved aggregate fields cross the provider boundary. Never serialize a model,
     * a calculation snapshot, case evidence, or a relationship containing medical records.
     *
     * @return array{syndrome: string, outcome: string, alert_trigger: ?string, current_cases: int, expected_cases: ?float, probability: ?float, adjusted_probability: ?float, statistical_model: ?string, monitoring_period: array{start: ?string, end: ?string}, minimum_cases: ?int, alert_alpha: ?float, baseline_periods: list<array{cases: int, attendance: int}>}
     */
    public function aggregate(SurveillanceAlert $alert): array
    {
        $result = $alert->result()->with('run')->firstOrFail();
        $calculation = $result->calculation;

        return [
            'syndrome' => $result->syndrome_name,
            'outcome' => $result->outcome,
            'alert_trigger' => $calculation['alert_trigger'] ?? null,
            'current_cases' => (int) $result->observed,
            'expected_cases' => $result->expected,
            'probability' => $result->probability,
            'adjusted_probability' => $result->adjusted_probability,
            'statistical_model' => $result->model,
            'monitoring_period' => [
                'start' => $result->run->window_start?->toIso8601String(),
                'end' => $result->run->window_end?->toIso8601String(),
            ],
            'minimum_cases' => isset($calculation['minimum_case_threshold']) ? (int) $calculation['minimum_case_threshold'] : null,
            'alert_alpha' => isset($result->run->settings['alpha']) ? (float) $result->run->settings['alpha'] : null,
            'baseline_periods' => collect($calculation['baseline_periods'] ?? [])
                ->map(fn (array $period): array => ['cases' => (int) $period['count'], 'attendance' => (int) $period['attendance']])
                ->values()->all(),
        ];
    }
}

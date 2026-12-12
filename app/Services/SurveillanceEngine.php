<?php

namespace App\Services;

use App\Models\MedicalRecord;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceClassification;
use App\Models\SurveillanceResult;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class SurveillanceEngine
{
    public function __construct(private SyndromeClassifier $classifier, private SurveillanceStatistics $statistics) {}

    public function run(string $source = 'manual', ?CarbonImmutable $end = null): SurveillanceRun
    {
        if ($source === 'manual') {
            Gate::authorize('surveillance-manage');
        }
        abort_unless(in_array($source, ['manual', 'scheduled', 'console'], true), 422);
        $isReplay = $end !== null;
        $settings = SurveillanceSetting::current();
        $settings['test_mode'] = SurveillanceEligibility::isTestMode();
        $end = ($end ?? CarbonImmutable::now('UTC'))->utc()->startOfMinute();
        $start = $end->subHours((int) $settings['window_hours']);
        $run = SurveillanceRun::create([
            'source' => $source, 'is_replay' => $isReplay, 'triggered_by' => $source === 'manual' ? auth()->id() : null,
            'window_start' => $start, 'window_end' => $end, 'settings' => $settings,
        ]);
        $lock = null;
        try {
            $lock = Cache::lock('syndromic-surveillance-detection', 3600);
            if (! $lock->get()) {
                $run->update(['status' => 'Skipped', 'error' => 'Another detection is running.', 'finished_at' => now()]);

                return $run;
            }
            DB::transaction(function () use ($run, $settings, $start, $end): void {
                SurveillanceSetting::whereKey(1)->lockForUpdate()->firstOrFail();
                SurveillanceRun::where('id', '!=', $run->id)->where('status', 'Running')->update([
                    'status' => 'Failed', 'error' => 'Previous detection was interrupted. A subsequent run recovered the lock.', 'finished_at' => now(),
                ]);
                if ($run->source === 'scheduled' && SurveillanceRun::forCurrentMode()->where('is_replay', false)->where('status', 'Completed')
                    ->where('created_at', '>', now()->subMinutes((int) $settings['frequency_minutes']))->exists()) {
                    $run->update(['status' => 'Skipped', 'error' => 'Configured interval has not elapsed.', 'finished_at' => now()]);

                    return;
                }
                $categories = SyndromeCategory::where('is_active', true)->with(['rules' => fn ($query) => $query->whereNotNull('approved_at')->where('approved_at', '<=', now())->where('applies_from', '<=', $end)->latest('version')->with('symptoms')])->get();
                $earliestRule = $categories->flatMap->rules->min('applies_from') ?? $start->subWeeks((int) $settings['baseline_weeks']);
                if ($earliestRule > $start) {
                    $earliestRule = $start;
                }
                $records = collect();
                $encounterTimes = [];
                $classificationIds = [];
                $eligibilityExclusions = [];
                $eligibilityReviews = [];
                if ($earliestRule !== null) {
                    MedicalRecord::with('symptoms', 'queue', 'patient', 'vitalSign', 'classifications', 'addendums', 'surveillanceEligibilityReview.actor')
                        ->when(! $settings['test_mode'] && Schema::hasTable('surveillance_intakes'), fn ($query) => $query->whereNotExists(fn ($intake) => $intake->selectRaw('1')->from('surveillance_intakes')->whereColumn('surveillance_intakes.queue_id', 'medical_records.queue_id')->where('is_synthetic', true)))
                        ->whereDate('consultation_date', '>=', CarbonImmutable::parse($earliestRule)->setTimezone('Asia/Manila')->toDateString())
                        ->whereDate('consultation_date', '<=', $end->setTimezone('Asia/Manila')->toDateString())
                        ->orderBy('medical_record_id')->chunkById(500, function ($batch) use ($end, $categories, &$records, &$encounterTimes, &$classificationIds, &$eligibilityExclusions, &$eligibilityReviews): void {
                            foreach ($batch as $record) {
                                $time = $this->classifier->encounterTime($record);
                                if ($time === null || $time >= $end || ! $this->classifier->isValid($record)) {
                                    continue;
                                }
                                $decision = app(SurveillanceEligibility::class)->decision($record);
                                if (! $decision['eligible']) {
                                    $eligibilityExclusions[$decision['reason']] = ($eligibilityExclusions[$decision['reason']] ?? 0) + 1;

                                    continue;
                                }
                                $classificationIds = array_merge($classificationIds, $this->classifier->classify($record, $categories)->pluck('id')->all());
                                $records->put($record->getKey(), $record);
                                $encounterTimes[$record->getKey()] = $time;
                                $eligibilityReviews[] = $decision['review_id'];
                            }
                        }, 'medical_record_id');
                }
                $currentAttendance = $this->inWindow($records, $encounterTimes, $start, $end)->count();
                $run->update(['eligible_cases' => $this->inWindow($records, $encounterTimes, $start, $end)->unique('patient_id')->count()]);
                $familySize = max(1, $categories->filter(fn ($category): bool => $category->rules->isNotEmpty())->count());
                foreach ($categories as $category) {
                    $minimumCases = SurveillanceSetting::minimumCases($category->id, $settings);
                    $rule = $category->rules->first();
                    $compatibleRuleIds = $rule ? $this->compatibleRuleIds($category, $rule) : [];
                    $snapshots = $rule ? SurveillanceClassification::where('syndrome_category_id', $category->id)
                        ->whereIn('syndrome_rule_version_id', $compatibleRuleIds)->where('occurred_at', '>=', $rule->applies_from)
                        ->whereIn('id', $classificationIds)->whereIn('medical_record_id', $records->keys())->orderBy('occurred_at')->orderBy('medical_record_id')->get() : collect();
                    $caseTimes = $snapshots->mapWithKeys(fn (SurveillanceClassification $case): array => [$case->id => $case->occurred_at]);
                    $episodes = $this->episodes($snapshots->where('matches', true), $records, (int) $settings['episode_gap_hours']);
                    $currentCases = $episodes->filter(fn ($case): bool => $caseTimes[$case->id] >= $start && $caseTimes[$case->id] < $end);
                    $periods = [];
                    $rejected = 0;
                    for ($week = 1; $week <= (int) $settings['baseline_weeks']; $week++) {
                        $periodStart = $start->subWeeks($week);
                        $periodEnd = $end->subWeeks($week);
                        if ($rule === null || $periodStart < $rule->applies_from || $periodEnd > $start) {
                            $rejected++;

                            continue;
                        }
                        if ((int) $settings['baseline_weeks'] >= 60 && $this->seasonalDistance($end, $periodEnd) > 45) {
                            continue;
                        }
                        $attendance = $this->inWindow($records, $encounterTimes, $periodStart, $periodEnd)->count();
                        $covered = $snapshots->filter(fn ($case): bool => $caseTimes[$case->id] >= $periodStart && $caseTimes[$case->id] < $periodEnd)->count();
                        if ($attendance < $settings['minimum_attendance'] || $covered / max(1, $attendance) < $settings['minimum_coverage']) {
                            $rejected++;

                            continue;
                        }
                        $periods[] = [
                            'start' => $periodStart->toIso8601String(), 'end' => $periodEnd->toIso8601String(),
                            'count' => $episodes->filter(fn ($case): bool => $caseTimes[$case->id] >= $periodStart && $caseTimes[$case->id] < $periodEnd)->count(),
                            'attendance' => $attendance, 'coverage' => $covered / $attendance,
                            'attendance_record_ids' => $this->inWindow($records, $encounterTimes, $periodStart, $periodEnd)->keys()->all(),
                            'episode_classification_ids' => $episodes->filter(fn ($case): bool => $caseTimes[$case->id] >= $periodStart && $caseTimes[$case->id] < $periodEnd)->pluck('id')->all(),
                        ];
                    }
                    $currentCoverage = $snapshots->filter(fn ($case): bool => $caseTimes[$case->id] >= $start && $caseTimes[$case->id] < $end)->count() / max(1, $currentAttendance);
                    $evidenceSnapshots = $snapshots->filter(function (SurveillanceClassification $case) use ($start, $end, $periods): bool {
                        if ($case->occurred_at >= $start && $case->occurred_at < $end) {
                            return true;
                        }
                        foreach ($periods as $period) {
                            if ($case->occurred_at >= CarbonImmutable::parse($period['start']) && $case->occurred_at < CarbonImmutable::parse($period['end'])) {
                                return true;
                            }
                        }

                        return false;
                    });
                    $calculation = [
                        'eligibility_policy' => $settings['test_mode'] ? 'synthetic-test-v1' : SurveillanceEligibility::POLICY,
                        'compatible_rule_version_ids' => $compatibleRuleIds,
                        'test_mode' => $settings['test_mode'],
                        'eligibility_exclusions' => $eligibilityExclusions,
                        'eligibility_review_ids' => array_values(array_unique($eligibilityReviews)),
                        'classification_evidence' => $evidenceSnapshots->mapWithKeys(fn (SurveillanceClassification $case): array => [$case->id => [
                            'medical_record_id' => $case->medical_record_id, 'syndrome_rule_version_id' => $case->syndrome_rule_version_id,
                            'occurred_at' => $case->occurred_at->toIso8601String(), 'matches' => $case->matches, 'evidence' => $case->evidence,
                        ]])->all(),
                        'baseline_periods' => $periods, 'rejected_periods' => $rejected,
                        'current_attendance' => $currentAttendance, 'current_coverage' => $currentCoverage,
                        'current_attendance_record_ids' => $this->inWindow($records, $encounterTimes, $start, $end)->keys()->all(),
                        'scope_verification' => $records->map(fn ($record): array => ['patient_id' => $record->patient_id, 'residence' => $record->patient->surveillance_residence, 'verified_at' => $record->patient->residence_verified_at?->toIso8601String(), 'verified_by' => $record->patient->residence_verified_by])->all(),
                        'family_size' => $familySize, 'multiplicity' => 'Bonferroni per detection run',
                        'seasonality' => $settings['baseline_weeks'] >= 60 ? 'Matching weekdays within 45 calendar days of the current season' : 'Recent matching weekdays; annual seasonality not estimable',
                        'episode_gap_hours' => $settings['episode_gap_hours'], 'window' => '[start, end)',
                        'minimum_case_threshold' => $minimumCases,
                        'threshold_reached' => $currentCases->count() >= $minimumCases,
                        'evaluation_path' => $currentCases->count() >= $minimumCases ? 'threshold_triggered' : 'below_threshold_safeguard',
                    ];
                    $resultData = [
                        'syndrome_category_id' => $category->id, 'syndrome_rule_version_id' => $rule?->id,
                        'syndrome_name' => $category->name, 'observed' => $currentCases->count(),
                        'outcome' => 'Insufficient Data', 'reason' => 'Insufficient reliable historical periods for this approved rule version.',
                    ];
                    if ($rule === null) {
                        $resultData['reason'] = 'A healthcare professional must approve a syndrome definition before detection.';
                    } elseif (! $settings['settings_reviewed']) {
                        $resultData['reason'] = 'An administrator must save the monitoring thresholds before development testing.';
                    } elseif (count($periods) >= (int) $settings['minimum_periods'] && $currentAttendance >= $settings['minimum_attendance'] && $currentCoverage >= $settings['minimum_coverage'] && array_sum(array_column($periods, 'count')) > 0) {
                        $stats = $this->statistics->evaluate($currentCases->count(), $currentAttendance, $periods, (float) $settings['overdispersion_ratio']);
                        $adjusted = min(1.0, $stats['probability'] * $familySize);
                        $outcome = $this->statistics->outcome($currentCases->count(), $stats['expected'], $adjusted, (float) $settings['alpha'], (float) $settings['watch_alpha'], $minimumCases);
                        $resultData = array_merge($resultData, [
                            'expected' => $stats['expected'], 'probability' => $stats['probability'], 'adjusted_probability' => $adjusted,
                            'model' => $stats['model'], 'outcome' => $outcome,
                            'reason' => match ($outcome) {
                                'Alert' => 'Statistically significant increase requiring healthcare personnel review. This signal does not confirm an outbreak.',
                                'Signal' => 'Unusual increase below the minimum case threshold. This separate statistical safeguard requires review and does not confirm an outbreak.',
                                'Watch' => 'An increase warrants monitoring but does not meet the statistical alert criteria. This signal does not confirm an outbreak.',
                                default => 'No statistically unusual increase under the configured model.',
                            },
                        ]);
                        $calculation['dispersion'] = $stats['dispersion'];
                        $calculation['negative_binomial_size'] = $stats['size'];
                    } elseif ($currentAttendance < $settings['minimum_attendance'] || $currentCoverage < $settings['minimum_coverage']) {
                        $resultData['reason'] = 'Current attendance or structured-symptom coverage is below the configured reliability requirement.';
                    } elseif (array_sum(array_column($periods, 'count')) === 0) {
                        $resultData['reason'] = 'The historical baseline has no syndrome episodes; an expected rate cannot be reliably estimated.';
                    }
                    if ($rule !== null && $settings['settings_reviewed'] && $calculation['threshold_reached']) {
                        $resultData['outcome'] = 'Alert';
                        $resultData['reason'] = 'The configured minimum qualifying case count was reached. Healthcare personnel review is required. This alert does not confirm an outbreak.';
                        $calculation['alert_trigger'] = 'case_threshold';
                    }
                    $result = $run->results()->create($resultData + ['calculation' => $calculation]);
                    $result->cases()->attach($currentCases->pluck('id')->all());
                    if (! $run->is_replay) {
                        $this->monitorAlerts($result, $currentCases);
                    }
                }
                $run->update(['status' => 'Completed', 'finished_at' => now()]);
            });
        } catch (Throwable $exception) {
            $run->update(['status' => 'Failed', 'error' => 'Detection failed; no partial results were retained. See the application log.', 'finished_at' => now()]);
            report($exception);
            throw $exception;
        } finally {
            $lock?->release();
        }

        return $run->refresh();
    }

    /** @return list<int> */
    private function compatibleRuleIds(SyndromeCategory $category, SyndromeRuleVersion $rule): array
    {
        $mappings = $rule->symptoms->mapWithKeys(fn (Symptom $symptom): array => [$symptom->getKey() => $symptom->pivot->symptom_name])->sortKeys()->all();

        return $category->rules->filter(fn (SyndromeRuleVersion $candidate): bool => (int) $candidate->minimum_matches === (int) $rule->minimum_matches
            && $candidate->symptoms->mapWithKeys(fn (Symptom $symptom): array => [$symptom->getKey() => $symptom->pivot->symptom_name])->sortKeys()->all() === $mappings)->modelKeys();
    }

    /** @param Collection<int, MedicalRecord> $records
     * @param  array<int, CarbonImmutable>  $encounterTimes
     * @return Collection<int, MedicalRecord>
     */
    private function inWindow(Collection $records, array $encounterTimes, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        return $records->filter(function (MedicalRecord $record) use ($encounterTimes, $start, $end): bool {
            $time = $encounterTimes[$record->getKey()];

            return $time >= $start && $time < $end;
        });
    }

    /** @param Collection<int, SurveillanceClassification> $cases
     * @param  Collection<int, MedicalRecord>  $records
     * @return Collection<int, SurveillanceClassification>
     */
    private function episodes(Collection $cases, Collection $records, int $gapHours): Collection
    {
        $lastSeen = [];

        return $cases->filter(function (SurveillanceClassification $case) use (&$lastSeen, $records, $gapHours): bool {
            $patientId = $records->get($case->medical_record_id)->patient_id;
            $previous = $lastSeen[$patientId] ?? null;
            $lastSeen[$patientId] = $case->occurred_at;

            return $previous === null || $case->occurred_at >= $previous->addHours($gapHours);
        });
    }

    private function seasonalDistance(CarbonImmutable $current, CarbonImmutable $historical): int
    {
        $distance = abs($current->dayOfYear - $historical->dayOfYear);

        return min($distance, 366 - $distance);
    }

    /** @param Collection<int, SurveillanceClassification> $cases */
    private function monitorAlerts(SurveillanceResult $result, Collection $cases): void
    {
        $previousAlerts = SurveillanceAlert::where('syndrome_category_id', $result->syndrome_category_id)
            ->whereHas('result.run', fn ($query) => $query->forCurrentMode())
            ->whereHas('result', fn ($query) => $query->where('syndrome_rule_version_id', $result->syndrome_rule_version_id))
            ->with(['result' => fn ($query) => $query->select('id', 'syndrome_rule_version_id')
                ->with(['cases' => fn ($query) => $query->select('surveillance_classifications.id')])])->lockForUpdate()->get();
        $keys = $cases->pluck('id')->all();
        $knownKeys = $previousAlerts->mapWithKeys(fn (SurveillanceAlert $alert): array => [
            $alert->id => array_values(array_unique(array_merge($alert->result->cases->modelKeys(), $alert->latest_monitoring['incident_case_ids'] ?? []))),
        ]);
        $ongoing = $previousAlerts->whereNotIn('status', ['Dismissed', 'Resolved']);
        $overlapping = $ongoing->filter(fn (SurveillanceAlert $alert): bool => array_intersect($keys, $knownKeys[$alert->id]) !== []);
        $unassigned = array_diff($keys, $knownKeys->flatten()->all());
        foreach ($ongoing as $alert) {
            $incidentKeys = array_intersect($keys, $knownKeys[$alert->id]);
            if ($overlapping->count() === 1 && $overlapping->first()->id === $alert->id) {
                $incidentKeys = array_merge($incidentKeys, $unassigned);
            }
            $incidentCases = $cases->whereIn('id', $incidentKeys);
            $alert->update([
                'latest_monitoring' => $this->monitoring($result, $incidentCases) + [
                    'incident_case_ids' => array_values(array_unique(array_merge($knownKeys[$alert->id], $incidentKeys))),
                ],
                'peak_count' => max($alert->peak_count, $incidentCases->count()),
                'last_qualifying_at' => $incidentCases->max('occurred_at') ?? $alert->last_qualifying_at,
            ]);
        }
        if ($overlapping->isNotEmpty() || ! in_array($result->outcome, ['Alert', 'Signal'], true)) {
            return;
        }
        foreach ($previousAlerts as $alert) {
            if (array_diff($keys, $knownKeys[$alert->id]) === []) {
                return;
            }
        }
        $this->alert($result, $cases);
    }

    /**
     * @param  Collection<int, SurveillanceClassification>  $cases
     * @return array<string, mixed>
     */
    private function monitoring(SurveillanceResult $result, Collection $cases): array
    {
        $data = $result->only(['expected', 'probability', 'adjusted_probability', 'model', 'outcome', 'reason']);
        if ($result->expected === null && $cases->count() !== $result->observed) {
            $thresholdReached = $cases->count() >= $result->calculation['minimum_case_threshold'];
            $data['outcome'] = $thresholdReached ? 'Alert' : 'Insufficient Data';
            $data['reason'] = $thresholdReached ? $result->reason : 'Below the case minimum without a reliable historical baseline.';
        }
        if ($result->expected !== null && $cases->count() !== $result->observed) {
            $settings = $result->run->settings;
            $stats = $this->statistics->evaluate($cases->count(), $result->calculation['current_attendance'], $result->calculation['baseline_periods'], (float) $settings['overdispersion_ratio']);
            $adjusted = min(1.0, $stats['probability'] * $result->calculation['family_size']);
            $data = [
                'expected' => $stats['expected'], 'probability' => $stats['probability'], 'adjusted_probability' => $adjusted, 'model' => $stats['model'],
                'outcome' => $this->statistics->outcome($cases->count(), $stats['expected'], $adjusted, (float) $settings['alpha'], (float) $settings['watch_alpha'], $result->calculation['minimum_case_threshold']),
                'reason' => 'Investigation case references evaluated against the saved syndrome baseline.',
            ];
        }

        return $data + [
            'result_id' => $result->id, 'observed' => $cases->count(), 'case_ids' => $cases->pluck('id')->values()->all(),
            'window_start' => $result->run->window_start->toIso8601String(), 'window_end' => $result->run->window_end->toIso8601String(),
            'latest_case_at' => $cases->max('occurred_at')?->toIso8601String(), 'updated_at' => now('UTC')->toIso8601String(),
        ];
    }

    /** @param Collection<int, SurveillanceClassification> $cases */
    private function alert(SurveillanceResult $result, Collection $cases): void
    {
        $keys = $cases->pluck('id')->all();
        sort($keys);
        $fingerprint = hash('sha256', (($result->run->settings['test_mode'] ?? false) ? 'test:' : '').$result->syndrome_rule_version_id.':'.implode(',', $keys));
        if (SurveillanceAlert::where('fingerprint', $fingerprint)->exists()) {
            return;
        }
        SurveillanceAlert::create([
            'reference' => 'SUR-'.now('Asia/Manila')->format('Ymd').'-'.Str::upper((string) Str::ulid()),
            'syndrome_category_id' => $result->syndrome_category_id, 'surveillance_result_id' => $result->id,
            'fingerprint' => $fingerprint, 'detected_at' => now('UTC'), 'status' => 'New',
            'syndrome' => $result->syndrome_name, 'mode' => ($result->run->settings['test_mode'] ?? false) ? 'test' : 'development', 'snapshot' => [
                'result_id' => $result->id, 'engine' => 'structured-statistical-v1',
                'signal_type' => $result->calculation['evaluation_path'],
                'minimum_case_threshold' => $result->calculation['minimum_case_threshold'],
                'observed' => $result->observed, 'detected_at' => now('UTC')->toIso8601String(),
                'window_start' => $result->run->window_start->toIso8601String(), 'window_end' => $result->run->window_end->toIso8601String(),
                'expected' => $result->expected, 'probability' => $result->probability, 'adjusted_probability' => $result->adjusted_probability,
                'model' => $result->model, 'outcome' => $result->outcome, 'case_ids' => $keys,
            ],
            'latest_monitoring' => $this->monitoring($result, $cases) + ['incident_case_ids' => $keys],
            'peak_count' => $result->observed, 'first_detected_at' => now('UTC'), 'last_qualifying_at' => $cases->max('occurred_at') ?? now('UTC'),
        ]);
    }
}

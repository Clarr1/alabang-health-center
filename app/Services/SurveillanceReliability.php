<?php

namespace App\Services;

use App\Models\SurveillanceResult;
use App\Models\SurveillanceRun;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

class SurveillanceReliability
{
    /** @return list<Expression> */
    public function selectColumns(): array
    {
        $columns = [];
        foreach (['current_attendance', 'current_coverage', 'rejected_periods'] as $field) {
            $columns[] = DB::raw("json_extract(calculation, '$.{$field}') as {$field}");
        }
        $columns[] = DB::raw("(json_extract(calculation, '$.baseline_periods') is not null) as has_baseline_periods");
        $lengthFunction = DB::getDriverName() === 'sqlite' ? 'json_array_length' : 'json_length';
        $columns[] = DB::raw("{$lengthFunction}(json_extract(calculation, '$.baseline_periods')) as baseline_period_count");
        foreach (['count' => 'baseline_episode_counts', 'coverage' => 'baseline_coverage_values'] as $field => $alias) {
            $columns[] = DB::raw(DB::getDriverName() === 'sqlite'
                ? "(select json_group_array(json_extract(value, '$.{$field}')) from json_each(calculation, '$.baseline_periods')) as {$alias}"
                : "json_extract(calculation, '$.baseline_periods[*].{$field}') as {$alias}");
        }

        return $columns;
    }

    /**
     * Explain saved evaluator outputs using the settings saved with that run.
     * No encounters are reclassified and no statistical evaluation is performed.
     *
     * @return array{checks: list<array{label: string, state: string, value: string, explanation: string}>, failures: list<string>, expected_explanation: string, stored_reason: string}
     */
    public function explain(SurveillanceResult $result, SurveillanceRun $run): array
    {
        $settings = $run->settings ?? [];
        $checks = [];
        $add = function (string $label, string $state, string $value, string $explanation) use (&$checks): void {
            $checks[] = compact('label', 'state', 'value', 'explanation');
        };
        $hasRule = $result->syndrome_rule_version_id !== null;
        $definitionMissing = ! $hasRule && str_contains((string) $result->reason, 'approve a syndrome definition');
        $dependentState = $definitionMissing ? 'Not applicable' : 'Unavailable';
        $rule = $result->rule;
        if (! $hasRule) {
            $add('Approved, effective definition', $definitionMissing ? 'Failed' : 'Unavailable', 'No rule selected',
                $definitionMissing ? 'No approved and currently effective definition was selected for this saved check. Unapproved definitions cannot be used.' : 'No rule identifier was retained. Definition approval and effectiveness cannot be established from this saved result.');
        } elseif ($rule === null || $rule->approved_at === null || $rule->applies_from === null) {
            $add('Approved, effective definition', 'Unavailable', 'Rule metadata unavailable', 'The saved result identifies a rule, but its approval and effective-date evidence is incomplete.');
        } else {
            $valid = $rule->approved_at <= $run->created_at && $rule->applies_from <= $run->window_end;
            $add('Approved, effective definition', $valid ? 'Passed' : 'Unavailable', 'Rule version '.$rule->version,
                $valid ? 'The detector selected this definition for the active syndrome category. Effective from '.$rule->applies_from->setTimezone('Asia/Manila')->format('d M Y H:i').' PHT. Earlier comparison periods are excluded.'
                    : 'The rule metadata does not establish approval and effectiveness at this saved check.');
        }
        $attendance = is_numeric($result->current_attendance) ? (int) $result->current_attendance : null;
        $minimumAttendance = $settings['minimum_attendance'] ?? null;
        if ($attendance === null || ! is_numeric($minimumAttendance)) {
            $add('Current eligible encounters', 'Unavailable', 'Not recorded', 'The encounter count or minimum requirement was not saved. Unique patient counts are not substituted for encounter counts.');
        } else {
            $passed = $attendance >= $minimumAttendance;
            $add('Current eligible encounters', $passed ? 'Passed' : 'Failed', "{$attendance} / {$minimumAttendance} required",
                $passed ? 'The saved encounter count meets the requirement for this window.' : "Only {$attendance} eligible encounters were found in this saved window. At least {$minimumAttendance} are required.");
        }
        $minimumCoverage = $settings['minimum_coverage'] ?? null;
        $coverage = is_numeric($result->current_coverage) ? (float) $result->current_coverage : null;
        if (! $hasRule) {
            $add('Current structured-symptom coverage', $dependentState, 'No applicable definition recorded', 'Coverage cannot establish reliability without an approved, effective definition.');
        } elseif ($coverage === null || ! is_numeric($minimumCoverage)) {
            $add('Current structured-symptom coverage', 'Unavailable', 'Not recorded', 'The current coverage or required percentage was not saved.');
        } else {
            $add('Current structured-symptom coverage', $coverage >= $minimumCoverage ? 'Passed' : 'Failed', $this->percentage($coverage).' / '.$this->percentage((float) $minimumCoverage).' required',
                'This is the detector’s saved ratio of classified encounters to eligible attendance in the current window.');
        }
        $hasPeriods = (bool) $result->has_baseline_periods;
        $counts = $this->savedArray($result->baseline_episode_counts);
        $coverages = $this->savedArray($result->baseline_coverage_values);
        $periodCount = $hasPeriods && is_numeric($result->baseline_period_count) ? (int) $result->baseline_period_count : null;
        $minimumPeriods = $settings['minimum_periods'] ?? null;
        if (! $hasRule) {
            $add('Qualifying historical periods', $dependentState, 'No applicable definition recorded', 'Historical periods cannot qualify for this check without an approved, effective definition.');
        } elseif ($periodCount === null || ! is_numeric($minimumPeriods)) {
            $add('Qualifying historical periods', 'Unavailable', 'Not recorded', 'The accepted periods or minimum requirement were not saved.');
        } else {
            $add('Qualifying historical periods', $periodCount >= $minimumPeriods ? 'Passed' : 'Failed', "{$periodCount} / {$minimumPeriods} required",
                "The detector accepted {$periodCount} historical comparison periods. At least {$minimumPeriods} are required; saved observations alone do not establish a qualifying baseline.");
        }
        if (! $hasRule) {
            $add('Historical baseline coverage', $dependentState, 'No applicable definition recorded', 'No applicable definition was recorded for historical coverage evaluation.');
        } elseif (! $hasPeriods || $coverages === [] || count($coverages) !== $periodCount || ! is_numeric($minimumCoverage) || count(array_filter($coverages, 'is_numeric')) !== count($coverages)) {
            $add('Historical baseline coverage', 'Unavailable', 'No saved coverage measurements', 'Coverage for accepted periods is unavailable. Coverage for rejected periods was not retained, so a low historical coverage value cannot be inferred.');
        } else {
            $values = [];
            foreach ($coverages as $index => $value) {
                $values[] = 'Period '.($index + 1).': '.$this->percentage((float) $value);
            }
            $add('Historical baseline coverage', min($coverages) >= $minimumCoverage ? 'Passed' : 'Failed', implode('; ', $values).' / '.$this->percentage((float) $minimumCoverage).' required per period',
                'These are the saved coverage measurements for each accepted period, in saved order. No overall coverage percentage is substituted.');
        }
        $rejected = is_numeric($result->rejected_periods) ? (int) $result->rejected_periods : null;
        $add('Rejected historical period details', $definitionMissing || $rejected === 0 ? 'Not applicable' : 'Unavailable', $rejected === null ? 'Not recorded' : $rejected.' rejected periods',
            'The saved result does not retain individual rejection reasons or coverage measurements for excluded periods. Rejections can involve rule dates, attendance, or coverage; their causes cannot be reconstructed here.');
        if (! $hasRule) {
            $add('Matching baseline episodes', $dependentState, 'No applicable definition recorded', 'Matching episodes cannot be evaluated under an unapproved or missing definition.');
        } elseif (! $hasPeriods || count($counts) !== $periodCount || count(array_filter($counts, 'is_numeric')) !== count($counts)) {
            $add('Matching baseline episodes', 'Unavailable', 'Not recorded', 'Historical episode counts were not saved.');
        } else {
            $episodes = (int) array_sum($counts);
            $add('Matching baseline episodes', $episodes > 0 ? 'Passed' : 'Failed', (string) $episodes,
                $episodes > 0 ? 'Matching episodes are present in the accepted historical periods.' : 'No matching historical episodes were found in the accepted periods under this definition. A reliable historical baseline cannot be calculated.');
        }
        if (! array_key_exists('settings_reviewed', $settings)) {
            $add('Monitoring settings reviewed', 'Unavailable', 'Not recorded', 'The review state was not saved with this check.');
        } else {
            $add('Monitoring settings reviewed', $settings['settings_reviewed'] ? 'Passed' : 'Failed', $settings['settings_reviewed'] ? 'Reviewed' : 'Not reviewed', 'Monitoring settings must be reviewed before statistical detection can proceed.');
        }
        $failures = array_values(array_map(fn (array $check): string => $check['label'].': '.$check['value'].'. '.$check['explanation'],
            array_filter($checks, fn (array $check): bool => $check['state'] === 'Failed')));
        $reason = (string) $result->reason;

        return [
            'checks' => $checks, 'failures' => $failures, 'stored_reason' => $reason,
            'expected_explanation' => $result->expected !== null ? 'The expected value was calculated and saved with this check.'
                : ($failures !== [] ? 'Expected value unavailable. '.implode(' ', $failures)
                    : 'Expected value unavailable. '.($reason !== '' ? $reason.' ' : '').'The saved evidence does not identify a more specific failed prerequisite.'),
        ];
    }

    /** @return list<mixed> */
    private function savedArray(mixed $value): array
    {
        $decoded = is_array($value) ? $value : json_decode((string) $value, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function percentage(float $value): string
    {
        return rtrim(rtrim(number_format($value * 100, 1, '.', ''), '0'), '.').'%';
    }
}

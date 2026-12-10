<?php

namespace App\Services;

use App\Models\MedicalRecord;
use App\Models\SurveillanceClassification;
use App\Models\SurveillanceResult;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SyndromeClassifier
{
    public function encounterTime(MedicalRecord $record): ?CarbonImmutable
    {
        $time = $record->encounter_at ? CarbonImmutable::instance($record->encounter_at)->utc() : ($record->created_at ? CarbonImmutable::instance($record->created_at)->utc() : null);
        if ($time === null || $record->consultation_date === null || $time->setTimezone('Asia/Manila')->toDateString() !== $record->consultation_date->toDateString()) {
            return null;
        }

        return $time;
    }

    public function isValid(MedicalRecord $record): bool
    {
        return filled($record->effectiveValue('diagnosis')) && $this->encounterTime($record) !== null
            && $record->vitalSign !== null && (int) $record->vitalSign->patient_id === (int) $record->patient_id
            && ($record->queue_id === null || ($record->queue !== null && $record->queue->status === 'Completed'
                && (int) $record->queue->patient_id === (int) $record->patient_id && (int) $record->vitalSign->queue_id === (int) $record->queue_id));
    }

    /** @return Collection<int, SurveillanceClassification> */
    public function classify(MedicalRecord $record, ?Collection $categories = null): Collection
    {
        $record->loadMissing('symptoms', 'queue', 'vitalSign', 'addendums');
        if (! $this->isValid($record)) {
            return collect();
        }
        $occurredAt = $this->encounterTime($record);
        $symptomCorrection = $record->addendums->where('addendum_type', 'correction')->where('status', 'approved')
            ->where('corrected_field', 'symptoms')->sortByDesc('id')->sortByDesc('created_at')->first();
        if ($occurredAt->isFuture() || ($record->symptoms->isEmpty() && $symptomCorrection === null)) {
            return collect();
        }
        $classifications = collect();
        $existingClassifications = ($record->relationLoaded('classifications')
            ? $record->classifications : $record->classifications()->get())->keyBy('syndrome_category_id');
        $correctionFields = ['diagnosis', 'chief_complaint', 'assessment_notes', 'symptoms'];
        $hasApprovedCorrection = $record->relationLoaded('addendums')
            ? $record->addendums->where('addendum_type', 'correction')->where('status', 'approved')->whereIn('corrected_field', $correctionFields)->isNotEmpty()
            : $record->addendums()->where('addendum_type', 'correction')->where('status', 'approved')->whereIn('corrected_field', $correctionFields)->exists();
        $approvedCorrectionIds = $record->addendums->where('addendum_type', 'correction')->where('status', 'approved')->whereIn('corrected_field', $correctionFields)->pluck('id')->sort()->values()->all();
        foreach ($categories ?? SyndromeCategory::where('is_active', true)->get() as $category) {
            $existing = $existingClassifications->get($category->id);
            if ($existing && (! $hasApprovedCorrection || collect($existing->evidence['approved_correction_ids'] ?? [])->sort()->values()->all() === $approvedCorrectionIds)) {
                $recordedSymptoms = $existing->evidence['original_structured_symptoms'] ?? $existing->evidence['structured_symptoms'] ?? null;
                $currentSymptomIds = $record->symptoms->modelKeys();
                $recordedSymptomIds = is_array($recordedSymptoms) ? array_keys($recordedSymptoms) : [];
                sort($currentSymptomIds);
                sort($recordedSymptomIds);
                if ($recordedSymptoms !== null && $recordedSymptomIds === $currentSymptomIds) {
                    $classifications->push($existing);
                }

                continue;
            }
            $rule = $category->relationLoaded('rules')
                ? $category->rules->filter(fn ($rule): bool => $rule->approved_at !== null && $rule->approved_at <= now() && $rule->applies_from <= $occurredAt)->sortByDesc('version')->first()
                : $category->rules()->whereNotNull('approved_at')->where('approved_at', '<=', now())
                    ->where('applies_from', '<=', $occurredAt)->latest('version')->with('symptoms')->first();
            if (! $rule) {
                continue;
            }
            if ($existing && ((int) $existing->syndrome_rule_version_id !== (int) $rule->id
                || $this->hasHistoricalReferences($existing->id))) {
                continue;
            }
            $matched = $record->symptoms->modelKeys();
            $effectiveSymptoms = $record->symptoms->mapWithKeys(fn ($symptom): array => [$symptom->id => $symptom->pivot->symptom_name])->all();
            if ($symptomCorrection !== null) {
                $names = array_filter(array_map('trim', preg_split('/[,;\r\n]+/', (string) $symptomCorrection->corrected_value)));
                $effectiveSymptoms = $names === [] ? [] : Symptom::whereIn('name', $names)->pluck('name', 'id')->all();
                $matched = array_keys($effectiveSymptoms);
            }
            $required = $rule->symptoms->modelKeys();
            $intersection = array_values(array_intersect($matched, $required));
            $evidence = [
                'syndrome_name' => $category->name, 'rule_version' => $rule->version,
                'chief_complaint' => $record->effectiveValue('chief_complaint', $record->chief_complaint),
                'assessment_notes' => $record->effectiveValue('assessment_notes', $record->assessment_notes),
                'diagnosis' => $record->effectiveValue('diagnosis'),
                'diagnosis_id' => $record->diagnosis_id,
                'classification_basis' => 'Approved structured-symptom mapping; approved correction addendums applied for reclassification',
                'minimum_matches' => $rule->minimum_matches, 'mapped_symptom_ids' => $required,
                'matched_symptom_ids' => $intersection,
                'structured_symptoms' => $effectiveSymptoms,
                'original_structured_symptoms' => $record->symptoms->mapWithKeys(fn ($symptom): array => [$symptom->id => $symptom->pivot->symptom_name])->all(),
                'approved_correction_ids' => $record->addendums->where('addendum_type', 'correction')->where('status', 'approved')->whereIn('corrected_field', $correctionFields)->pluck('id')->all(),
                'symptom_correction_id' => $symptomCorrection?->id,
                'approved_by' => $rule->approved_by, 'approved_at' => $rule->approved_at->toIso8601String(),
                'residence_at_classification' => $record->patient?->surveillance_residence,
            ];
            $classification = $existing ?: SurveillanceClassification::firstOrCreate([
                'medical_record_id' => $record->getKey(), 'syndrome_category_id' => $category->id,
            ], [
                'syndrome_rule_version_id' => $rule->id, 'occurred_at' => $occurredAt,
                'matches' => count($intersection) >= $rule->minimum_matches,
                'evidence' => $evidence,
            ]);
            if ($existing) {
                $existing->update([
                    'syndrome_rule_version_id' => $rule->id,
                    'matches' => count($intersection) >= $rule->minimum_matches,
                    'evidence' => $evidence,
                ]);
            }
            $classifications->push($classification->refresh());
        }

        return $classifications;
    }

    private function hasHistoricalReferences(int $classificationId): bool
    {
        if (DB::table('surveillance_result_cases')->where('surveillance_classification_id', $classificationId)->exists()) {
            return true;
        }
        $baselineReference = DB::getDriverName() === 'sqlite'
            ? "exists (select 1 from json_each(surveillance_results.calculation, '$.baseline_periods') as saved_period join json_each(saved_period.value, '$.episode_classification_ids') as saved_case where saved_case.value = cast(? as integer))"
            : "json_contains(json_extract(calculation, '$.baseline_periods[*].episode_classification_ids'), ?)";

        return SurveillanceResult::whereNotNull('calculation->classification_evidence->'.$classificationId)
            ->orWhereRaw($baselineReference, [json_encode($classificationId, JSON_THROW_ON_ERROR)])->exists();
    }
}

<?php

namespace App\Services;

use App\Models\MedicalRecord;
use App\Models\SurveillanceAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SurveillanceEligibility
{
    public const REVIEW_ACTION = 'Surveillance encounter eligibility reviewed';

    public const POLICY = 'reviewed-clinical-v1';

    public static function isTestMode(): bool
    {
        return (app()->environment(['local', 'testing']) || (app()->environment('staging') && (bool) config('surveillance.demo')))
            && (bool) config('surveillance.test_mode');
    }

    public function isExplicitlySynthetic(MedicalRecord $record): bool
    {
        $isIsolatedDemo = (bool) config('surveillance.demo')
            && str_starts_with((string) $record->getConnection()->getDatabaseName(), 'ahc_surveillance_demo_');

        return $isIsolatedDemo || str_starts_with((string) $record->consultation_notes, 'SYNTHETIC SURVEILLANCE BATCH ')
            || str_starts_with((string) $record->consultation_notes, 'FICTIONAL TEST RECORD. SEW TEST.')
            || $record->consultation_notes === 'FICTIONAL development record. Never use for patient care.'
            || $record->diagnosis === 'FICTIONAL surveillance software assessment'
            || str_starts_with((string) $record->diagnosis, 'SEW TEST ');
    }

    /** @return array{eligible: bool, reason: string, review_id: ?int} */
    public function decision(MedicalRecord $record): array
    {
        if (self::isTestMode()) {
            $record->loadMissing('patient');
            $syntheticIntake = $record->queue_id !== null && Schema::hasTable('surveillance_intakes')
                && DB::table('surveillance_intakes')->where('queue_id', $record->queue_id)->where('is_synthetic', true)->exists();
            $eligible = ($this->isExplicitlySynthetic($record) || $syntheticIntake)
                && $record->patient?->surveillance_residence === 'Alabang';

            return ['eligible' => $eligible, 'reason' => $eligible ? 'synthetic_alabang_test_mode' : 'outside_test_scope', 'review_id' => null];
        }
        if ($this->isExplicitlySynthetic($record)) {
            return ['eligible' => false, 'reason' => 'explicit_synthetic_source', 'review_id' => null];
        }
        $record->loadMissing('patient', 'symptoms', 'addendums', 'surveillanceEligibilityReview.actor');
        $review = $record->surveillanceEligibilityReview;
        if ($review === null || $review->actor === null || ! Gate::forUser($review->actor)->allows('surveillance-approve')) {
            return ['eligible' => false, 'reason' => 'provenance_and_residency_review_required', 'review_id' => $review?->id];
        }
        $details = $review->details ?? [];
        $valid = ($details['provenance'] ?? null) === 'Clinical' && ($details['residence'] ?? null) === 'Alabang'
            && hash_equals($details['fingerprint'] ?? '', $this->fingerprint($record));

        return ['eligible' => $valid, 'reason' => $valid ? 'reviewed_clinical_alabang' : 'unverified_or_changed_evidence', 'review_id' => $review->id];
    }

    public function review(MedicalRecord $record, string $provenance, string $residence, string $basis): SurveillanceAudit
    {
        Gate::authorize('surveillance-approve');
        Validator::make(compact('provenance', 'residence', 'basis'), [
            'provenance' => ['required', Rule::in(['Clinical', 'Synthetic', 'Unverified'])],
            'residence' => ['required', Rule::in(['Alabang', 'Outside Scope', 'Unverified'])],
            'basis' => ['required', 'string', 'min:20', 'max:2000', 'not_regex:/^\s*$/u'],
        ])->validate();

        return DB::transaction(function () use ($record, $provenance, $residence, $basis): SurveillanceAudit {
            $record = MedicalRecord::with('patient', 'symptoms', 'addendums')->lockForUpdate()->findOrFail($record->getKey());
            $syntheticIntake = $record->queue_id !== null && Schema::hasTable('surveillance_intakes')
                && DB::table('surveillance_intakes')->where('queue_id', $record->queue_id)->where('is_synthetic', true)->exists();
            if ($provenance === 'Clinical' && ($this->isExplicitlySynthetic($record) || $syntheticIntake)) {
                throw ValidationException::withMessages(['provenance' => 'Explicit synthetic encounter evidence cannot be overridden by a clinical attestation.']);
            }

            return SurveillanceAudit::create([
                'actor_id' => auth()->id(), 'action' => self::REVIEW_ACTION,
                'subject_type' => 'medical-record', 'subject_id' => $record->getKey(),
                'details' => ['policy' => self::POLICY, 'provenance' => $provenance, 'residence' => $residence,
                    'basis' => trim($basis), 'fingerprint' => $this->fingerprint($record)],
            ]);
        });
    }

    private function fingerprint(MedicalRecord $record): string
    {
        $symptoms = $record->symptoms->modelKeys();
        sort($symptoms);
        $corrections = $record->addendums->where('addendum_type', 'correction')->where('status', 'approved')->pluck('id')->sort()->values()->all();

        return hash('sha256', json_encode([
            'record' => $record->only(['medical_record_id', 'patient_id', 'queue_id', 'vital_signs_id', 'diagnosis', 'diagnosis_id',
                'chief_complaint', 'assessment_notes', 'consultation_notes', 'consultation_date', 'encounter_at', 'created_at']),
            'patient' => $record->patient?->only(['patient_id', 'address', 'surveillance_residence', 'alabang_residency', 'residence_verified_at', 'residence_verified_by']),
            'symptoms' => $symptoms, 'approved_corrections' => $corrections,
        ], JSON_THROW_ON_ERROR));
    }
}

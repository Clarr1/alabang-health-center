<?php

namespace App\Models;

use App\Services\SurveillanceEligibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MedicalRecord extends Model
{
    protected $table = 'medical_records';

    protected $primaryKey = 'medical_record_id';

    public $timestamps = false;

    protected $fillable = [
        'patient_id',
        'queue_id',
        'vital_signs_id',
        'handled_by',
        'diagnosis',
        'diagnosis_id',
        'chief_complaint',
        'past_medical_history',
        'family_medical_history',
        'past_surgical_history',
        'other_history',
        'subjective_notes',
        'physical_examination',
        'other_pe_findings',
        'laboratory_results',
        'ancillary_results',
        'diagnostic_findings',
        'assessment_notes',
        'referrals',
        'follow_up_instructions',
        'custom_symptoms',
        'laboratory_requests',
        'prescription',
        'treatment',
        'consultation_notes',
        'consultation_date',
        'encounter_at',
        'follow_up_date',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'custom_symptoms' => 'array',
            'physical_examination' => 'array',
            'consultation_date' => 'date',
            'encounter_at' => 'immutable_datetime',
            'follow_up_date' => 'date',
            'created_at' => 'datetime',
        ];
    }

    public function followUp(): HasOne
    {
        return $this->hasOne(FollowUp::class, 'medical_record_id', 'medical_record_id');
    }

    public function digitalPrescription(): HasOne
    {
        return $this->hasOne(Prescription::class, 'medical_record_id', 'medical_record_id');
    }

    public function primaryDiagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class, 'diagnosis_id');
    }

    public function symptoms(): BelongsToMany
    {
        return $this->belongsToMany(Symptom::class, 'medical_record_symptoms', 'medical_record_id', 'symptom_id')->withPivot('symptom_name');
    }

    /** @return array<int, string> */
    public function symptomNames(): array
    {
        return $this->symptoms->toBase()->map(fn (Symptom $symptom): string => $symptom->pivot->symptom_name)->merge($this->custom_symptoms ?? [])->all();
    }

    public function queue(): BelongsTo
    {
        return $this->belongsTo(Queue::class, 'queue_id', 'queue_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(PatientInformation::class, 'patient_id', 'patient_id');
    }

    public function vitalSign(): BelongsTo
    {
        return $this->belongsTo(VitalSign::class, 'vital_signs_id', 'vital_id');
    }

    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by', 'user_id');
    }

    public function classifications(): HasMany
    {
        return $this->hasMany(SurveillanceClassification::class, 'medical_record_id', 'medical_record_id');
    }

    public function addendums(): HasMany
    {
        return $this->hasMany(MedicalRecordAddendum::class, 'medical_record_id', 'medical_record_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public function surveillanceEligibilityReview(): HasOne
    {
        return $this->hasOne(SurveillanceAudit::class, 'subject_id', 'medical_record_id')
            ->ofMany(['id' => 'max'], fn ($query) => $query
                ->where('subject_type', 'medical-record')
                ->where('action', SurveillanceEligibility::REVIEW_ACTION));
    }

    public function effectiveValue(string $field, mixed $original = null): mixed
    {
        if ($this->relationLoaded('addendums')) {
            $addendum = $this->addendums->where('addendum_type', 'correction')
                ->where('corrected_field', $field)->where('status', 'approved')
                ->sortByDesc('id')->sortByDesc('created_at')->first();

            return $addendum?->corrected_value ?? ($original ?? $this->getAttribute($field));
        }

        $addendum = $this->addendums()
            ->where('addendum_type', 'correction')
            ->where('corrected_field', $field)
            ->where('status', 'approved')
            ->latest('created_at')
            ->latest('id')
            ->first();

        return $addendum?->corrected_value ?? ($original ?? $this->getAttribute($field));
    }
}

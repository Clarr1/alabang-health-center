<?php

namespace App\Models;

use App\Services\PatientClinicalHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MedicalRecordAddendum extends Model
{
    protected $fillable = [
        'medical_record_id',
        'prenatal_record_id',
        'vaccine_record_id',
        'prescription_id',
        'patient_id',
        'user_id',
        'addendum_type',
        'reason',
        'other_reason',
        'content',
        'corrected_field',
        'corrected_field_label',
        'original_value',
        'corrected_value',
        'status',
        'approved_by',
        'supervising_physician_id',
        'approved_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new \LogicException('Medical record addendums are immutable.');
        });
        static::deleting(function (): never {
            throw new \LogicException('Medical record addendums are immutable.');
        });
    }

    public function medicalRecord(): BelongsTo
    {
        return $this->belongsTo(MedicalRecord::class, 'medical_record_id', 'medical_record_id');
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    public function prenatalRecord(): BelongsTo
    {
        return $this->belongsTo(PrenatalRecord::class);
    }

    public function vaccineRecord(): BelongsTo
    {
        return $this->belongsTo(VaccineRecord::class);
    }

    public function encounterDescription(): string
    {
        $record = $this->medicalRecord ?? $this->prenatalRecord ?? $this->vaccineRecord ?? $this->prescription?->originRecord();

        return ($record === null ? 'Clinical encounter' : PatientClinicalHistory::service($record).' #'.$record->getKey()).' and Patient #'.$this->patient_id;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(PatientInformation::class, 'patient_id', 'patient_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by', 'user_id');
    }

    public function supervisingPhysician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervising_physician_id', 'user_id');
    }
}

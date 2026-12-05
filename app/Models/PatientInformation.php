<?php

namespace App\Models;

use App\Services\PatientCategories;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PatientInformation extends Model
{
    use HasFactory;

    protected $table = 'patient_information';

    protected $primaryKey = 'patient_id';

    protected $attributes = ['surveillance_residence' => 'Unverified'];

    protected $fillable = [
        'first_name',
        'middle_name',
        'last_name',
        'birthdate',
        'age',
        'sex',
        'address',
        'surveillance_residence',
        'contact_number',
        'sms_consent',
        'emergency_contact',
        'emergency_contact_first_name',
        'emergency_contact_last_name',
        'emergency_contact_middle_initial',
        'registration_date',
        'status',
        'household_id',
        'household_relationship',
        'patient_category',
        'category_override_reason',
    ];

    public function emergencyContactName(): string
    {
        return trim(implode(' ', array_filter([
            $this->emergency_contact_first_name,
            $this->emergency_contact_middle_initial ? mb_strtoupper($this->emergency_contact_middle_initial).'.' : null,
            $this->emergency_contact_last_name,
        ])));
    }

    protected function casts(): array
    {
        return ['sms_consent' => 'boolean', 'residence_verified_at' => 'immutable_datetime'];
    }

    public function getAgeAttribute(mixed $value): ?int
    {
        return app(PatientCategories::class)->age($this->birthdate);
    }

    /** Ignore legacy age input; the birthdate is the source of the current age. */
    public function setAgeAttribute(mixed $value): void
    {
        $this->attributes['age'] = null;
    }

    public function getCurrentCategoryAttribute(): ?string
    {
        return app(PatientCategories::class)->suggest($this->birthdate);
    }

    protected static function booted(): void
    {
        static::saving(function (PatientInformation $patient): void {
            if ($patient->exists && $patient->isDirty('address') && ! $patient->isDirty('surveillance_residence')) {
                $patient->surveillance_residence = 'Unverified';
            }
            if ($patient->isDirty('surveillance_residence') || ($patient->isDirty('address') && $patient->exists)) {
                $patient->residence_verified_at = $patient->surveillance_residence === 'Unverified' ? null : now();
                $patient->residence_verified_by = $patient->surveillance_residence === 'Unverified' ? null : auth()->id();
            }
        });
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(FollowUp::class, 'patient_id', 'patient_id');
    }

    public function prenatalRecords(): HasMany
    {
        return $this->hasMany(PrenatalRecord::class, 'patient_id', 'patient_id');
    }

    public function vaccineRecords(): HasMany
    {
        return $this->hasMany(VaccineRecord::class, 'patient_id', 'patient_id');
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function registrationProfile(): HasOne
    {
        return $this->hasOne(PatientProfile::class, 'patient_id', 'patient_id');
    }

    public function conditions(): HasMany
    {
        return $this->hasMany(PatientCondition::class, 'patient_id', 'patient_id');
    }

    public function immunizationDoses(): HasMany
    {
        return $this->hasMany(ImmunizationDose::class, 'patient_id', 'patient_id');
    }

    public function profileAudits(): HasMany
    {
        return $this->hasMany(PatientProfileAudit::class, 'patient_id', 'patient_id');
    }

    public function queues(): HasMany
    {
        return $this->hasMany(Queue::class, 'patient_id', 'patient_id');
    }

    public function vitalSigns(): HasMany
    {
        return $this->hasMany(VitalSign::class, 'patient_id', 'patient_id');
    }

    public function medicalRecords(): HasMany
    {
        return $this->hasMany(MedicalRecord::class, 'patient_id', 'patient_id');
    }

    public function addendums(): HasMany
    {
        return $this->hasMany(MedicalRecordAddendum::class, 'patient_id', 'patient_id');
    }

    public function effectiveValue(string $field, mixed $original = null): mixed
    {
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

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Prescription extends Model
{
    use HasFactory;

    protected $fillable = ['medical_record_id', 'prenatal_record_id', 'vaccine_record_id', 'doctor_id', 'doctor_name', 'prescribed_on'];

    protected static function booted(): void
    {
        static::saving(function (Prescription $prescription): void {
            if (count(array_filter([$prescription->medical_record_id, $prescription->prenatal_record_id, $prescription->vaccine_record_id])) !== 1) {
                throw ValidationException::withMessages(['queue' => 'A prescription must identify exactly one clinical visit.']);
            }
        });
    }

    public function prenatalRecord(): BelongsTo
    {
        return $this->belongsTo(PrenatalRecord::class);
    }

    public function vaccineRecord(): BelongsTo
    {
        return $this->belongsTo(VaccineRecord::class);
    }

    public function originRecord(): MedicalRecord|PrenatalRecord|VaccineRecord|null
    {
        return $this->medicalRecord ?? $this->prenatalRecord ?? $this->vaccineRecord;
    }

    public function serviceName(): string
    {
        return $this->prenatal_record_id ? 'Pre-Natal' : ($this->vaccine_record_id ? 'Vaccine' : 'General Check-up');
    }

    protected function casts(): array
    {
        return ['prescribed_on' => 'date'];
    }

    public function medicalRecord(): BelongsTo
    {
        return $this->belongsTo(MedicalRecord::class, 'medical_record_id', 'medical_record_id');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id', 'user_id');
    }

    public function medications(): HasMany
    {
        return $this->hasMany(PrescriptionMedication::class)->orderBy('id');
    }

    public function addendums(): HasMany
    {
        return $this->hasMany(MedicalRecordAddendum::class)->orderBy('created_at')->orderBy('id');
    }

    public function latestApprovedCorrection(): ?MedicalRecordAddendum
    {
        $this->loadMissing('addendums');

        return $this->addendums->where('addendum_type', 'correction')->where('status', 'approved')
            ->where('corrected_field', 'prescription')->sortByDesc('id')->sortByDesc('created_at')->first();
    }

    public function effectiveSummary(): string
    {
        return $this->latestApprovedCorrection()?->corrected_value ?? $this->recordSummary();
    }

    public function recordSummary(): string
    {
        $lines = [$this->prescribed_on->format('d M Y').' | '.$this->doctor_name];
        foreach ($this->medications as $index => $medication) {
            $lines[] = ($index + 1).'. '.$medication->name;
            foreach (PrescriptionMedication::FIELDS as $field => $label) {
                if ($field !== 'name' && filled($medication->{$field})) {
                    $lines[] = $label.': '.$medication->{$field};
                }
            }
        }

        return implode("\n", $lines);
    }
}

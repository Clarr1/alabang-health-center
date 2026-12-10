<?php

namespace App\Models;

use Database\Factories\VaccineRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class VaccineRecord extends Model
{
    /** @use HasFactory<VaccineRecordFactory> */
    use HasFactory;

    use ServiceRecordAddendums;

    protected $fillable = ['patient_id', 'queue_id', 'handled_by', 'visit_date', 'patient_snapshot', 'form_data', 'prescription_decision'];

    public function digitalPrescription(): HasOne
    {
        return $this->hasOne(Prescription::class, 'vaccine_record_id');
    }

    protected function casts(): array
    {
        return ['visit_date' => 'date', 'patient_snapshot' => 'array', 'form_data' => 'array'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(PatientInformation::class, 'patient_id', 'patient_id');
    }

    public function queue(): BelongsTo
    {
        return $this->belongsTo(Queue::class, 'queue_id', 'queue_id');
    }

    public function clinician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by', 'user_id');
    }

    public function doses(): HasMany
    {
        return $this->hasMany(ImmunizationDose::class);
    }
}

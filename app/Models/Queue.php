<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Queue extends Model
{
    use HasFactory;

    public const STATUSES = ['Waiting', 'Called', 'Vital Signs', 'Ready for Consultation', 'In Consultation', 'Completed', 'Cancelled', 'No Show'];

    public const TERMINAL_STATUSES = ['Completed', 'Cancelled', 'No Show'];

    public const SERVICES = ['Pre-Natal', 'Vaccine', "Doctor's Consultation"];

    public const CONSULTATION_SERVICE = "Doctor's Consultation";

    protected $attributes = ['service' => self::CONSULTATION_SERVICE];

    protected $primaryKey = 'queue_id';

    protected $hidden = ['consultation_draft'];

    protected $fillable = ['patient_id', 'queue_number', 'queue_date', 'service', 'status', 'called_at', 'completed_at', 'assigned_by', 'consulting_doctor_id'];

    protected function casts(): array
    {
        return ['consultation_draft' => 'array', 'draft_saved_at' => 'datetime', 'consultation_version' => 'integer', 'queue_date' => 'date', 'called_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function setQueueDateAttribute(mixed $value): void
    {
        $this->attributes['queue_date'] = Carbon::parse($value)->toDateString();
    }

    public function formattedQueueNumber(): string
    {
        return str_pad((string) $this->queue_number, 3, '0', STR_PAD_LEFT);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by', 'user_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(PatientInformation::class, 'patient_id', 'patient_id');
    }

    public function vitalSign(): HasOne
    {
        return $this->hasOne(VitalSign::class, 'queue_id', 'queue_id');
    }

    public function medicalRecord(): HasOne
    {
        return $this->hasOne(MedicalRecord::class, 'queue_id', 'queue_id');
    }

    public function prenatalRecord(): HasOne
    {
        return $this->hasOne(PrenatalRecord::class, 'queue_id', 'queue_id');
    }

    public function vaccineRecord(): HasOne
    {
        return $this->hasOne(VaccineRecord::class, 'queue_id', 'queue_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'Waiting' => 'Waiting for Vital Signs',
            'Called' => 'Called for Vital Signs',
            'Vital Signs' => 'Vital Signs in Progress',
            'Ready for Consultation' => 'Waiting for '.self::serviceLabel($this->service),
            'In Consultation' => 'In '.self::serviceLabel($this->service),
            default => $this->status,
        };
    }

    public static function serviceLabel(string $service): string
    {
        return $service === self::CONSULTATION_SERVICE ? 'General Check-up' : $service;
    }

    /** @return array<string, string> */
    public function actions(): array
    {
        if ($this->needsVitalSignsRecovery()) {
            return ['Vital Signs' => 'Record Missing Vital Signs', 'Cancelled' => 'Cancel'];
        }

        return match ($this->status) {
            'Waiting' => ['Called' => 'Call Patient', 'Cancelled' => 'Cancel'],
            'Called' => ['Vital Signs' => 'Start Vital Signs', 'No Show' => 'Mark No Show', 'Cancelled' => 'Cancel'],
            'Vital Signs' => ['Ready for Consultation' => 'Waiting for Assigned Service', 'Cancelled' => 'Cancel'],
            'Ready for Consultation' => ['In Consultation' => 'Start '.self::serviceLabel($this->service), 'Cancelled' => 'Cancel'],
            'In Consultation' => ['Completed' => 'Complete', 'Cancelled' => 'Cancel'],
            default => [],
        };
    }

    public function needsVitalSignsRecovery(): bool
    {
        return $this->service !== self::CONSULTATION_SERVICE
            && in_array($this->status, ['Ready for Consultation', 'In Consultation'], true)
            && ! $this->vitalSign()->exists()
            && ! $this->prenatalRecord()->exists()
            && ! $this->vaccineRecord()->exists()
            && ! $this->medicalRecord()->exists();
    }

    public function badgeClasses(): string
    {
        return match ($this->status) {
            'Waiting' => 'bg-yellow-100 text-yellow-800',
            'Called' => 'bg-blue-100 text-blue-800',
            'Vital Signs' => 'bg-purple-100 text-purple-800',
            'Ready for Consultation' => 'bg-indigo-100 text-indigo-800',
            'In Consultation' => 'bg-cyan-100 text-cyan-800',
            'Completed' => 'bg-green-100 text-green-800',
            'Cancelled' => 'bg-red-100 text-red-800',
            default => 'bg-gray-100 text-gray-800',
        };
    }
}

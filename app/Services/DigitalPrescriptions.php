<?php

namespace App\Services;

use App\Models\MedicalRecord;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use App\Models\User;
use App\Models\VaccineRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DigitalPrescriptions
{
    /** @return array<string, string> */
    public function attributes(): array
    {
        $attributes = ['prescriptionDecision' => 'prescription decision', 'medications' => 'medications'];
        foreach (PrescriptionMedication::FIELDS as $field => $label) {
            $attributes['medications.*.'.$field] = strtolower($label);
        }

        return $attributes;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(string $decision, bool $finalizing = true): array
    {
        $rules = ['prescriptionDecision' => [$finalizing ? 'required' : 'nullable', Rule::in(['yes', 'no'])]];
        if ($decision !== 'yes') {
            return $rules;
        }
        Gate::authorize('prescriptions-create');
        $rules['medications'] = ['required', 'array', 'min:1', 'max:30', 'list'];
        $rules['medications.*'] = ['array:'.implode(',', array_keys(PrescriptionMedication::FIELDS))];
        foreach (PrescriptionMedication::FIELDS as $field => $label) {
            $required = in_array($field, ['name', 'dosage', 'frequency', 'duration', 'quantity'], true);
            $rules['medications.*.'.$field] = [$finalizing && $required ? 'required' : 'nullable', 'string', 'max:'.($field === 'instructions' ? 2000 : ($field === 'quantity' ? 100 : 255))];
            if ($finalizing && $required) {
                $rules['medications.*.'.$field][] = 'not_regex:/^\s*$/u';
            }
        }

        return $rules;
    }

    /**
     * Called inside the originating visit's transaction after validation and locking.
     *
     * @param  array<int, array<string, string|null>>  $medications
     */
    public function create(MedicalRecord|PrenatalRecord|VaccineRecord $record, array $medications): Prescription
    {
        Gate::authorize('prescriptions-create');
        $user = User::whereKey(Auth::id())->lockForUpdate()->firstOrFail();
        Gate::forUser($user)->authorize('prescriptions-create');
        if (blank($user->fullName()) || in_array($user->fullName(), [$user->email, $user->username], true)) {
            throw ValidationException::withMessages(['prescriptionDecision' => 'Ask an administrator to complete your account full name before prescribing.']);
        }
        $queue = $record->queue;
        if ($queue === null || (int) $queue->patient_id !== (int) $record->patient_id
            || (int) $queue->consulting_doctor_id !== (int) $user->user_id
            || (int) $record->handled_by !== (int) $user->user_id) {
            throw ValidationException::withMessages(['queue' => 'The prescription must belong to your patient and assigned clinical visit.']);
        }
        $prescription = $record->digitalPrescription()->create([
            'doctor_id' => $user->user_id, 'doctor_name' => $user->prescriptionName(),
            'prescribed_on' => now('Asia/Manila')->toDateString(),
        ]);
        $prescription->medications()->createMany($medications);
        IndividualTreatmentRecord::audit((int) $record->patient_id, (int) $record->queue_id, 'prescription-finalized', $prescription->load('medications')->toArray());

        return $prescription;
    }
}

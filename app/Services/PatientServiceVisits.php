<?php

namespace App\Services;

use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\Queue;
use App\Models\VaccineRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PatientServiceVisits
{
    /** @return class-string<PrenatalRecord>|class-string<VaccineRecord> */
    public static function recordClass(string $service): string
    {
        return match ($service) {
            'Pre-Natal' => PrenatalRecord::class,
            'Vaccine' => VaccineRecord::class,
            default => abort(404),
        };
    }

    public function open(int $queueId, string $service): Queue
    {
        Gate::authorize('queue-consult');
        self::recordClass($service);

        return DB::transaction(function () use ($queueId, $service): Queue {
            $queue = Queue::where('service', $service)->lockForUpdate()->findOrFail($queueId);
            if ($queue->status === 'Completed') {
                $recordClass = self::recordClass($service);
                if (! $recordClass::where('queue_id', $queueId)->where('patient_id', $queue->patient_id)->exists()) {
                    throw ValidationException::withMessages(['queue' => 'No completed clinical record is available for this queue visit.']);
                }

                return $queue;
            }
            if ($queue->status === 'Ready for Consultation') {
                $queue = app(QueueWorkflow::class)->transition($queueId, 'Ready for Consultation', 'In Consultation');
            }
            $this->assertCurrentVisit($queue);

            return $queue;
        }, 5);
    }

    /** @param array<string, mixed> $data */
    public function save(int $queueId, int $patientId, string $service, array $data): PrenatalRecord|VaccineRecord
    {
        Gate::authorize('queue-consult');
        $recordClass = self::recordClass($service);

        return DB::transaction(function () use ($queueId, $patientId, $service, $data, $recordClass): PrenatalRecord|VaccineRecord {
            $queue = Queue::where('service', $service)->lockForUpdate()->findOrFail($queueId);
            $this->assertCurrentVisit($queue);
            if ((int) $queue->patient_id !== $patientId || $recordClass::where('queue_id', $queueId)->exists()) {
                throw ValidationException::withMessages(['queue' => 'Select the current unsaved visit for this patient.']);
            }
            $validated = Validator::make(['data' => $data], PatientServiceForms::rules($service))->validate()['data'];
            if ($service === 'Vaccine') {
                $seen = [];
                foreach ($validated['immunizations'] as $index => $dose) {
                    if ($dose['date'] > $queue->queue_date->toDateString()
                        || ($queue->patient->birthdate && $dose['date'] < $queue->patient->birthdate)) {
                        throw ValidationException::withMessages(['data.immunizations.'.$index.'.date' => 'Use a date between the patient birthday and this visit.']);
                    }
                    $key = $dose['antigen'].'|'.$dose['dose'];
                    if (in_array($key, $seen, true)) {
                        throw ValidationException::withMessages(['data.immunizations.'.$index.'.dose' => 'This antigen and dose already appear in this visit.']);
                    }
                    $seen[] = $key;
                }
            }
            $record = $recordClass::create([
                'prescription_decision' => null,
                'patient_id' => $queue->patient_id, 'queue_id' => $queueId, 'handled_by' => Auth::id(),
                'visit_date' => $queue->queue_date, 'patient_snapshot' => self::patientSnapshot($queue), 'form_data' => $validated,
            ]);
            if ($record instanceof VaccineRecord) {
                foreach ($validated['immunizations'] as $dose) {
                    $record->doses()->create([
                        'patient_id' => $queue->patient_id, 'vaccine_name' => $dose['antigen'],
                        'schedule' => $dose['dose'], 'dose' => $dose['dose'], 'status' => 'Completed',
                        'administered_at' => $dose['date'], 'administered_by' => Auth::user()->name, 'recorded_by' => Auth::id(),
                    ]);
                }
            }
            IndividualTreatmentRecord::audit($patientId, $queueId, $service === 'Vaccine' ? 'vaccine-completed' : 'prenatal-completed', $record->toArray());
            app(QueueWorkflow::class)->transition($queueId, 'In Consultation', 'Completed');

            return $record;
        }, 5);
    }

    /** @param array<int, array<string, string|null>> $medications */
    public function finishPrescription(int $queueId, int $patientId, string $service, string $decision, array $medications): ?Prescription
    {
        Gate::authorize('queue-consult');
        $recordClass = self::recordClass($service);

        return DB::transaction(function () use ($queueId, $patientId, $service, $recordClass, $decision, $medications): ?Prescription {
            $queue = Queue::where('service', $service)->lockForUpdate()->findOrFail($queueId);
            $record = $recordClass::where('queue_id', $queueId)->where('patient_id', $patientId)->lockForUpdate()->first();
            if ($queue->status !== 'Completed' || (int) $queue->patient_id !== $patientId
                || (int) $queue->consulting_doctor_id !== (int) Auth::id()
                || $record === null || (int) $record->handled_by !== (int) Auth::id()
                || $record->prescription_decision !== null || $record->digitalPrescription()->exists()) {
                throw ValidationException::withMessages(['queue' => 'Select your completed visit with a pending prescription decision. Finalized records require an addendum.']);
            }
            $values = Validator::make(['prescriptionDecision' => $decision, 'medications' => $medications], app(DigitalPrescriptions::class)->rules($decision))->validate();
            $prescription = $decision === 'yes' ? app(DigitalPrescriptions::class)->create($record, $values['medications']) : null;
            $record->update(['prescription_decision' => $decision]);
            IndividualTreatmentRecord::audit($patientId, $queueId, 'prescription-decision-finalized', ['service' => $service, 'decision' => $decision]);

            return $prescription;
        }, 5);
    }

    private function assertCurrentVisit(Queue $queue): void
    {
        if (! $queue->vitalSign()->where('patient_id', $queue->patient_id)->exists()
            || $queue->status !== 'In Consultation'
            || $queue->queue_date->toDateString() !== now('Asia/Manila')->toDateString()
            || (int) $queue->consulting_doctor_id !== (int) Auth::id()) {
            throw ValidationException::withMessages(['queue' => 'Select a current visit with completed vital signs and assigned to you. Another clinician may already be processing it.']);
        }
    }

    /** @return array{name: string, age: ?int, birthday: ?string, sex: ?string, address: ?string, contact_number: ?string} */
    public static function patientSnapshot(Queue $queue): array
    {
        $patient = $queue->patient;

        return [
            'name' => trim(implode(' ', array_filter([$patient->first_name, $patient->middle_name, $patient->last_name]))),
            'age' => $patient->age, 'birthday' => $patient->birthdate, 'sex' => $patient->sex,
            'address' => $patient->address, 'contact_number' => $patient->contact_number,
        ];
    }
}

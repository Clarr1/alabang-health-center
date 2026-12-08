<?php

namespace App\Services;

use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use App\Models\Queue;
use App\Models\VaccineRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class MedicalRecordsExport
{
    /** @var array<string, string> */
    private const VITAL_FIELDS = [
        'blood_pressure' => 'Blood Pressure (mmHg)', 'temperature' => 'Temperature (C)',
        'height' => 'Height (cm)', 'weight' => 'Weight (kg)', 'bmi' => 'BMI',
        'nutritional_status' => 'BMI / Nutrition Classification', 'nutrition_assessment_method' => 'Nutrition Assessment Method',
        'pulse_rate' => 'Pulse (bpm)', 'respiratory_rate' => 'Respiratory Rate',
        'oxygen_saturation' => 'Oxygen Saturation (%)', 'waistline' => 'Waistline (cm)',
    ];

    /** @var array<string, string> */
    private const CLINICAL_FIELDS = [
        'chief_complaint' => 'Chief Complaint', 'symptoms' => 'Symptoms', 'diagnosis' => 'Diagnosis',
        'physical_examination' => 'Physical Examination', 'treatment' => 'Treatment / Management',
        'prescription' => 'Legacy Prescription', 'consultation_notes' => 'General Check-up Notes',
        'laboratory_requests' => 'Laboratory Requests',
    ];

    /** @return resource */
    public function generate(): mixed
    {
        Gate::authorize('medical-records-view');
        $sheets = [];
        foreach ([MedicalRecord::class, PrenatalRecord::class, VaccineRecord::class] as $model) {
            $service = match ($model) {
                MedicalRecord::class => Queue::CONSULTATION_SERVICE,
                PrenatalRecord::class => 'Pre-Natal',
                VaccineRecord::class => 'Vaccine',
            };
            $sheets[] = [Queue::serviceLabel($service), $this->columns($service), $this->rows($model, $service),
                array_map(fn (string $key): string => 'vital.'.$key, ['temperature', 'height', 'weight', 'bmi', 'pulse_rate', 'respiratory_rate', 'oxygen_saturation', 'waistline'])];
        }
        $workbook = app(ExcelWorkbook::class)->generate($sheets);
        try {
            if (array_sum($workbook['counts']) === 0) {
                throw ValidationException::withMessages(['export' => 'There are no completed medical records to export.']);
            }
            app(AuditLogger::class)->recordMedicalExport($workbook['counts']);
        } catch (\Throwable $exception) {
            fclose($workbook['file']);
            throw $exception;
        }

        return $workbook['file'];
    }

    /** @return array<string, string> */
    private function columns(string $service): array
    {
        $columns = [
            'patient_id' => 'Patient ID', 'family_number' => 'Family Number', 'patient_name' => 'Patient Name',
            'sex' => 'Sex', 'birthdate' => 'Date of Birth', 'age_at_visit' => 'Age at Encounter',
            'record_id' => 'Record ID', 'queue_id' => 'Queue ID', 'queue_number' => 'Queue Number',
            'visit_date' => 'Encounter Date', 'encounter_at' => 'Encounter Time (PHT)',
            'clinician_id' => 'Clinician ID', 'clinician' => 'Attending Healthcare Personnel',
            'recorded_at' => 'Record Created (PHT)',
        ];
        foreach (self::VITAL_FIELDS as $key => $label) {
            $columns['vital.'.$key] = $label;
            if ($service === Queue::CONSULTATION_SERVICE) {
                $columns['original_vital.'.$key] = 'Original '.$label;
            }
        }
        $columns += ['vital_id' => 'Vital Signs ID', 'vital_recorded_at' => 'Vital Signs Recorded (PHT)', 'vital_recorded_by' => 'Vital Signs Recorded By'];
        if ($service === Queue::CONSULTATION_SERVICE) {
            foreach (self::CLINICAL_FIELDS + IndividualTreatmentRecord::NOTES as $key => $label) {
                $columns['clinical.'.$key] = $label;
                $columns['original.'.$key] = 'Original '.$label;
            }
            $columns += ['diagnosis_id' => 'Diagnosis Catalog ID', 'follow_up_date' => 'Follow-up Date', 'addendums' => 'Clinical Addendums and Corrections (JSON)'];
        } else {
            foreach (PatientServiceForms::sections($service) as $section => $fields) {
                foreach ($fields as $key => $field) {
                    $columns['form.'.$key] = $section.': '.$field['label'];
                }
            }
            foreach (PatientServiceForms::repeatingSections($service) as $key => $section) {
                $columns['form.'.$key] = $section['label'].' (JSON)';
            }
            $columns += ['form_data' => 'Original Complete Form (JSON)', 'patient_snapshot' => 'Encounter Patient Snapshot (JSON)', 'prescription_decision' => 'Prescription Decision'];
            if ($service === 'Vaccine') {
                $columns['doses'] = 'Associated Immunization Doses (JSON)';
            }
        }

        return $columns + [
            'prescription_id' => 'Digital Prescription ID', 'prescribed_on' => 'Prescription Date',
            'prescriber' => 'Prescribing Doctor (Saved Name)', 'medications' => 'Original Medications (JSON)',
            'original_prescription' => 'Original Digital Prescription', 'effective_prescription' => 'Effective Digital Prescription',
            'prescription_addendums' => 'Prescription Addendums and Corrections (JSON)',
        ];
    }

    /** @param class-string<MedicalRecord|PrenatalRecord|VaccineRecord> $model
     * @return \Generator<int, array<string, mixed>>
     */
    private function rows(string $model, string $service): \Generator
    {
        $table = (new $model)->getTable();
        $relations = ['patient.household', 'queue.vitalSign.recordedBy', 'digitalPrescription.medications', 'digitalPrescription.addendums.author', 'digitalPrescription.addendums.approvedBy'];
        $relations = array_merge($relations, $model === MedicalRecord::class
            ? ['handledBy', 'vitalSign.recordedBy', 'symptoms', 'addendums.author', 'addendums.approvedBy']
            : ['clinician']);
        if ($model === VaccineRecord::class) {
            $relations[] = 'doses';
        }
        $records = $model::query()->whereHas('patient')->where(function (Builder $query) use ($service, $table): void {
            $query->whereNull('queue_id')->orWhereHas('queue', function (Builder $queue) use ($service, $table): void {
                $queue->whereColumn('queues.patient_id', $table.'.patient_id')->where('service', $service)->where('status', 'Completed');
            });
        })->with($relations)->lazyById(250);

        foreach ($records as $record) {
            if ($record instanceof MedicalRecord) {
                $record->setRelation('addendums', $record->addendums->where('patient_id', $record->patient_id));
            }
            $date = PatientClinicalHistory::date($record);
            $patient = $record->patient;
            $vital = $record instanceof MedicalRecord ? $record->vitalSign : $record->queue?->vitalSign;
            if ($vital !== null && ((int) $vital->patient_id !== (int) $record->patient_id
                || ($record->queue_id !== null && (int) $vital->queue_id !== (int) $record->queue_id))) {
                $vital = null;
            }
            $row = [
                'patient_id' => (string) $patient->getKey(), 'family_number' => $patient->household?->family_number,
                'patient_name' => trim(implode(' ', array_filter([$patient->first_name, $patient->middle_name, $patient->last_name]))),
                'sex' => $patient->sex, 'birthdate' => $patient->birthdate,
                'age_at_visit' => $date === null ? null : app(PatientCategories::class)->age($patient->birthdate, $date),
                'record_id' => (string) $record->getKey(), 'queue_id' => $record->queue_id === null ? null : (string) $record->queue_id,
                'queue_number' => $record->queue?->formattedQueueNumber(), 'visit_date' => $date?->toDateString(),
                'encounter_at' => $record instanceof MedicalRecord ? $record->encounter_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s') : null,
                'clinician_id' => $record->handled_by === null ? null : (string) $record->handled_by,
                'clinician' => ($record instanceof MedicalRecord ? $record->handledBy : $record->clinician)?->name,
                'recorded_at' => $record->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
                'vital_id' => $vital === null ? null : (string) $vital->getKey(),
                'vital_recorded_at' => $vital?->recorded_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
                'vital_recorded_by' => $vital?->recordedBy?->name,
            ];
            foreach (self::VITAL_FIELDS as $key => $label) {
                $value = $vital?->{$key};
                $row['original_vital'][$key] = $value;
                $row['vital'][$key] = $vital === null ? null : ($record instanceof MedicalRecord ? $record->effectiveValue('vital_signs.'.$key, $value) : $value);
            }
            if ($record instanceof MedicalRecord) {
                foreach (self::CLINICAL_FIELDS + IndividualTreatmentRecord::NOTES as $key => $label) {
                    $original = $key === 'symptoms' ? implode(', ', $record->symptomNames()) : $record->{$key};
                    $row['original'][$key] = $this->value($original);
                    $row['clinical'][$key] = $this->value($record->effectiveValue($key, $original));
                }
                $row += ['diagnosis_id' => $record->diagnosis_id === null ? null : (string) $record->diagnosis_id,
                    'follow_up_date' => $record->follow_up_date?->toDateString(), 'addendums' => $this->addendums($record->addendums)];
            } else {
                $row['form'] = array_map(fn (mixed $value): mixed => $this->value($value), $record->form_data ?? []);
                $row += ['form_data' => $this->value($record->form_data), 'patient_snapshot' => $this->value($record->patient_snapshot), 'prescription_decision' => $record->prescription_decision];
                if ($record instanceof VaccineRecord) {
                    $row['doses'] = $this->value($record->doses->where('patient_id', $record->patient_id)->map->getAttributes()->values()->all());
                }
            }
            yield $row + $this->prescription($record->digitalPrescription, (int) $record->patient_id);
        }
    }

    /** @return array<string, mixed> */
    private function prescription(?Prescription $prescription, int $patientId): array
    {
        if ($prescription === null) {
            return [];
        }
        $addendums = $prescription->addendums->where('patient_id', $patientId);
        $correction = $addendums->where('status', 'approved')->where('addendum_type', 'correction')->where('corrected_field', 'prescription')
            ->sortByDesc('id')->sortByDesc('created_at')->first();

        return [
            'prescription_id' => (string) $prescription->getKey(), 'prescribed_on' => $prescription->prescribed_on?->toDateString(),
            'prescriber' => $prescription->doctor_name,
            'medications' => $this->value($prescription->medications->map(fn ($medication): array => $medication->only(['id', ...array_keys(PrescriptionMedication::FIELDS)]))->all()),
            'original_prescription' => $prescription->recordSummary(), 'effective_prescription' => $correction?->corrected_value ?? $prescription->recordSummary(),
            'prescription_addendums' => $this->addendums($addendums),
        ];
    }

    /** @param Collection<int, MedicalRecordAddendum> $addendums */
    private function addendums(Collection $addendums): string
    {
        return $this->value($addendums->map(fn (MedicalRecordAddendum $addendum): array => [
            ...$addendum->only(['id', 'addendum_type', 'status', 'reason', 'other_reason', 'content', 'corrected_field', 'corrected_field_label', 'original_value', 'corrected_value', 'user_id', 'approved_by', 'supervising_physician_id']),
            'author' => $addendum->author?->name, 'approver' => $addendum->approvedBy?->name,
            'created_at' => $addendum->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
            'approved_at' => $addendum->approved_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
        ])->values()->all());
    }

    private function value(mixed $value): mixed
    {
        return is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $value;
    }
}

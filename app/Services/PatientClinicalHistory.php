<?php

namespace App\Services;

use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Queue;
use App\Models\VaccineRecord;
use App\Models\VitalSign;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class PatientClinicalHistory
{
    public static function service(MedicalRecord|PrenatalRecord|VaccineRecord $record): string
    {
        return match (true) {
            $record instanceof PrenatalRecord => 'Pre-Natal',
            $record instanceof VaccineRecord => 'Vaccine',
            default => Queue::CONSULTATION_SERVICE,
        };
    }

    public static function date(MedicalRecord|PrenatalRecord|VaccineRecord $record): ?Carbon
    {
        $date = $record instanceof MedicalRecord
            ? ($record->consultation_date ?? $record->encounter_at ?? $record->queue?->queue_date ?? $record->created_at)
            : ($record->visit_date ?? $record->queue?->queue_date ?? $record->created_at);

        return $date === null ? null : Carbon::parse($date)->timezone('Asia/Manila');
    }

    /** @return Collection<int, MedicalRecord|PrenatalRecord|VaccineRecord> */
    public function encounters(PatientInformation $patient): Collection
    {
        return $patient->medicalRecords->toBase()->concat($patient->prenatalRecords)->concat($patient->vaccineRecords)
            ->filter(fn ($record): bool => (int) $record->patient_id === (int) $patient->getKey()
                && ($record->queue_id === null || ((int) $record->queue?->patient_id === (int) $patient->getKey()
                    && $record->queue?->service === self::service($record)
                    && $record->queue?->status === 'Completed')))
            ->sortByDesc(fn ($record): string => (self::date($record)?->format('Y-m-d H:i:s') ?? '').'|'.self::service($record).'|'.str_pad((string) $record->getKey(), 12, '0', STR_PAD_LEFT))
            ->values();
    }

    public function loadService(PrenatalRecord|VaccineRecord $record): void
    {
        $record->loadMissing(['patient.household', 'queue', 'clinician', 'addendums.author', 'addendums.approvedBy', 'addendums.supervisingPhysician', 'digitalPrescription.medications', 'digitalPrescription.addendums.author']);
        $record->setRelation('vitalSign', $record->queue_id === null ? null : VitalSign::with('recordedBy')
            ->where('patient_id', $record->patient_id)->where('queue_id', $record->queue_id)->first());
        if ($record instanceof VaccineRecord) {
            $record->loadMissing(['doses' => fn ($query) => $query->where('patient_id', $record->patient_id)]);
        }
    }

    /** @return array<string, array<string, string>> */
    public function sections(PrenatalRecord|VaccineRecord $record, bool $original = false): array
    {
        $sections = [];
        $service = self::service($record);
        $data = $original ? $record->form_data : $record->effectiveFormData();
        foreach (PatientServiceForms::sections($service) as $title => $fields) {
            foreach ($fields as $key => $field) {
                $value = $data[$key] ?? null;
                if (filled($value)) {
                    $sections[$title][$field['label']] = is_array($value) ? implode(', ', $value) : (string) $value;
                }
            }
        }
        foreach (PatientServiceForms::repeatingSections($service) as $key => $section) {
            foreach ($data[$key] ?? [] as $index => $row) {
                foreach ($section['fields'] as $field => $definition) {
                    if (filled($row[$field] ?? null)) {
                        $sections[$section['label'].' #'.($index + 1)][$definition['label']] = (string) $row[$field];
                    }
                }
            }
        }
        if ($record instanceof VaccineRecord) {
            foreach ($record->doses as $index => $dose) {
                foreach (['vaccine_name' => 'Vaccine name', 'dose' => 'Dose', 'administered_at' => 'Date administered', 'administered_by' => 'Administered by', 'status' => 'Status'] as $field => $label) {
                    if (filled($dose->{$field})) {
                        $sections['Original vaccine administration #'.($index + 1)][$label] = $field === 'administered_at' ? $dose->administered_at->format('M j, Y') : (string) $dose->{$field};
                    }
                }
            }
        }
        $vital = $record->getRelation('vitalSign');
        if ($vital !== null) {
            foreach (['blood_pressure' => 'Blood pressure (mmHg)', 'temperature' => 'Temperature (C)', 'pulse_rate' => 'Pulse (bpm)', 'respiratory_rate' => 'Respiratory rate (breaths/min)', 'height' => 'Height (cm)', 'weight' => 'Weight (kg)', 'bmi' => 'BMI', 'oxygen_saturation' => 'Oxygen saturation (%)', 'waistline' => 'Waistline (cm)', 'nutritional_status' => 'Nutritional status', 'nutrition_assessment_method' => 'Nutrition assessment method'] as $field => $label) {
                $value = $original ? $vital->{$field} : $record->effectiveValue('vital_signs.'.$field, $vital->{$field});
                if (filled($value)) {
                    $sections['Visit vital signs'][$label] = (string) $value;
                }
            }
            $sections['Visit vital signs']['Recorded by'] = $vital->recordedBy?->name ?? 'Not recorded';
            $sections['Visit vital signs']['Recorded at'] = $vital->recorded_at?->timezone('Asia/Manila')->format('M j, Y g:i A') ?? 'Not recorded';
            $bmi = $original ? $vital->bmi : $record->effectiveValue('vital_signs.bmi', $vital->bmi);
            $age = app(PatientCategories::class)->age($record->patient?->birthdate, $vital->recorded_at ?? $record->visit_date);
            $sections['Visit vital signs']['BMI classification'] = match (true) {
                blank($bmi) => 'Not recorded',
                $age === null => 'Age unavailable',
                $age < 20 => 'Age-specific assessment required',
                (float) $bmi < 18.5 => 'Underweight',
                (float) $bmi < 25 => 'Normal',
                (float) $bmi < 30 => 'Overweight',
                default => 'Obese',
            };
        }

        return $sections;
    }
}

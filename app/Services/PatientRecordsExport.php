<?php

namespace App\Services;

use App\Models\ImmunizationDose;
use App\Models\PatientCondition;
use App\Models\PatientInformation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class PatientRecordsExport
{
    /** @param Builder<PatientInformation> $query @return resource */
    public function generate(Builder $query): mixed
    {
        Gate::authorize('patient-records-view');
        $fields = $this->patientFields();
        $ids = (clone $query)->reorder()->select('patient_information.patient_id');
        $sheets = [
            ['Patients', $fields, (clone $query)->with(['household', 'registrationProfile'])->lazy(250)],
            ['Conditions', ['patient_id' => 'Patient ID', 'name' => 'Condition', 'status' => 'Status', 'notes' => 'Notes', 'ended_at' => 'Ended at'],
                PatientCondition::query()->whereIn('patient_id', clone $ids)->orderBy('id')->lazy(250)],
            ['Immunization Doses', ['patient_id' => 'Patient ID', 'vaccine_name' => 'Vaccine', 'schedule' => 'Schedule', 'dose' => 'Dose', 'status' => 'Status', 'administered_at' => 'Date administered', 'administered_by' => 'Administered by', 'remarks' => 'Remarks'],
                ImmunizationDose::query()->whereIn('patient_id', clone $ids)->orderBy('id')->lazy(250)],
        ];
        $workbook = app(ExcelWorkbook::class)->generate($sheets);
        try {
            app(AuditLogger::class)->recordPatientExport($workbook['counts']['Patients']);
        } catch (\Throwable $exception) {
            fclose($workbook['file']);
            throw $exception;
        }

        return $workbook['file'];
    }

    /** @return array<string, string> */
    private function patientFields(): array
    {
        $fields = [
            'patient_id' => 'Patient ID', 'household.family_number' => 'Family Number',
            'first_name' => 'First Name', 'middle_name' => 'Middle Name', 'last_name' => 'Last Name',
            'sex' => 'Sex', 'birthdate' => 'Date of Birth', 'age' => 'Current Age',
            'contact_number' => 'Contact Number', 'address' => 'Complete Address',
            'surveillance_residence' => 'Surveillance Residence', 'registration_date' => 'Registration Date',
            'status' => 'Record Status', 'household_relationship' => 'Household Relationship',
            'patient_category' => 'Registered Patient Category', 'current_category' => 'Current Patient Category',
            'category_override_reason' => 'Category Override Reason', 'sms_consent' => 'SMS Consent',
            'emergency_contact' => 'Emergency Contact Details', 'emergency_contact_first_name' => 'Emergency Contact First Name',
            'emergency_contact_middle_initial' => 'Emergency Contact Middle Initial', 'emergency_contact_last_name' => 'Emergency Contact Last Name',
        ];
        foreach (PatientRegistrationSchema::householdFields() as $key => $field) {
            $fields['household.'.$key] = 'Household: '.$field['label'];
        }
        foreach (PatientRegistrationSchema::sections() as $section => $columns) {
            if (PatientRegistrationSchema::sensitive($section) && Gate::denies('patient-sensitive')) {
                continue;
            }
            foreach ($columns as $key => $field) {
                $fields['registrationProfile.'.$key] = $section.': '.$field['label'];
            }
        }

        return $fields;
    }
}

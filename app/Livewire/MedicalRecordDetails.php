<?php

namespace App\Livewire;

use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Services\AuditLogger;
use App\Services\PatientClinicalHistory;
use App\Services\PatientRegistration;
use App\Services\PatientServiceForms;
use App\Services\PatientServiceVisits;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Medical Record Details')]
class MedicalRecordDetails extends Component
{
    use PatientHouseholdContext;

    #[Locked]
    public bool $embedded = false;

    #[Locked]
    public bool $fullHistory = false;

    #[Locked]
    public bool $familyMedicalContext = false;

    #[Locked]
    public int $patientId;

    #[Locked]
    public string $backUrl;

    #[Locked]
    public ?int $addendumMedicalRecordId = null;

    #[Locked]
    public ?int $addendumPrescriptionId = null;

    #[Locked]
    public ?int $addendumServiceRecordId = null;

    #[Locked]
    public string $addendumService = '';

    public function openServiceAddendum(string $service, int $recordId): void
    {
        Gate::authorize('medical-record-addendum-create');
        $this->contextPatient();
        $record = PatientServiceVisits::recordClass($service)::where('patient_id', $this->patientId)->find($recordId);
        abort_if($record === null, 404);
        $this->assertAddendumEncounter($record);
        $this->closeAddendum();
        $this->addendumService = $service;
        $this->addendumServiceRecordId = $recordId;
        $this->addendumPrescriptionId = $record->digitalPrescription?->id;
    }

    private function assertAddendumEncounter(MedicalRecord|PrenatalRecord|VaccineRecord $record): void
    {
        Gate::authorize('medical-records-view');
        $this->contextPatient();
        abort_unless((int) $record->patient_id === $this->patientId, 404);
        abort_unless($record->queue?->status === 'Completed'
            && (int) $record->queue->patient_id === $this->patientId
            && $record->queue->service === PatientClinicalHistory::service($record), 422, 'Only completed matching clinical encounters can receive addendums.');
    }

    private function serviceAddendumRecord(): PrenatalRecord|VaccineRecord
    {
        return PatientServiceVisits::recordClass($this->addendumService)::where('patient_id', $this->patientId)->findOrFail($this->addendumServiceRecordId);
    }

    public function openPrescriptionAddendum(int $prescriptionId): void
    {
        Gate::authorize('medical-record-addendum-create');
        $prescription = $this->patientPrescription($prescriptionId);
        $record = $prescription->originRecord();
        $this->assertAddendumEncounter($record);
        if ($record instanceof MedicalRecord) {
            $this->openAddendum($record->getKey());
        } else {
            $this->openServiceAddendum(PatientClinicalHistory::service($record), $record->getKey());
        }
        $this->addendumPrescriptionId = $prescriptionId;
        $this->addendumType = 'supplementary';
        $this->correctedField = 'prescription';
    }

    public function updatedCorrectedField(): void
    {
        Gate::authorize('medical-record-addendum-create');
        $this->resetValidation('correctedValue');
        $this->correctedValue = '';
    }

    public function updatedAddendumType(): void
    {
        Gate::authorize('medical-record-addendum-create');
        if ($this->addendumType === 'correction' && ! isset($this->correctionFieldOptions()[$this->correctedField])) {
            $this->reset('correctedField', 'correctedValue');
            $this->resetValidation('correctedField');
        }
    }

    private function patientPrescription(int $prescriptionId): Prescription
    {
        $prescription = Prescription::findOrFail($prescriptionId);
        abort_unless((int) $prescription->originRecord()?->patient_id === $this->patientId, 404);

        return $prescription;
    }

    public string $serviceFilter = '';

    public string $addendumReason = '';

    public string $otherAddendumReason = '';

    public string $addendumContent = '';

    public bool $savingAddendum = false;

    public string $addendumSuccessMessage = '';

    public string $addendumType = 'supplementary';

    public string $correctedField = '';

    public string $correctedValue = '';

    public string $correctionReason = '';

    public bool $approvalRequired = false;

    public ?int $supervisingPhysicianId = null;

    public function mount(PatientInformation $record, ?int $familyHouseholdId = null, bool $embedded = false): void
    {
        Gate::authorize('medical-records-view');

        $this->patientId = $record->patient_id;
        $this->familyHouseholdId = $familyHouseholdId;
        $this->embedded = $embedded;
        $this->fullHistory = request()->routeIs('medical-records.history');
        $this->familyMedicalContext = request()->routeIs('medical-records.families.members.show');
        $patient = $this->contextPatient();
        $this->backUrl = $familyHouseholdId === null || Gate::denies('queue-view') ? route('medical-records.index', request()->only(['search', 'service', 'fromDate', 'toDate', 'page'])) : route('families.show', $familyHouseholdId);
        if ($this->fullHistory) {
            $this->backUrl = route('medical-records.show', $record);
        }
        if ($this->familyMedicalContext) {
            $this->backUrl = route('medical-records.families.show', $familyHouseholdId);
        }
        if ($familyHouseholdId !== null) {
            app(PatientRegistration::class)->audit($patient, 'family-member-record-accessed', ['household_id' => $familyHouseholdId], $familyHouseholdId);
        }
        if (request()->filled('addendumService') && request()->filled('addendumRecord')) {
            $this->openServiceAddendum((string) request()->query('addendumService'), (int) request()->query('addendumRecord'));
        }
    }

    public function openAddendum(int $medicalRecordId): void
    {
        Gate::authorize('medical-record-addendum-create');
        $this->addendumPrescriptionId = null;
        $this->addendumServiceRecordId = null;
        $this->addendumService = '';

        $record = MedicalRecord::query()
            ->with('queue')
            ->whereKey($medicalRecordId)
            ->where('patient_id', $this->patientId)
            ->firstOrFail();

        $this->assertAddendumEncounter($record);

        $this->resetValidation();
        $this->reset('addendumReason', 'otherAddendumReason', 'addendumContent', 'addendumSuccessMessage', 'addendumType', 'correctedField', 'correctedValue', 'correctionReason', 'approvalRequired', 'supervisingPhysicianId');
        $this->addendumType = 'supplementary';
        $this->addendumMedicalRecordId = $record->medical_record_id;
        $this->addendumPrescriptionId = $record->digitalPrescription?->id;
    }

    public function closeAddendum(): void
    {
        Gate::authorize('medical-record-addendum-create');
        $this->resetValidation();
        $this->addendumMedicalRecordId = null;
        $this->addendumPrescriptionId = null;
        $this->addendumServiceRecordId = null;
        $this->addendumService = '';
        $this->reset('addendumReason', 'otherAddendumReason', 'addendumContent', 'savingAddendum', 'addendumType', 'correctedField', 'correctedValue', 'correctionReason', 'approvalRequired', 'supervisingPhysicianId');
    }

    public function saveAddendum(): void
    {
        Gate::authorize('medical-record-addendum-create');

        if ($this->savingAddendum) {
            return;
        }

        if (! in_array($this->addendumType, ['supplementary', 'correction'], true)) {
            $this->addError('addendumType', 'Select a valid addendum type.');

            return;
        }

        if ($this->addendumType === 'supplementary') {
            $this->validate([
                'addendumReason' => ['required', 'in:Missing Information,Additional Examination Findings,Additional Clinical Notes,Clarification of Previous Documentation,Other'],
                'otherAddendumReason' => ['required_if:addendumReason,Other', 'nullable', 'string', 'max:255'],
                'addendumContent' => ['required', 'string', 'max:10000'],
            ]);
            if ($this->addendumServiceRecordId !== null) {
                $this->validate(['correctedField' => ['required', Rule::in(['encounter', ...array_keys($this->supplementaryFieldOptions())])]]);
            }
        } else {
            $this->validate([
                'correctedField' => ['required', 'string', Rule::in(array_keys($this->correctionFieldOptions()))],
                'correctedValue' => [Rule::requiredIf($this->correctedField !== 'symptoms'), 'nullable', 'string', 'max:10000'],
                'correctionReason' => ['required', 'string', 'min:3', 'max:1000'],
                'supervisingPhysicianId' => ['nullable', 'integer', Rule::exists('users', 'user_id')->where('role', 'Doctor')->where('is_active', true)],
            ]);

            if (str_starts_with($this->correctedField, 'vital_signs.')) {
                $field = substr($this->correctedField, strlen('vital_signs.'));
                $rules = match ($field) {
                    'blood_pressure' => ['regex:/^[0-9]{1,3}\/[0-9]{1,3}$/D', function (string $attribute, mixed $value, \Closure $fail): void {
                        if (preg_match('/^([0-9]+)\/([0-9]+)$/D', (string) $value, $matches) === 1 && ((int) $matches[1] < 1 || (int) $matches[1] > 300 || (int) $matches[2] < 1 || (int) $matches[2] > 200 || (int) $matches[2] >= (int) $matches[1])) {
                            $fail('Enter a valid systolic/diastolic pressure in mmHg.');
                        }
                    }],
                    'temperature' => ['numeric', 'between:25,45'],
                    'pulse_rate' => ['integer', 'between:0,220'],
                    'respiratory_rate' => ['integer', 'between:0,80'],
                    'height' => ['numeric', 'between:20,300'],
                    'weight' => ['numeric', 'between:0.1,500'],
                    'bmi' => ['numeric', 'between:0,999.9'],
                    'oxygen_saturation' => ['numeric', 'between:0,100'],
                    'waistline' => ['numeric', 'gt:0', 'max:300'],
                    default => ['string', 'max:255'],
                };
                $this->validate(['correctedValue' => ['required', ...$rules]]);
            }

            if ($this->approvalRequired && $this->supervisingPhysicianId === null) {
                $this->addError('supervisingPhysicianId', 'Select a supervising physician for approval.');

                return;
            }
        }

        if ($this->addendumServiceRecordId !== null && str_starts_with($this->correctedField, 'form_data.') && $this->addendumType === 'correction') {
            $record = $this->serviceAddendumRecord();
            $data = $record->effectiveFormData();
            $path = substr($this->correctedField, 10);
            $value = is_array(data_get($data, $path)) ? json_decode($this->correctedValue, true) : $this->correctedValue;
            data_set($data, $path, $value);
            $rules = array_filter(PatientServiceForms::rules($this->addendumService),
                fn (string $key): bool => Str::is($key, 'data.'.$path) || $key === 'data.'.$path.'.*', ARRAY_FILTER_USE_KEY);
            $validator = Validator::make(['data' => $data], $rules);
            if ($validator->fails()) {
                $this->addError('correctedValue', $validator->errors()->first());

                return;
            }
            if ($record instanceof VaccineRecord && str_starts_with($path, 'immunizations.')) {
                try {
                    PatientServiceForms::validateImmunizations($data['immunizations'], $record->queue);
                } catch (ValidationException $exception) {
                    $this->addError('correctedValue', collect($exception->errors())->flatten()->first());

                    return;
                }
            }
        }

        if ($this->addendumMedicalRecordId === null && $this->addendumPrescriptionId === null && $this->addendumServiceRecordId === null) {
            $this->addendumContent = trim($this->addendumContent);
            $this->addError('addendumContent', 'Select a clinical encounter before saving an addendum.');

            return;
        }

        $this->savingAddendum = true;

        try {
            DB::transaction(function (): void {
                $prescription = $this->addendumType === 'supplementary' && $this->addendumPrescriptionId !== null && $this->correctedField === 'prescription'
                    ? $this->patientPrescription($this->addendumPrescriptionId) : null;
                $record = $prescription?->originRecord() ?? ($this->addendumServiceRecordId !== null ? $this->serviceAddendumRecord() : MedicalRecord::query()
                    ->with('queue')
                    ->whereKey($this->addendumMedicalRecordId)
                    ->where('patient_id', $this->patientId)
                    ->firstOrFail());

                $record->setRelation('queue', $record->queue()->lockForUpdate()->firstOrFail());
                $this->assertAddendumEncounter($record);

                $originalValue = null;
                $fieldLabel = $this->addendumServiceRecordId !== null
                    ? ($this->correctedField === 'encounter' ? $this->addendumService.' encounter' : ($this->supplementaryFieldOptions()[$this->correctedField] ?? null)) : null;
                $status = 'approved';

                if ($this->addendumType === 'correction') {
                    [$fieldLabel, $originalValue] = $this->correctionFieldValue($record, $this->correctedField);
                    if ($fieldLabel === null) {
                        abort(422, 'The selected field cannot be corrected.');
                    }
                    $status = $this->approvalRequired ? 'pending' : 'approved';
                }

                $addendum = MedicalRecordAddendum::create([
                    'medical_record_id' => $prescription === null && $record instanceof MedicalRecord ? $record->getKey() : null,
                    'prenatal_record_id' => $prescription === null && $record instanceof PrenatalRecord ? $record->getKey() : null,
                    'vaccine_record_id' => $prescription === null && $record instanceof VaccineRecord ? $record->getKey() : null,
                    'prescription_id' => $prescription?->id,
                    'patient_id' => $record->patient_id,
                    'user_id' => auth()->id(),
                    'addendum_type' => $this->addendumType,
                    'reason' => $this->addendumType === 'supplementary'
                        ? ($this->addendumReason === 'Other' ? 'Other' : $this->addendumReason)
                        : 'Correction',
                    'other_reason' => $this->addendumType === 'supplementary' && $this->addendumReason === 'Other'
                        ? trim($this->otherAddendumReason)
                        : null,
                    'content' => $this->addendumType === 'supplementary'
                        ? trim($this->addendumContent)
                        : trim($this->correctionReason),
                    'corrected_field' => $this->addendumType === 'correction' || $this->addendumServiceRecordId !== null ? $this->correctedField : null,
                    'corrected_field_label' => $fieldLabel,
                    'original_value' => $this->addendumType === 'correction' ? $this->serializedCorrectionValue($originalValue) : null,
                    'corrected_value' => $this->addendumType === 'correction' ? trim($this->correctedValue) : null,
                    'status' => $status,
                    'supervising_physician_id' => $this->addendumType === 'correction' && $this->approvalRequired ? $this->supervisingPhysicianId : null,
                    'approved_by' => $status === 'approved' ? auth()->id() : null,
                    'approved_at' => $status === 'approved' ? now() : null,
                    'created_at' => now(),
                ]);

                app(AuditLogger::class)->recordCreate($addendum);
            });

            $this->addendumSuccessMessage = 'Addendum saved successfully.';
            $this->addendumMedicalRecordId = null;
            $this->addendumPrescriptionId = null;
            $this->addendumServiceRecordId = null;
            $this->addendumService = '';
            $this->reset('addendumReason', 'otherAddendumReason', 'addendumContent', 'addendumType', 'correctedField', 'correctedValue', 'correctionReason', 'approvalRequired', 'supervisingPhysicianId');
            $this->addendumType = 'supplementary';
        } finally {
            $this->savingAddendum = false;
        }
    }

    /** @return array<string, string> */
    public function correctionFieldOptions(): array
    {
        $options = [
            'diagnosis' => 'Assessment / Diagnosis',
            'chief_complaint' => 'Chief Complaint',
            'symptoms' => 'Symptoms',
            'consultation_notes' => 'General Check-up Notes',
            'assessment_notes' => 'Assessment Notes',
            'treatment' => 'Treatment Plan',
            'physical_examination' => 'Physical Examination',
            'vital_signs.blood_pressure' => 'Vital Signs: Blood Pressure (mmHg)',
            'vital_signs.temperature' => 'Vital Signs: Temperature (°C)',
            'vital_signs.pulse_rate' => 'Vital Signs: Pulse (bpm)',
            'vital_signs.respiratory_rate' => 'Vital Signs: Respiratory Rate (breaths/min)',
            'vital_signs.height' => 'Vital Signs: Height (cm)',
            'vital_signs.weight' => 'Vital Signs: Weight (kg)',
            'vital_signs.bmi' => 'Vital Signs: BMI',
            'vital_signs.oxygen_saturation' => 'Vital Signs: Oxygen Saturation (%)',
            'vital_signs.waistline' => 'Vital Signs: Waistline (cm)',
            'vital_signs.nutritional_status' => 'Vital Signs: Nutritional Status',
            'vital_signs.nutrition_assessment_method' => 'Vital Signs: Nutrition Assessment Method',
        ];
        if ($this->addendumServiceRecordId === null) {
            return $options;
        }
        $options = array_filter($options, fn (string $key): bool => str_starts_with($key, 'vital_signs.'), ARRAY_FILTER_USE_KEY);
        $record = $this->serviceAddendumRecord();
        foreach (PatientServiceForms::sections($this->addendumService) as $section => $fields) {
            foreach ($fields as $key => $field) {
                $options['form_data.'.$key] = $this->addendumService.': '.$section.' / '.$field['label'];
            }
        }
        foreach (PatientServiceForms::repeatingSections($this->addendumService) as $key => $section) {
            foreach ($record->form_data[$key] ?? [] as $index => $row) {
                foreach ($section['fields'] as $field => $definition) {
                    $options['form_data.'.$key.'.'.$index.'.'.$field] = $section['label'].' #'.($index + 1).': '.$definition['label'];
                }
            }
        }

        return $options;
    }

    /** @return array<string, string> */
    public function supplementaryFieldOptions(): array
    {
        $options = $this->correctionFieldOptions();
        if ($this->addendumPrescriptionId !== null) {
            $options['prescription'] = 'Digital Prescription';
        }

        return $options;
    }

    /** @return array{0: ?string, 1: mixed} */
    public function correctionFieldValue(MedicalRecord|PrenatalRecord|VaccineRecord $record, string $field): array
    {
        $options = $this->correctionFieldOptions();
        if (! isset($options[$field])) {
            return [null, null];
        }

        if (str_starts_with($field, 'vital_signs.')) {
            $vitalSign = $record->vitalSign()->where('patient_id', $record->patient_id)->first();
            if ($vitalSign === null || ($record->queue_id !== null && (int) $vitalSign->queue_id !== (int) $record->queue_id)) {
                return [null, null];
            }

            return [$options[$field], $vitalSign->getAttribute(substr($field, strlen('vital_signs.')))];
        }

        if (! $record instanceof MedicalRecord && str_starts_with($field, 'form_data.')) {
            return [$options[$field], data_get($record->form_data, substr($field, 10))];
        }

        $medicalFields = ['diagnosis', 'chief_complaint', 'consultation_notes', 'assessment_notes', 'treatment', 'physical_examination'];
        if (in_array($field, $medicalFields, true)) {
            $value = $record->getAttribute($field);

            return [$options[$field], is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value];
        }

        if ($field === 'symptoms') {
            $record->loadMissing('symptoms');

            return [$options[$field], implode(', ', $record->symptomNames())];
        }

        return [null, null];
    }

    private function serializedCorrectionValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    public function approveCorrection(int $addendumId): void
    {
        $this->reviewCorrection($addendumId, 'approved');
    }

    public function rejectCorrection(int $addendumId): void
    {
        $this->reviewCorrection($addendumId, 'rejected');
    }

    private function reviewCorrection(int $addendumId, string $status): void
    {
        Gate::authorize('medical-record-addendum-approve');
        Gate::authorize('medical-records-view');
        $this->contextPatient();

        DB::transaction(function () use ($addendumId, $status): void {
            $addendum = MedicalRecordAddendum::query()
                ->whereKey($addendumId)
                ->where('patient_id', $this->patientId)
                ->where('addendum_type', 'correction')
                ->where('status', 'pending')
                ->lockForUpdate()
                ->firstOrFail();

            if ($addendum->supervising_physician_id !== null
                && (int) $addendum->supervising_physician_id !== (int) auth()->id()) {
                abort(403, 'Only the designated supervising physician may approve this correction.');
            }

            $addendum->approved_by = auth()->id();
            $addendum->approved_at = now();
            $addendum->status = $status;
            $addendum->saveQuietly();

            app(AuditLogger::class)->recordApproval($addendum);
        });

        $this->addendumSuccessMessage = 'Correction '.$status.' successfully.';
    }

    public function render(): View
    {
        Gate::authorize('medical-records-view');

        $patient = $this->contextPatientQuery()->with([
            'prenatalRecords.queue', 'prenatalRecords.clinician', 'prenatalRecords.digitalPrescription.medications', 'prenatalRecords.digitalPrescription.addendums.author',
            'vaccineRecords.queue', 'vaccineRecords.clinician', 'vaccineRecords.digitalPrescription.medications', 'vaccineRecords.digitalPrescription.addendums.author',
            'household',
            'medicalRecords' => function (HasMany $records): void {
                $records->with(['digitalPrescription.medications', 'digitalPrescription.addendums.author', 'handledBy', 'vitalSign' => function (BelongsTo $measurements): void {
                    $measurements->where('patient_id', $this->patientId);
                    $measurements->with('recordedBy');
                }, 'queue', 'symptoms', 'addendums.author', 'addendums.approvedBy', 'addendums.supervisingPhysician'])
                    ->orderByDesc('consultation_date')->orderByRaw('COALESCE(encounter_at, created_at) DESC')->orderByDesc('medical_record_id');
            },
            'vitalSigns' => function (HasMany $measurements): void {
                $measurements->with('recordedBy')->orderByDesc('recorded_at')->orderByDesc('vital_id');
            },
            'followUps' => function (HasMany $followUps): void {
                $followUps->with(['consultation' => function (BelongsTo $consultation): void {
                    $consultation->where('patient_id', $this->patientId);
                }])->orderByDesc('scheduled_at')->orderByDesc('id');
            },
        ])->findOrFail($this->patientId);

        $history = app(PatientClinicalHistory::class);
        $encounters = $history->encounters($patient);
        $filteredEncounters = $encounters->filter(fn ($record): bool => $this->serviceFilter === '' || PatientClinicalHistory::service($record) === $this->serviceFilter);
        $visibleEncounters = $filteredEncounters;
        foreach ($visibleEncounters as $encounter) {
            if ($encounter instanceof MedicalRecord && $encounter->vitalSign !== null && $encounter->queue_id !== null
                && (int) $encounter->vitalSign->queue_id !== (int) $encounter->queue_id) {
                $encounter->setRelation('vitalSign', null);
            }
            if (! $encounter instanceof MedicalRecord) {
                $history->loadService($encounter);
            }
        }

        $selectedAddendumRecord = $this->addendumServiceRecordId !== null ? $this->serviceAddendumRecord()
            : ($this->addendumPrescriptionId !== null ? $this->patientPrescription($this->addendumPrescriptionId)->originRecord()
                : ($this->addendumMedicalRecordId !== null ? $patient->medicalRecords->firstWhere('medical_record_id', $this->addendumMedicalRecordId) : null));
        if ($selectedAddendumRecord instanceof PrenatalRecord || $selectedAddendumRecord instanceof VaccineRecord) {
            $history->loadService($selectedAddendumRecord);
        }

        return view('livewire.medical-record-details', [
            'selectedAddendumRecord' => $selectedAddendumRecord,
            'encounters' => $encounters,
            'visibleEncounters' => $visibleEncounters,
            'patient' => $patient,
            'latestQueue' => $patient->queues()->orderByDesc('queue_date')->orderByDesc('queue_id')->first(),
            'supervisingPhysicians' => User::query()->where('role', 'Doctor')->where('is_active', true)->orderBy('name')->get(),
        ])->title(match (true) {
            $this->fullHistory => 'Full Medical History',
            $this->familyMedicalContext => 'Family Member Medical History',
            $this->familyHouseholdId !== null => 'Family Member Patient Record',
            default => 'Medical Record Details',
        });
    }
}

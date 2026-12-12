<?php

namespace App\Livewire;

use App\Models\Household;
use App\Models\PatientInformation;
use App\Services\PatientRegistration;
use App\Services\PatientRegistrationSchema;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Patient Registration')]
class PatientInformationForm extends Component
{
    use PatientFormFields {
        duplicatePatients as protected findDuplicatePatients;
        updated as protected updatePatientFields;
    }

    public $patient;

    #[Locked]
    public ?int $registeredPatientId = null;

    #[Locked]
    public int $registrationStep = 1;

    #[Locked]
    public ?int $registrationHouseholdId = null;

    /** @var list<int>|null */
    #[Locked]
    public ?array $duplicatePatientIds = null;

    public function updated(string $property): void
    {
        $this->updatePatientFields($property);

        if (in_array($property, ['first_name', 'last_name', 'birthdate'], true)) {
            $this->duplicatePatientIds = null;
            unset($this->duplicatePatients);
        }
    }

    /** @return Collection<int, PatientInformation> */
    #[Computed]
    public function duplicatePatients(): Collection
    {
        Gate::authorize('queue-register');

        return empty($this->duplicatePatientIds) ? collect() : PatientInformation::query()
            ->whereKey($this->duplicatePatientIds)->orderBy('patient_id')->get();
    }

    public function continueRegistration(bool $confirmDuplicate = false): void
    {
        Gate::authorize('queue-register');
        if ($this->registrationStep >= 4) {
            $this->reviewDetails();

            return;
        }
        if ($this->registrationStep === 1) {
            $this->validate();
            $this->validateAutomaticPatientCategory();
            $previousDuplicateIds = $this->duplicatePatientIds;
            $this->duplicatePatientIds = $this->findDuplicatePatients()->modelKeys();
            unset($this->duplicatePatients);

            if ($this->duplicatePatientIds !== [] && (! $confirmDuplicate || $this->duplicatePatientIds !== $previousDuplicateIds)) {
                $this->dispatch('duplicate-patients-found');

                return;
            }
        } else {
            $this->validateRegistrationHousehold();
            $this->validateRegistrationProfile(false);
        }
        $this->resetValidation();
        $this->registrationStep++;
    }

    public function submitRegistration(): void
    {
        if ($this->showReview) {
            $this->savePatient();
        } else {
            $this->continueRegistration();
        }
    }

    public function goToRegistrationStep(int $step): void
    {
        Gate::authorize('queue-register');
        abort_unless($step >= 1 && $step < $this->registrationStep, 422);
        $this->registrationStep = $step;
        $this->showReview = false;
    }

    public function reviewDetails(): void
    {
        Gate::authorize('queue-register');
        $this->validate();
        $this->validateAutomaticPatientCategory();
        $this->validateRegistrationHousehold();
        $this->validateRegistrationProfile();
        $this->showReview = true;
        $this->registrationStep = 5;
    }

    public function returnToDetails(): void
    {
        Gate::authorize('queue-register');
        $this->showReview = false;
        $this->registrationStep = 4;
    }

    private function validateRegistrationHousehold(): void
    {
        validator($this->only(['householdMode', 'householdId', 'householdRelationship']), [
            'householdMode' => ['required', Rule::in($this->registrationHouseholdId === null ? ['new', 'existing'] : ['existing'])],
            'householdId' => [Rule::requiredIf($this->householdMode === 'existing'), 'nullable', 'integer', 'exists:households,id', ...($this->registrationHouseholdId === null ? [] : [Rule::in([$this->registrationHouseholdId])])],
            'householdRelationship' => ['required', 'string', 'max:255'],
        ], [
            'householdMode.in' => $this->registrationHouseholdId === null ? 'Create or select a household to register this patient.' : 'Use the preselected household when adding a family member.',
            'householdId.in' => 'Use the preselected household when adding a family member.',
            'householdRelationship.required' => 'Enter the patient’s relationship to the household.',
        ])->validate();
        $fields = PatientRegistrationSchema::householdFields();
        $values = $this->householdMode === 'existing' && ! $this->updateHousehold
            ? Household::lockForUpdate()->findOrFail($this->householdId)->only(array_keys($fields))
            : $this->householdData;
        validator(['householdData' => $values], app(PatientRegistration::class)->fieldRules('householdData', $fields, $values, required: true), [],
            collect($fields)->mapWithKeys(fn (array $field, string $key): array => ['householdData.'.$key => $field['label']])->all())->validate();
    }

    public function mount(): void
    {
        $this->registration_date = now('Asia/Manila')->toDateString();
        if (request()->has('household')) {
            Gate::authorize('queue-register');
            $validated = validator(['household' => request()->query('household')], ['household' => ['required', 'integer', 'exists:households,id']])->validate();
            $this->registrationHouseholdId = (int) $validated['household'];
            $this->selectHousehold($this->registrationHouseholdId);
        }
    }

    public function savePatient(): void
    {
        Gate::authorize('queue-register');
        if ($this->registeredPatientId !== null) {
            return;
        }

        $this->validate();
        $this->validateAutomaticPatientCategory();
        $this->validateRegistrationHousehold();
        $this->validateRegistrationProfile();

        try {
            DB::transaction(function (): void {
                $this->validateRegistrationHousehold();
                $this->patient = PatientInformation::create([
                    'first_name' => $this->first_name,
                    'middle_name' => $this->middle_name,
                    'last_name' => $this->last_name,
                    'birthdate' => $this->birthdate,
                    'sex' => $this->sex,
                    'address' => $this->address,
                    'surveillance_residence' => $this->surveillance_residence,
                    'contact_number' => $this->contact_number,
                    'emergency_contact' => $this->emergencyContactDisplayValue(),
                    'emergency_contact_first_name' => $this->emergency_contact_first_name,
                    'emergency_contact_last_name' => $this->emergency_contact_last_name,
                    'emergency_contact_middle_initial' => $this->emergency_contact_middle_initial ?: null,
                    'registration_date' => $this->registration_date,
                    'status' => 'Active',
                ]);
                $this->saveRegistrationProfile($this->patient);
            }, 5);
        } catch (QueryException $exception) {
            report($exception);
            $this->patient = null;
            $this->addError('queue', 'Unable to register this visit. Please try again.');

            return;
        }

        $registeredPatientId = (int) $this->patient->patient_id;
        $this->resetForm();
        $this->registeredPatientId = $registeredPatientId;

        session()->flash('success', 'Patient registered successfully.');
        $this->dispatch('patient-information-saved');
    }

    public function resetForm(): void
    {
        Gate::authorize('queue-register');
        $this->resetValidation();
        $this->resetRegistrationProfile();
        $this->registrationStep = 1;
        $this->duplicatePatientIds = null;
        unset($this->duplicatePatients);
        $this->registeredPatientId = null;
        unset($this->registeredPatient);
        session()->forget('success');
        $this->reset([
            'showReview',
            'first_name',
            'middle_name',
            'last_name',
            'birthdate',
            'age',
            'address',
            'surveillance_residence',
            'contact_number',
            'emergency_contact_first_name',
            'emergency_contact_last_name',
            'emergency_contact_middle_initial',
        ]);

        $this->sex = 'Male';
        $this->registration_date = now('Asia/Manila')->toDateString();
        $this->patient = null;
        if ($this->registrationHouseholdId !== null) {
            $this->selectHousehold($this->registrationHouseholdId);
        }
    }

    #[Computed]
    public function registeredPatient(): ?PatientInformation
    {
        Gate::authorize('queue-register');

        return $this->registeredPatientId === null ? null : PatientInformation::findOrFail($this->registeredPatientId);
    }

    public function render(): View
    {
        return view('livewire.patient-information-form');
    }
}

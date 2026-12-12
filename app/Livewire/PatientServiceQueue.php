<?php

namespace App\Livewire;

use App\Models\ImmunizationDose;
use App\Models\Queue;
use App\Services\PatientServiceForms;
use App\Services\PatientServiceVisits;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class PatientServiceQueue extends Component
{
    use ManagesPrescriptionEntry, WithPagination;

    #[Locked]
    public string $service;

    public string $search = '';

    public bool $showHistory = false;

    #[Locked]
    public ?int $queueId = null;

    #[Locked]
    public ?int $patientId = null;

    #[Locked]
    public bool $readOnly = false;

    /** @var array<string, mixed> */
    #[Locked]
    public array $snapshot = [];

    /** @var array<string, mixed> */
    public array $data = [];

    #[Locked]
    public bool $prescriptionStep = false;

    public function finishPrescription(): void
    {
        Gate::authorize('queue-consult');
        $this->resetErrorBag();
        abort_unless($this->queueId !== null && $this->patientId !== null, 403);
        try {
            $prescription = app(PatientServiceVisits::class)->finishPrescription($this->queueId, $this->patientId, $this->service, $this->prescriptionDecision, $this->medications);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return;
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('queue', 'Unable to save the prescription. Your completed clinical record is preserved. Please try again.');

            return;
        }
        $this->prescriptionStep = false;
        $this->reset('medications');
        session()->flash('success', $prescription ? 'Prescription saved and ready to preview or print.' : 'Visit completed. No prescription created.');
        if ($prescription !== null) {
            session()->flash('saved_prescription_id', $prescription->id);
            $this->redirectRoute('prescriptions.show', ['prescription' => $prescription]);
        } else {
            $this->dispatch('service-prescription-saved');
        }
    }

    public function mount(string $service): void
    {
        Gate::authorize('queue-consult');
        abort_unless(in_array($service, ['Pre-Natal', 'Vaccine'], true), 404);
        $this->service = $service;
        $this->search = (string) request()->query('patient', '');
        if (request()->query('queue') !== null) {
            $this->openVisit((int) request()->query('queue'));
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'showHistory'], true)) {
            $this->resetPage();
        }
    }

    public function openVisit(int $queueId): void
    {
        Gate::authorize('queue-consult');
        if ($this->queueId !== null) {
            $this->addError('queue', 'Close the selected form before opening another visit.');

            return;
        }
        $this->resetErrorBag();
        try {
            $queue = app(PatientServiceVisits::class)->open($queueId, $this->service);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return;
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('queue', 'Unable to open this visit. Refresh and try again.');

            return;
        }
        $recordClass = PatientServiceVisits::recordClass($this->service);
        $record = $recordClass::where('queue_id', $queueId)->where('patient_id', $queue->patient_id)->first();
        $this->queueId = $queueId;
        $this->patientId = $queue->patient_id;
        $this->readOnly = $queue->status === 'Completed';
        $this->prescriptionStep = $this->readOnly && $record?->prescription_decision === null && $record !== null
            && (int) $record->handled_by === (int) auth()->id();
        $this->snapshot = $record?->patient_snapshot ?? PatientServiceVisits::patientSnapshot($queue);
        $this->data = array_replace(PatientServiceForms::emptyData($this->service), $record?->form_data ?? []);
        if ($record === null && ! $this->readOnly) {
            $previous = $recordClass::where('patient_id', $queue->patient_id)->latest('id')->first();
            if ($previous !== null) {
                $carryForward = $this->service === 'Vaccine' ? array_keys($this->data) : array_merge(
                    array_keys(PatientServiceForms::sections($this->service)['General information']),
                    array_keys(PatientServiceForms::sections($this->service)['Past medical history']),
                    array_keys(PatientServiceForms::sections($this->service)['Tetanus containing vaccine']),
                    array_keys(PatientServiceForms::sections($this->service)['Obstetric history']), ['pregnancies'],
                );
                $this->data = array_replace($this->data, array_intersect_key($previous->form_data, array_flip($carryForward)));
            }
            if ($this->service === 'Vaccine') {
                $this->data['immunizations'] = [];
                $this->data['first_visit_date'] = $this->data['first_visit_date'] ?: $queue->queue_date->toDateString();
            }
        }
        $familyNumberField = $this->service === 'Pre-Natal' ? 'fn' : 'family_number';
        $this->data[$familyNumberField] = $queue->patient->household?->family_number ?? '';
    }

    public function closeVisit(): void
    {
        Gate::authorize('queue-consult');
        $this->reset('queueId', 'patientId', 'readOnly', 'snapshot', 'data', 'prescriptionStep', 'prescriptionDecision', 'medications');
        $this->resetErrorBag();
    }

    public function addRow(string $section): void
    {
        Gate::authorize('queue-consult');
        $definition = PatientServiceForms::repeatingSections($this->service)[$section] ?? null;
        abort_if($definition === null || $this->readOnly || $this->queueId === null, 403);
        if (count($this->data[$section] ?? []) >= 100) {
            $this->addError('data.'.$section, 'A maximum of 100 entries can be recorded per visit.');

            return;
        }
        $this->data[$section][] = array_fill_keys(array_keys($definition['fields']), '');
    }

    public function removeRow(string $section, int $index): void
    {
        Gate::authorize('queue-consult');
        abort_unless(array_key_exists($section, PatientServiceForms::repeatingSections($this->service)) && ! $this->readOnly && $this->queueId !== null, 403);
        unset($this->data[$section][$index]);
        $this->data[$section] = array_values($this->data[$section]);
        $this->resetErrorBag('data.'.$section);
    }

    public function saveVisit(): void
    {
        Gate::authorize('queue-consult');
        $this->resetErrorBag();
        if ($this->queueId === null || $this->patientId === null) {
            $this->addError('queue', 'Open a called visit before saving.');

            return;
        }
        try {
            $record = app(PatientServiceVisits::class)->save($this->queueId, $this->patientId, $this->service, $this->data);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            return;
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('queue', 'Unable to save this visit. No changes were saved. Please try again.');

            return;
        }
        $familyNumberField = $this->service === 'Pre-Natal' ? 'fn' : 'family_number';
        $this->data[$familyNumberField] = $record->form_data[$familyNumberField];
        $this->readOnly = true;
        $this->prescriptionStep = true;
        session()->flash('success', $this->service.' record saved and queue visit completed. Review the prescription decision.');
        $this->dispatch('service-visit-saved');
    }

    public function render(): View
    {
        Gate::authorize('queue-consult');
        abort_unless(in_array($this->service, ['Pre-Natal', 'Vaccine'], true), 404);
        Validator::make(['search' => $this->search], ['search' => ['string', 'max:255']])->validate();
        $search = trim($this->search);
        $queues = Queue::with(['patient', 'vitalSign'])->where('service', $this->service)
            ->where(function (Builder $query): void {
                $query->whereIn('status', Queue::TERMINAL_STATUSES)
                    ->orWhere(fn (Builder $query): Builder => $query->whereIn('status', ['Ready for Consultation', 'In Consultation'])
                        ->whereHas('vitalSign', fn (Builder $query): Builder => $query->whereColumn('vital_signs.patient_id', 'queues.patient_id')));
            })
            ->when(! $this->showHistory, fn (Builder $query): Builder => $query
                ->whereDate('queue_date', now('Asia/Manila')->toDateString())
                ->whereNotIn('status', Queue::TERMINAL_STATUSES))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('patient_id', $search)->orWhereHas('patient', function (Builder $query) use ($search): void {
                        foreach (preg_split('/\s+/', $search) as $term) {
                            $query->where(fn (Builder $query): Builder => $query->where('first_name', 'like', '%'.$term.'%')
                                ->orWhere('middle_name', 'like', '%'.$term.'%')->orWhere('last_name', 'like', '%'.$term.'%'));
                        }
                    });
                });
            })->orderByDesc('queue_date')->orderBy('queue_number')->paginate(10);

        $selectedQueue = $this->queueId === null ? null : Queue::where('service', $this->service)->where('patient_id', $this->patientId)->findOrFail($this->queueId);
        $recordClass = PatientServiceVisits::recordClass($this->service);
        $selectedRecord = $selectedQueue === null ? null : $recordClass::with('digitalPrescription.medications')->where('queue_id', $this->queueId)->where('patient_id', $this->patientId)->first();
        $previousRecords = $this->patientId === null ? collect() : $recordClass::with(['clinician', 'digitalPrescription.medications'])->where('patient_id', $this->patientId)
            ->where('queue_id', '!=', $this->queueId)->latest('visit_date')->latest('id')->limit(20)->get();
        $previousDoses = $this->patientId === null || $this->service !== 'Vaccine' ? collect() : ImmunizationDose::where('patient_id', $this->patientId)
            ->latest('administered_at')->latest('id')->get();

        return view('livewire.patient-service-queue', [
            'selectedRecord' => $selectedRecord,
            'queues' => $queues, 'selectedQueue' => $selectedQueue, 'previousRecords' => $previousRecords, 'previousDoses' => $previousDoses,
            'sections' => PatientServiceForms::sections($this->service), 'repeatingSections' => PatientServiceForms::repeatingSections($this->service),
        ])->title($this->service === 'Vaccine' ? 'Vaccine Consultation' : 'Pre-Natal Consultation');
    }
}

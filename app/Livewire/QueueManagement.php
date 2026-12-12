<?php

namespace App\Livewire;

use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Services\PatientCard;
use App\Services\QueueWorkflow;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Queue Management')]
class QueueManagement extends Component
{
    use WithPagination;

    public string $search = '';

    public string $patientSearch = '';

    public string $status = '';

    public string $service = '';

    public string $selectedService = Queue::CONSULTATION_SERVICE;

    public string $queueDate = '';

    #[Locked]
    public ?int $selectedPatientId = null;

    #[Locked]
    public string $scanState = 'Ready to Scan';

    #[Locked]
    public ?int $scanPatientId = null;

    #[Locked]
    public ?int $scanQueueId = null;

    public function scanQr(string $payload): void
    {
        Gate::authorize('queue-register');
        $this->resetErrorBag();
        $this->reset('scanPatientId', 'scanQueueId', 'selectedPatientId', 'patientSearch');
        unset($this->selectedPatient, $this->scanPatient, $this->scanQueue);

        try {
            $patient = app(PatientCard::class)->resolveQrPatient($payload);
            if ($patient->status !== 'Active') {
                throw ValidationException::withMessages(['selectedPatientId' => 'Only active registered patients can be assigned to the queue.']);
            }
        } catch (ValidationException $exception) {
            $this->scanState = isset($exception->errors()['qr']) ? 'Invalid QR Code' : 'Patient Ineligible';
            $this->setErrorBag($exception->validator->errors());

            return;
        }

        $this->selectPatient($patient->patient_id);
        $this->scanPatientId = $patient->patient_id;
        $this->scanState = 'Patient Identified';
        $this->selectedService = '';
        $this->redirect(URL::temporarySignedRoute('queues.index', now()->addMinutes(5), [
            'patient' => $patient->patient_id,
            'source' => 'qr',
            'staff' => auth()->id(),
        ]).'#queue-patient-assignment', navigate: true);
    }

    #[Computed]
    public function scanPatient(): ?PatientInformation
    {
        Gate::authorize('queue-register');

        return $this->scanPatientId === null ? null : PatientInformation::with('household')->find($this->scanPatientId);
    }

    #[Computed]
    public function scanQueue(): ?Queue
    {
        Gate::authorize('queue-register');

        return $this->scanQueueId === null ? null : Queue::find($this->scanQueueId);
    }

    private function assignmentFailed(bool $findExisting = true): void
    {
        if ($this->scanPatientId !== $this->selectedPatientId || $this->scanPatientId === null) {
            return;
        }

        $this->scanState = 'Assignment Failed';
        if (! $findExisting) {
            return;
        }

        $existing = Queue::where('patient_id', $this->scanPatientId)
            ->whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->whereNotIn('status', Queue::TERMINAL_STATUSES)->first();
        $this->scanQueueId = $existing?->queue_id;
        $this->scanState = $existing ? 'Patient Already Queued' : 'Assignment Failed';
        unset($this->scanQueue);
    }

    public function mount(): void
    {
        Gate::authorize('queue-view');
        $this->queueDate = now('Asia/Manila')->toDateString();
        $this->patientSearch = (string) request()->query('patient', '');
        $requestedStatus = request()->query('status', '');
        $this->status = in_array($requestedStatus, Queue::STATUSES, true) ? $requestedStatus : '';

        if (request()->query('source') === 'qr') {
            Gate::authorize('queue-register');
            abort_unless(request()->hasValidSignature() && (string) request()->query('staff') === (string) auth()->id(), 403);
            $patient = PatientInformation::findOrFail(request()->query('patient'));
            abort_unless($patient->status === 'Active', 422, 'Only active registered patients can be assigned to the queue.');
            $this->selectPatient($patient->patient_id);
            $this->scanPatientId = $patient->patient_id;
            $this->selectedService = '';
            $existing = $this->selectedActiveQueue;
            $this->scanQueueId = $existing?->queue_id;
            $this->scanState = $existing ? 'Patient Already Queued' : 'Patient Identified';
            if ($existing !== null) {
                $this->addError('queue', 'This patient already has an active queue entry today.');
            }

            return;
        }

        if (ctype_digit($this->patientSearch) && Gate::allows('queue-register')) {
            $this->selectPatient((int) $this->patientSearch);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'service', 'queueDate'], true)) {
            $this->resetPage();
            $this->resetErrorBag($property);
        }
    }

    public function selectPatient(int $patientId): void
    {
        Gate::authorize('queue-register');
        PatientInformation::findOrFail($patientId);
        $this->reset('scanPatientId', 'scanQueueId', 'scanState');
        unset($this->scanPatient, $this->scanQueue);
        $this->selectedPatientId = $patientId;
        $this->reset('patientSearch');
        $this->resetErrorBag();
        unset($this->selectedPatient, $this->patientResults, $this->selectedActiveQueue);
    }

    public function clearPatient(): void
    {
        Gate::authorize('queue-register');
        $this->reset('selectedPatientId', 'patientSearch', 'scanPatientId', 'scanQueueId', 'scanState');
        unset($this->scanPatient, $this->scanQueue);
        $this->resetErrorBag();
        unset($this->selectedPatient, $this->patientResults, $this->selectedActiveQueue);
    }

    public function addPatient(): void
    {
        Gate::authorize('queue-register');
        $this->resetErrorBag();

        try {
            $workflow = app(QueueWorkflow::class);
            $this->validate($workflow->assignmentRules(), $workflow->assignmentMessages());
            $queue = $workflow->addPatient($this->selectedPatientId, $this->selectedService);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
            $this->assignmentFailed();

            return;
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('queue', 'Unable to add this patient to the queue. Please try again.');
            $this->assignmentFailed(false);

            return;
        }

        $this->queueDate = $queue->queue_date->toDateString();
        $selectedService = $this->selectedService;
        if ($this->scanPatientId === $this->selectedPatientId) {
            $this->scanQueueId = $queue->queue_id;
            $this->scanState = 'Successfully Assigned';
            unset($this->scanQueue);
        }
        $this->reset('selectedPatientId', 'patientSearch', 'search', 'status', 'service', 'selectedService');
        $this->selectedService = $selectedService;
        $this->resetPage();
        unset($this->queues, $this->patientResults, $this->selectedPatient, $this->selectedActiveQueue, $this->assignedNumbers, $this->nextQueueNumber);
        session()->flash('success', "Patient added successfully. Assigned queue number: {$queue->formattedQueueNumber()}. Service: ".Queue::serviceLabel($queue->service).'.');
        $this->dispatch('patient-added-to-queue', queueNumber: $queue->formattedQueueNumber(), service: Queue::serviceLabel($queue->service));
    }

    #[Computed]
    public function selectedPatient(): ?PatientInformation
    {
        return $this->selectedPatientId === null ? null : PatientInformation::find($this->selectedPatientId);
    }

    #[Computed]
    public function selectedActiveQueue(): ?Queue
    {
        Gate::authorize('queue-register');

        return $this->selectedPatientId === null ? null : Queue::where('patient_id', $this->selectedPatientId)
            ->whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->whereNotIn('status', Queue::TERMINAL_STATUSES)->first();
    }

    #[Computed]
    public function nextQueueNumber(): string
    {
        Gate::authorize('queue-view');
        $lastNumber = DB::table('queue_days')->where('queue_date', now('Asia/Manila')->toDateString())->value('last_number');

        return str_pad((string) (max((int) $lastNumber, (int) $this->assignedNumbers->max('queue_number')) + 1), 3, '0', STR_PAD_LEFT);
    }

    #[Computed]
    public function assignedNumbers(): Collection
    {
        Gate::authorize('queue-view');

        return Queue::whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->orderBy('queue_number')->get(['queue_id', 'queue_number', 'service', 'status']);
    }

    public function changeStatus(int $queueId, string $expectedStatus, string $nextStatus): void
    {
        $this->resetErrorBag();
        Gate::authorize('queue-transition', $nextStatus);

        try {
            $queue = app(QueueWorkflow::class)->transition($queueId, $expectedStatus, $nextStatus);
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('queue', 'Unable to update this visit. Refresh the queue and try again.');

            return;
        }

        unset($this->queues);
        session()->flash('success', "Queue #{$queue->formattedQueueNumber()}: {$queue->statusLabel()}.");

        if ($nextStatus === 'Called') {
            $this->dispatch('queue-patient-called', queueNumber: $queue->formattedQueueNumber(), service: Queue::serviceLabel($queue->service));
        }

        if ($nextStatus === 'Vital Signs') {
            $this->redirect(route('queues.vital-signs', ['patient_id' => $queue->patient_id, 'queue_id' => $queueId]), navigate: true);
        } elseif ($nextStatus === 'In Consultation') {
            $this->redirect($queue->service === Queue::CONSULTATION_SERVICE
                ? route('queues.consultation', ['patient_id' => $queue->patient_id, 'queue_id' => $queueId])
                : route($queue->service === 'Pre-Natal' ? 'pre-natal.index' : 'vaccine.index', ['queue' => $queueId]), navigate: true);
        }
    }

    #[Computed]
    public function patientResults(): Collection
    {
        Gate::authorize('queue-view');
        $search = trim($this->patientSearch);

        if ($search === '') {
            return collect();
        }

        return PatientInformation::query()->with('household:id,family_number')->where(function (Builder $query) use ($search): void {
            $this->searchPatients($query, $search);
        })->orderBy('last_name')->limit(8)->get();
    }

    #[Computed]
    public function familyResults(): Collection
    {
        Gate::authorize('queue-view');
        $search = trim($this->patientSearch);

        if ($search === '') {
            return collect();
        }

        return Household::query()
            ->where('family_number', 'like', '%'.$search.'%')
            ->has('members')
            ->with(['members' => function ($query): void {
                $query->select([
                    'patient_id',
                    'household_id',
                    'first_name',
                    'middle_name',
                    'last_name',
                    'birthdate',
                    'sex',
                    'contact_number',
                    'household_relationship',
                ])->orderBy('last_name')->orderBy('first_name')->orderBy('patient_id');
            }])
            ->orderByRaw('CASE WHEN family_number = ? THEN 0 ELSE 1 END', [$search])
            ->orderBy('family_number')
            ->limit(8)
            ->get();
    }

    #[Computed]
    public function queues(): LengthAwarePaginator
    {
        Gate::authorize('queue-view');
        $validator = Validator::make(['queueDate' => $this->queueDate, 'status' => $this->status, 'service' => $this->service, 'search' => $this->search], [
            'queueDate' => ['required', 'date_format:Y-m-d'],
            'status' => ['nullable', 'in:'.implode(',', Queue::STATUSES)],
            'search' => ['string', 'max:255'],
            'service' => ['nullable', Rule::in(Queue::SERVICES)],
        ]);
        if ($validator->fails()) {
            $this->setErrorBag($validator->errors());

            return Queue::query()->whereRaw('1 = 0')->paginate(10);
        }
        $search = trim($this->search);

        return Queue::query()->with(['patient', 'medicalRecord', 'vitalSign'])
            ->whereDate('queue_date', $this->queueDate)
            ->when($this->service !== '', fn (Builder $query): Builder => $query->where('service', $this->service))
            ->when($this->status !== '', fn (Builder $query): Builder => $query->where('status', $this->status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('queue_number', 'like', "%{$search}%")
                        ->when(ctype_digit($search), fn (Builder $query): Builder => $query->orWhere('queue_number', ltrim($search, '0') ?: '0'))
                        ->orWhere('patient_id', 'like', "%{$search}%")
                        ->orWhereHas('patient', function (Builder $query) use ($search): void {
                            $this->searchPatients($query, $search);
                        });
                });
            })->orderBy('queue_number')->paginate(10);
    }

    private function searchPatients(Builder $query, string $search): void
    {
        foreach (preg_split('/\\s+/', trim($search)) as $term) {
            $query->where(function (Builder $query) use ($term): void {
                $query->where('patient_id', 'like', "%{$term}%")
                    ->orWhere('first_name', 'like', "%{$term}%")
                    ->orWhere('middle_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%");
            });
        }
    }

    public function render(): View
    {
        return view('livewire.queue-management');
    }
}

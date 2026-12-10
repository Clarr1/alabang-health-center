<?php

namespace App\Livewire;

use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\VitalSign;
use App\Services\IndividualTreatmentRecord;
use App\Services\QueueWorkflow;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Vital Signs')]
class VitalSignsForm extends Component
{
    use VitalSignFields;

    #[Locked]
    public ?int $queueId = null;

    public $patient;

    #[Locked]
    public $patient_id;

    public $patientSearch = '';

    public function mount(?int $patient_id = null, ?int $queue_id = null): void
    {
        Gate::authorize('queue-vitals');
        if ($patient_id !== null) {
            $this->selectPatient($patient_id);
        }

        $this->recorded_at = now('Asia/Manila')->toDateString();

        if ($queue_id !== null) {
            Gate::authorize('queue-vitals');
            $queue = Queue::findOrFail($queue_id);
            abort_unless((int) $queue->patient_id === (int) $this->patient_id, 404);
            abort_unless($queue->status === 'Vital Signs' && $queue->queue_date->toDateString() === now('Asia/Manila')->toDateString(), 409);
            $this->queueId = $queue_id;
        }
    }

    public function rules(): array
    {
        return [
            'patient_id' => ['required', 'integer', 'exists:patient_information,patient_id'],
            ...$this->vitalSignRules(),
        ];
    }

    public function selectPatient(int $patientId): void
    {
        Gate::authorize('queue-vitals');
        if ($this->queueId !== null) {
            $queue = Queue::findOrFail($this->queueId);
            abort_unless((int) $queue->patient_id === $patientId, 403);
        }

        $this->patient = PatientInformation::with('household')->findOrFail($patientId);
        $this->patient_id = $this->patient->patient_id;
        $this->patientSearch = '';
    }

    public function getCurrentQueueProperty(): ?Queue
    {
        Gate::authorize('queue-vitals');

        return $this->queueId === null ? null : Queue::where('patient_id', $this->patient_id)->find($this->queueId);
    }

    public function getVitalSignsQueueProperty(): Collection
    {
        Gate::authorize('queue-vitals');

        return Queue::with('patient')->whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->whereDoesntHave('vitalSign')
            ->where(function (Builder $query): void {
                $query->whereIn('status', ['Waiting', 'Called', 'Vital Signs'])
                    ->orWhere(fn (Builder $query): Builder => $query->whereIn('service', ['Pre-Natal', 'Vaccine'])
                        ->whereIn('status', ['Ready for Consultation', 'In Consultation'])
                        ->whereDoesntHave('prenatalRecord')->whereDoesntHave('vaccineRecord')->whereDoesntHave('medicalRecord'));
            })->orderBy('queue_number')->get();
    }

    public function selectQueue(int $queueId, string $expectedStatus): void
    {
        Gate::authorize('queue-vitals');
        $queue = DB::transaction(function () use ($queueId, $expectedStatus): Queue {
            $queue = Queue::query()->lockForUpdate()->findOrFail($queueId);
            if ($queue->queue_date->toDateString() !== now('Asia/Manila')->toDateString()
                || $queue->vitalSign()->exists()
                || $queue->status !== $expectedStatus
                || (! in_array($queue->status, ['Waiting', 'Called', 'Vital Signs'], true) && ! $queue->needsVitalSignsRecovery())) {
                throw ValidationException::withMessages(['queue' => 'This queue entry has changed. Check the current queue and select the patient again.']);
            }
            $workflow = app(QueueWorkflow::class);
            if ($queue->needsVitalSignsRecovery()) {
                $queue = $workflow->transition($queueId, $queue->status, 'Vital Signs');
            }
            if ($queue->status === 'Waiting') {
                $queue = $workflow->transition($queueId, 'Waiting', 'Called');
            }
            if ($queue->status === 'Called') {
                $queue = $workflow->transition($queueId, 'Called', 'Vital Signs');
            }

            return $queue;
        }, 5);
        $this->resetForm();
        $this->queueId = $queue->queue_id;
        $this->selectPatient($queue->patient_id);
        $this->dispatch('vital-signs-patient-selected');
    }

    public function selectSearchPatient(int $patientId): void
    {
        Gate::authorize('queue-vitals');
        $queue = Queue::where('patient_id', $patientId)
            ->whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->whereNotIn('status', Queue::TERMINAL_STATUSES)->first();

        if ($queue !== null) {
            $this->selectQueue($queue->queue_id, $queue->status);

            return;
        }

        $this->selectPatient($patientId);
    }

    public function getPatientResultsProperty(): Collection
    {
        Gate::authorize('queue-vitals');
        $search = trim($this->patientSearch);

        if ($search === '' || (mb_strlen($search) < 2 && ! ctype_digit($search))) {
            return collect();
        }

        return PatientInformation::query()
            ->with('household')
            ->where(function (Builder $query) use ($search): void {
                $query->where('patient_id', 'like', "%{$search}%")
                    ->orWhereHas('household', fn (Builder $household): Builder => $household->where('family_number', 'like', "%{$search}%"))
                    ->orWhere(function (Builder $query) use ($search): void {
                        foreach (preg_split('/[\s,]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $namePart) {
                            $query->where(function (Builder $query) use ($namePart): void {
                                $query->where('first_name', 'like', "%{$namePart}%")
                                    ->orWhere('middle_name', 'like', "%{$namePart}%")
                                    ->orWhere('last_name', 'like', "%{$namePart}%");
                            });
                        }
                    });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(8)
            ->get();
    }

    public function saveVitalSigns(): void
    {
        Gate::authorize('queue-vitals');
        $this->calculateBmi();
        $this->validate();
        $activeQueue = Queue::where('patient_id', $this->patient_id)
            ->whereDate('queue_date', now('Asia/Manila')->toDateString())
            ->whereNotIn('status', Queue::TERMINAL_STATUSES)->first();

        if ($this->queueId === null && $activeQueue !== null) {
            $this->queueId = $activeQueue->queue_id;
        }
        if (! $this->patient || (int) $this->patient->patient_id !== (int) $this->patient_id) {
            $this->addError('patient_id', 'Select the patient for this vital signs record.');

            return;
        }

        $save = fn (?Queue $queue = null): VitalSign => VitalSign::create([
            'queue_id' => $queue?->queue_id,
            'patient_id' => $this->patient_id,
            'recorded_by' => Auth::id(),
            ...$this->vitalSignValues(),
            'recorded_at' => now(),
        ]);

        try {
            if ($this->queueId !== null) {
                app(QueueWorkflow::class)->saveVitalSigns(
                    $this->queueId,
                    (int) $this->patient_id,
                    $save,
                );
            } else {
                DB::transaction(function () use ($save): void {
                    $record = $save();
                    IndividualTreatmentRecord::audit((int) $record->patient_id, null, 'vital-signs-recorded', $record->toArray());
                });
            }
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('queue', 'Unable to save this visit. Check the current queue status and try again.');

            return;
        }

        session()->flash('success', $this->queueId !== null ? 'Vital signs saved successfully. The visit is now waiting for its assigned service.' : 'Vital signs saved successfully.');
        $this->resetForm();
        $this->dispatch('vital-signs-saved');
    }

    public function render(): View
    {
        Gate::authorize('queue-vitals');

        return view('livewire.vital-signs-form');
    }

    public function resetForm(): void
    {
        Gate::authorize('queue-vitals');
        $this->reset([
            'queueId', 'patient_id', 'patient', 'blood_pressure', 'temperature',
            'pulse_rate', 'respiratory_rate', 'height', 'weight', 'bmi', 'patientSearch',
            'oxygen_saturation', 'waistline', 'nutritional_status', 'nutrition_assessment_method',
        ]);
        $this->resetErrorBag();
        $this->recorded_at = now('Asia/Manila')->toDateString();
    }
}

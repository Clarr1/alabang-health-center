<?php

namespace App\Livewire;

use App\Models\PatientInformation;
use App\Services\PatientCard;
use App\Services\PatientRecordsExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Layout('layouts.app')]
#[Title('Patient Records')]
class PatientTable extends Component
{
    use WithPagination;

    public $search = '';

    public string $recordStatus = '';

    public string $sex = '';

    public string $lastVisit = '';

    public $selectedPatientId = null;

    public $showPatientModal = false;

    #[Locked]
    public ?int $cardPatientId = null;

    public bool $showCardModal = false;

    public function scanQr(string $payload): bool
    {
        Gate::authorize('patient-records-view');
        $this->resetErrorBag('qr');

        try {
            $patient = app(PatientCard::class)->resolveQrPatient($payload);
        } catch (ValidationException $exception) {
            $this->addError('qr', $exception->errors()['qr'][0]);

            return false;
        }

        $this->viewPatient($patient->patient_id);

        return true;
    }

    public function generateIdCard(int $patientId): void
    {
        Gate::authorize('patient-records-view');
        abort_unless(auth()->check(), 403);
        PatientInformation::findOrFail($patientId);
        $this->cardPatientId = $patientId;
        $this->showCardModal = true;
    }

    public function closeCardModal(): void
    {
        Gate::authorize('patient-records-view');
        $this->reset('cardPatientId', 'showCardModal');
    }

    public function updated(string $property): void
    {
        Gate::authorize('patient-records-view');
        if (in_array($property, ['search', 'recordStatus', 'sex', 'lastVisit'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        Gate::authorize('patient-records-view');
        $this->reset('search', 'recordStatus', 'sex', 'lastVisit');
        $this->resetPage();
    }

    #[On('patient-information-saved')]
    public function refreshPatients(): void
    {
        Gate::authorize('patient-records-view');
        $this->resetPage();
        unset($this->patients, $this->recordStatuses, $this->activePatientCount);
    }

    /** @return Collection<int, string> */
    #[Computed]
    public function recordStatuses(): Collection
    {
        Gate::authorize('patient-records-view');

        return PatientInformation::query()->whereNotNull('status')->where('status', '!=', '')
            ->distinct()->orderBy('status')->pluck('status');
    }

    #[Computed]
    public function activePatientCount(): int
    {
        Gate::authorize('patient-records-view');

        return PatientInformation::where('status', 'Active')->count();
    }

    #[Computed]
    public function patients(): LengthAwarePaginator
    {
        return $this->patientQuery()->paginate(10);
    }

    public function exportToExcel(): ?StreamedResponse
    {
        Gate::authorize('patient-records-view');
        $this->resetErrorBag('export');

        try {
            $query = $this->patientQuery();
            if (! (clone $query)->exists()) {
                $this->addError('export', 'No patient records match the current search and filters.');

                return null;
            }

            $file = app(PatientRecordsExport::class)->generate($query);
        } catch (\Throwable) {
            $this->addError('export', 'The patient export could not be generated. Please try again.');

            return null;
        }

        return response()->streamDownload(function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, 'Alabang_Health_Center_Patient_Records_'.now('Asia/Manila')->toDateString().'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    protected function patientQuery(): Builder
    {
        Gate::authorize('patient-records-view');
        $search = trim($this->search);
        $visits = PatientInformation::query()
            ->withMax('vitalSigns as last_vital_at', 'recorded_at')
            ->withMax('medicalRecords as last_consultation_at', 'consultation_date');
        $lastVisitExpression = 'CASE WHEN last_vital_at IS NULL THEN last_consultation_at
            WHEN last_consultation_at IS NULL THEN last_vital_at
            WHEN last_vital_at >= last_consultation_at THEN last_vital_at ELSE last_consultation_at END';
        $visitCutoff = match ($this->lastVisit) {
            'today' => now('Asia/Manila')->startOfDay(),
            'week' => now('Asia/Manila')->startOfDay()->subDays(6),
            'month' => now('Asia/Manila')->startOfDay()->subDays(29),
            default => null,
        };

        return PatientInformation::query()
            ->fromSub($visits, 'patient_information')
            ->with('household:id,family_number,label')
            ->select('patient_information.*')
            ->selectRaw("{$lastVisitExpression} AS last_visit_at")
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('patient_id', 'like', "%{$search}%")
                        ->orWhere('contact_number', 'like', "%{$search}%")
                        ->orWhere(function (Builder $query) use ($search): void {
                            foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $namePart) {
                                $query->where(function (Builder $query) use ($namePart): void {
                                    $query->where('first_name', 'like', "%{$namePart}%")
                                        ->orWhere('middle_name', 'like', "%{$namePart}%")
                                        ->orWhere('last_name', 'like', "%{$namePart}%");
                                });
                            }
                        });
                });
            })
            ->when($this->recordStatus !== '', fn (Builder $query): Builder => $query->where('status', $this->recordStatus))
            ->when($this->sex !== '', fn (Builder $query): Builder => $query->where('sex', $this->sex))
            ->when($visitCutoff !== null, fn (Builder $query): Builder => $query
                ->whereRaw("{$lastVisitExpression} >= ?", [$visitCutoff->toDateString()])
                ->whereRaw("{$lastVisitExpression} < ?", [now('Asia/Manila')->addDay()->startOfDay()->toDateString()]))
            ->when($this->lastVisit === 'never', fn (Builder $query): Builder => $query->whereRaw("{$lastVisitExpression} IS NULL"))
            ->orderByDesc('created_at')
            ->orderByDesc('patient_id');
    }

    public function viewPatient(int $patientId): void
    {
        Gate::authorize('patient-records-view');
        if (! PatientInformation::whereKey($patientId)->exists()) {
            return;
        }

        $this->selectedPatientId = $patientId;
        unset($this->selectedPatient);
        $this->showPatientModal = true;
    }

    public function closePatientModal(): void
    {
        Gate::authorize('patient-records-view');
        $this->selectedPatientId = null;
        $this->showPatientModal = false;
        unset($this->selectedPatient);
    }

    #[Computed]
    public function selectedPatient(): ?PatientInformation
    {
        Gate::authorize('patient-records-view');
        if (! $this->selectedPatientId) {
            return null;
        }

        return PatientInformation::with(Gate::allows('medical-records-view') ? [
            'vitalSigns.recordedBy', 'medicalRecords.handledBy', 'medicalRecords.vitalSign',
        ] : [])->find($this->selectedPatientId);
    }

    public function render()
    {
        Gate::authorize('patient-records-view');

        return view('livewire.patient-table');
    }
}

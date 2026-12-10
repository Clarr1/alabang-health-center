<?php

namespace App\Livewire;

use App\Models\PatientInformation;
use App\Models\Queue;
use App\Services\MedicalRecordsExport;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Layout('layouts.app')]
#[Title('Medical Records')]
class MedicalRecordsTable extends Component
{
    use WithPagination;

    /** @var array<string, string> */
    private const RECORD_DATES = [
        'medicalRecords' => 'consultation_date',
        'prenatalRecords' => 'visit_date',
        'vaccineRecords' => 'visit_date',
    ];

    /** @var array<string, string> */
    private const RECORD_SERVICES = [
        'medicalRecords' => Queue::CONSULTATION_SERVICE,
        'prenatalRecords' => 'Pre-Natal',
        'vaccineRecords' => 'Vaccine',
    ];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $service = '';

    #[Url(except: '')]
    public string $fromDate = '';

    #[Url(except: '')]
    public string $toDate = '';

    public function mount(?int $patient_id = null): void
    {
        Gate::authorize('medical-records-view');
        if ($patient_id !== null) {
            PatientInformation::findOrFail($patient_id);
            $this->search = (string) $patient_id;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'service', 'fromDate', 'toDate'], true)) {
            $this->resetPage();
            $this->resetValidation();
            unset($this->patients, $this->medicalRecords);
        }
    }

    public function clearFilters(): void
    {
        Gate::authorize('medical-records-view');
        $this->reset('search', 'service', 'fromDate', 'toDate');
        $this->resetPage();
        $this->resetValidation();
        unset($this->patients, $this->medicalRecords);
    }

    public function exportToExcel(): ?StreamedResponse
    {
        Gate::authorize('medical-records-view');
        $this->resetErrorBag('export');

        try {
            $file = app(MedicalRecordsExport::class)->generate();
        } catch (ValidationException $exception) {
            $this->addError('export', $exception->errors()['export'][0]);

            return null;
        } catch (\Throwable) {
            $this->addError('export', 'The medical records export could not be generated. Please try again.');

            return null;
        }

        return response()->streamDownload(function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, 'Alabang_Health_Center_Medical_Records_'.now('Asia/Manila')->toDateString().'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Computed]
    public function patients(): LengthAwarePaginator
    {
        Gate::authorize('medical-records-view');
        $toDateRules = ['nullable', 'date_format:Y-m-d'];
        if ($this->fromDate !== '') {
            $toDateRules[] = 'after_or_equal:fromDate';
        }

        $validator = Validator::make([
            'search' => $this->search, 'service' => $this->service, 'fromDate' => $this->fromDate, 'toDate' => $this->toDate,
        ], [
            'search' => ['string', 'max:255'],
            'service' => ['nullable', Rule::in(Queue::SERVICES)],
            'fromDate' => ['nullable', 'date_format:Y-m-d'],
            'toDate' => $toDateRules,
        ], [], ['fromDate' => 'from date', 'toDate' => 'to date']);

        if ($validator->fails()) {
            $this->setErrorBag($validator->errors());

            return PatientInformation::query()->whereRaw('1 = 0')->paginate(10);
        }

        $search = trim($this->search);

        $patients = PatientInformation::query();
        foreach (self::RECORD_DATES as $relationship => $dateColumn) {
            $filter = function (Builder $query) use ($relationship): void {
                $this->applyRecordFilters($query, $relationship);
            };
            $patients->withCount([$relationship => $filter])->withMax([$relationship => $filter], $dateColumn);
        }

        return $patients
            ->when($search !== '', function (Builder $query) use ($search): void {
                if (ctype_digit($search)) {
                    $query->whereKey($search);

                    return;
                }

                $query->where(function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        foreach (preg_split('/\\s+/', $search) as $term) {
                            $query->where(function (Builder $query) use ($term): void {
                                $query->where('first_name', 'like', "%{$term}%")
                                    ->orWhere('middle_name', 'like', "%{$term}%")
                                    ->orWhere('last_name', 'like', "%{$term}%");
                            });
                        }
                    })->orWhereHas('household', fn (Builder $query): Builder => $query->where('family_number', 'like', "%{$search}%"));
                });
            })
            ->where(function (Builder $query): void {
                foreach (self::RECORD_DATES as $relationship => $dateColumn) {
                    $query->orWhereHas($relationship, function (Builder $query) use ($relationship): void {
                        $this->applyRecordFilters($query, $relationship);
                    });
                }
            })
            ->orderByRaw("CASE
                WHEN COALESCE(medical_records_max_consultation_date, '') >= COALESCE(prenatal_records_max_visit_date, '')
                    AND COALESCE(medical_records_max_consultation_date, '') >= COALESCE(vaccine_records_max_visit_date, '')
                    THEN medical_records_max_consultation_date
                WHEN COALESCE(prenatal_records_max_visit_date, '') >= COALESCE(vaccine_records_max_visit_date, '')
                    THEN prenatal_records_max_visit_date
                ELSE vaccine_records_max_visit_date END DESC")
            ->orderByDesc('patient_id')
            ->paginate(10);
    }

    #[Computed]
    public function medicalRecords(): LengthAwarePaginator
    {
        return $this->patients();
    }

    private function applyRecordFilters(Builder $query, string $relationship): void
    {
        $dateColumn = self::RECORD_DATES[$relationship];
        $query
            ->when($this->service !== '' && $this->service !== self::RECORD_SERVICES[$relationship], fn (Builder $query): Builder => $query->whereRaw('1 = 0'))
            ->when($this->fromDate !== '', fn (Builder $query): Builder => $query->whereDate($dateColumn, '>=', $this->fromDate))
            ->when($this->toDate !== '', fn (Builder $query): Builder => $query->whereDate($dateColumn, '<=', $this->toDate));
    }

    public function render(): View
    {
        Gate::authorize('medical-records-view');

        return view('livewire.medical-records-table', ['patients' => $this->patients]);
    }
}

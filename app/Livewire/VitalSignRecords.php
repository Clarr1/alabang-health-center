<?php

namespace App\Livewire;

use App\Models\VitalSign;
use App\Services\PatientCategories;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Vital Signs Records')]
class VitalSignRecords extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $bmiCategory = '';

    #[Url]
    public int $perPage = 15;

    #[Locked]
    public ?int $selectedRecordId = null;

    public function mount(): void
    {
        Gate::authorize('queue-vitals');
    }

    public function updated(string $property): void
    {
        Gate::authorize('queue-vitals');
        if (in_array($property, ['search', 'from', 'to', 'bmiCategory', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        Gate::authorize('queue-vitals');
        $this->reset('search', 'from', 'to', 'bmiCategory', 'perPage');
        $this->resetPage();
    }

    public function viewDetails(int $recordId): void
    {
        Gate::authorize('queue-vitals');
        VitalSign::findOrFail($recordId);
        $this->selectedRecordId = $recordId;
    }

    public function closeDetails(): void
    {
        Gate::authorize('queue-vitals');
        $this->selectedRecordId = null;
    }

    #[Computed]
    public function records(): LengthAwarePaginator
    {
        Gate::authorize('queue-vitals');
        $validator = Validator::make($this->only(['from', 'to', 'bmiCategory', 'perPage']), [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($this->from !== '' ? ['after_or_equal:from'] : [])],
            'bmiCategory' => ['nullable', 'in:Underweight,Normal,Overweight,Obese'],
            'perPage' => ['integer', 'in:15,25,50'],
        ]);
        $this->setErrorBag($validator->errors());
        if ($validator->fails()) {
            return VitalSign::query()->whereRaw('1 = 0')->paginate(15);
        }

        return VitalSign::query()->with(['patient.household', 'recordedBy'])
            ->when(trim($this->search) !== '', function (Builder $query): void {
                $search = mb_substr(trim($this->search), 0, 255);
                $query->whereHas('patient', function (Builder $patient) use ($search): void {
                    $patient->where(function (Builder $patient) use ($search): void {
                        $patient->where('patient_id', 'like', "%{$search}%")
                            ->orWhereHas('household', fn (Builder $household): Builder => $household->where('family_number', 'like', "%{$search}%"))
                            ->orWhere(function (Builder $name) use ($search): void {
                                foreach (preg_split('/[\s,]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $part) {
                                    $name->where(fn (Builder $partQuery): Builder => $partQuery->where('first_name', 'like', "%{$part}%")
                                        ->orWhere('middle_name', 'like', "%{$part}%")->orWhere('last_name', 'like', "%{$part}%"));
                                }
                            });
                    });
                });
            })
            ->when($this->from !== '', fn (Builder $query): Builder => $query->where('recorded_at', '>=', CarbonImmutable::parse($this->from, 'Asia/Manila')->startOfDay()->utc()))
            ->when($this->to !== '', fn (Builder $query): Builder => $query->where('recorded_at', '<', CarbonImmutable::parse($this->to, 'Asia/Manila')->addDay()->startOfDay()->utc()))
            ->when($this->bmiCategory !== '', function (Builder $query): void {
                $adultCutoff = $query->getConnection()->getDriverName() === 'sqlite'
                    ? "date(vital_signs.recorded_at, '+8 hours', '-20 years')"
                    : 'DATE(DATE_SUB(DATE_ADD(vital_signs.recorded_at, INTERVAL 8 HOUR), INTERVAL 20 YEAR))';
                $query->whereHas('patient', fn (Builder $patient): Builder => $patient->whereRaw('birthdate <= '.$adultCutoff))
                    ->whereNotNull('bmi');
                match ($this->bmiCategory) {
                    'Underweight' => $query->where('bmi', '<', 18.5),
                    'Normal' => $query->where('bmi', '>=', 18.5)->where('bmi', '<', 25),
                    'Overweight' => $query->where('bmi', '>=', 25)->where('bmi', '<', 30),
                    'Obese' => $query->where('bmi', '>=', 30),
                };
            })
            ->latest('recorded_at')->latest('vital_id')->paginate($this->perPage);
    }

    #[Computed]
    public function selectedRecord(): ?VitalSign
    {
        Gate::authorize('queue-vitals');

        return $this->selectedRecordId === null ? null : VitalSign::with(['patient.household', 'recordedBy', 'queue'])->findOrFail($this->selectedRecordId);
    }

    public function categoryFor(VitalSign $record): string
    {
        Gate::authorize('queue-vitals');
        if ($record->bmi === null || $record->recorded_at === null) {
            return 'Not available';
        }
        $age = app(PatientCategories::class)->age($record->patient?->birthdate, $record->recorded_at);
        if ($age === null) {
            return 'Age unavailable';
        }
        if ($age < 20) {
            return 'Age-specific assessment required';
        }

        return match (true) {
            (float) $record->bmi < 18.5 => 'Underweight',
            (float) $record->bmi < 25 => 'Normal',
            (float) $record->bmi < 30 => 'Overweight',
            default => 'Obese',
        };
    }

    public function render(): View
    {
        Gate::authorize('queue-vitals');

        return view('livewire.vital-sign-records', ['records' => $this->records]);
    }
}

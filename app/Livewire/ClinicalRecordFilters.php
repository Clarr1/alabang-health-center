<?php

namespace App\Livewire;

use App\Models\MedicalRecord;
use App\Services\PatientClinicalHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

trait ClinicalRecordFilters
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public int $perPage = 15;

    #[Locked]
    public ?int $selectedRecordId = null;

    abstract protected function recordQuery(): Builder;

    abstract protected function dateColumn(): string;

    abstract protected function recordPermission(): string;

    /** @return array<string, array<int, string>> */
    abstract protected function moduleFilterRules(): array;

    abstract protected function applyModuleFilters(Builder $query): void;

    public function mount(): void
    {
        Gate::authorize($this->recordPermission());
    }

    public function updated(string $property): void
    {
        Gate::authorize($this->recordPermission());
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        Gate::authorize($this->recordPermission());
        $this->reset('search', 'from', 'to', 'perPage', ...array_keys($this->moduleFilterRules()));
        $this->resetPage();
        $this->resetErrorBag();
    }

    #[Computed]
    public function records(): LengthAwarePaginator
    {
        Gate::authorize($this->recordPermission());
        $rules = [
            'search' => ['string', 'max:255'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($this->from !== '' ? ['after_or_equal:from'] : [])],
            'perPage' => ['integer', 'in:15,25,50'],
            ...$this->moduleFilterRules(),
        ];
        $validator = Validator::make($this->only(array_keys($rules)), $rules);
        $this->setErrorBag($validator->errors());
        $query = $this->recordQuery();
        if ($validator->fails()) {
            return $query->whereRaw('1 = 0')->paginate(15);
        }
        $search = trim($this->search);
        $query->when($search !== '', function (Builder $query) use ($search): void {
            $query->whereHas('patient', function (Builder $patient) use ($search): void {
                $patient->where(function (Builder $patient) use ($search): void {
                    $patient->where('patient_id', 'like', "%{$search}%")
                        ->orWhereHas('household', fn (Builder $household): Builder => $household->where('family_number', 'like', "%{$search}%"))
                        ->orWhere(function (Builder $name) use ($search): void {
                            foreach (preg_split('/[\s,]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $part) {
                                $name->where(fn (Builder $term): Builder => $term->where('first_name', 'like', "%{$part}%")
                                    ->orWhere('middle_name', 'like', "%{$part}%")->orWhere('last_name', 'like', "%{$part}%"));
                            }
                        });
                });
            });
        })
            ->when($this->from !== '', fn (Builder $query): Builder => $query->whereDate($this->dateColumn(), '>=', $this->from))
            ->when($this->to !== '', fn (Builder $query): Builder => $query->whereDate($this->dateColumn(), '<=', $this->to));
        $this->applyModuleFilters($query);

        return $query->latest($this->dateColumn())->latest($query->getModel()->getKeyName())->paginate($this->perPage);
    }

    public function viewDetails(int $recordId): void
    {
        Gate::authorize($this->recordPermission());
        $this->recordQuery()->findOrFail($recordId);
        $this->selectedRecordId = $recordId;
    }

    public function closeDetails(): void
    {
        Gate::authorize($this->recordPermission());
        $this->selectedRecordId = null;
    }

    #[Computed]
    public function selectedRecord(): ?Model
    {
        Gate::authorize($this->recordPermission());
        if ($this->selectedRecordId === null) {
            return null;
        }
        $record = $this->recordQuery()->findOrFail($this->selectedRecordId);
        if ($record instanceof MedicalRecord) {
            $record->loadMissing(['queue', 'vitalSign.recordedBy', 'addendums.author', 'digitalPrescription.medications', 'digitalPrescription.addendums.author']);
        } else {
            app(PatientClinicalHistory::class)->loadService($record);
        }

        return $record;
    }
}

<?php

namespace App\Livewire;

use App\Models\VaccineRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Vaccine Records')]
class VaccineRecords extends Component
{
    use ClinicalRecordFilters;

    #[Url]
    public string $vaccineName = '';

    #[Url]
    public string $doseNumber = '';

    protected function recordPermission(): string
    {
        return 'queue-consult';
    }

    protected function dateColumn(): string
    {
        return 'visit_date';
    }

    protected function recordQuery(): Builder
    {
        return VaccineRecord::with(['patient.household', 'clinician', 'doses' => function (HasMany $doses): void {
            $doses->whereHas('vaccineRecord', fn (Builder $visit): Builder => $visit->whereColumn('vaccine_records.patient_id', 'immunization_doses.patient_id'));
        }]);
    }

    protected function moduleFilterRules(): array
    {
        return ['vaccineName' => ['nullable', 'string', 'max:255'], 'doseNumber' => ['nullable', 'string', 'max:255']];
    }

    protected function applyModuleFilters(Builder $query): void
    {
        if (trim($this->vaccineName) === '' && trim($this->doseNumber) === '') {
            return;
        }
        $query->whereHas('doses', function (Builder $dose): void {
            $dose->whereColumn('immunization_doses.patient_id', 'vaccine_records.patient_id')
                ->when(trim($this->vaccineName) !== '', fn (Builder $dose): Builder => $dose->where('vaccine_name', 'like', '%'.trim($this->vaccineName).'%'))
                ->when(trim($this->doseNumber) !== '', fn (Builder $dose): Builder => $dose->where('dose', trim($this->doseNumber)));
        });
    }

    public function render(): View
    {
        return view('livewire.vaccine-records', ['records' => $this->records]);
    }
}

<?php

namespace App\Livewire;

use App\Models\PrenatalRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Pre-Natal Records')]
class PrenatalRecords extends Component
{
    use ClinicalRecordFilters;

    #[Url]
    public string $riskCode = '';

    #[Url]
    public string $nutritionalStatus = '';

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
        return PrenatalRecord::with(['patient.household', 'clinician']);
    }

    protected function moduleFilterRules(): array
    {
        return ['riskCode' => ['nullable', 'string', 'max:255'], 'nutritionalStatus' => ['nullable', 'in:UW,NORMAL,OW']];
    }

    protected function applyModuleFilters(Builder $query): void
    {
        $query->when(trim($this->riskCode) !== '', fn (Builder $query): Builder => $query->where('form_data->risk_code', 'like', '%'.trim($this->riskCode).'%'))
            ->when($this->nutritionalStatus !== '', fn (Builder $query): Builder => $query->where('form_data->nutritional_status', $this->nutritionalStatus));
    }

    public function render(): View
    {
        return view('livewire.prenatal-records', ['records' => $this->records]);
    }
}

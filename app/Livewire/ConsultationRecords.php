<?php

namespace App\Livewire;

use App\Models\MedicalRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('General Check-up Records')]
class ConsultationRecords extends Component
{
    use ClinicalRecordFilters;

    #[Url]
    public string $diagnosis = '';

    protected function recordPermission(): string
    {
        return 'medical-records-view';
    }

    protected function dateColumn(): string
    {
        return 'consultation_date';
    }

    protected function recordQuery(): Builder
    {
        return MedicalRecord::with(['patient.household', 'handledBy', 'symptoms', 'addendums']);
    }

    protected function moduleFilterRules(): array
    {
        return ['diagnosis' => ['nullable', 'string', 'max:255']];
    }

    protected function applyModuleFilters(Builder $query): void
    {
        if (trim($this->diagnosis) !== '') {
            $query->whereRaw("COALESCE((SELECT corrected_value FROM medical_record_addendums WHERE medical_record_addendums.medical_record_id = medical_records.medical_record_id AND addendum_type = 'correction' AND corrected_field = 'diagnosis' AND status = 'approved' ORDER BY created_at DESC, id DESC LIMIT 1), medical_records.diagnosis) LIKE ?", ['%'.trim($this->diagnosis).'%']);
        }
    }

    public function render(): View
    {
        return view('livewire.consultation-records', ['records' => $this->records]);
    }
}

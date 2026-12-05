<?php

namespace App\Livewire;

use App\Models\PrescriptionMedication;
use Illuminate\Support\Facades\Gate;

trait ManagesPrescriptionEntry
{
    public string $prescriptionDecision = '';

    /** @var array<int, array<string, string>> */
    public array $medications = [];

    public function addMedication(): void
    {
        Gate::authorize('prescriptions-create');
        if (count($this->medications) < 30) {
            $this->medications[] = array_fill_keys(array_keys(PrescriptionMedication::FIELDS), '');
        }
    }

    public function removeMedication(int $index): void
    {
        Gate::authorize('prescriptions-create');
        unset($this->medications[$index]);
        $this->medications = array_values($this->medications);
    }

    public function updatedPrescriptionDecision(): void
    {
        if ($this->prescriptionDecision === 'yes') {
            Gate::authorize('prescriptions-create');
            if ($this->medications === []) {
                $this->addMedication();
            }
        }
    }
}

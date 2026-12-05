<?php

namespace Database\Factories;

use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrescriptionMedication>
 */
class PrescriptionMedicationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'prescription_id' => Prescription::factory(),
            'name' => 'FICTIONAL medication - never dispense',
            'strength' => null,
            'dosage' => 'FICTIONAL dose',
            'route' => null,
            'frequency' => 'FICTIONAL frequency',
            'duration' => 'FICTIONAL duration',
            'quantity' => 'FICTIONAL quantity',
            'instructions' => 'Development fixture only. Never use for patient care.',
        ];
    }
}

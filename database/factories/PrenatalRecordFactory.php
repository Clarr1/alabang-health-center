<?php

namespace Database\Factories;

use App\Models\PrenatalRecord;
use App\Models\Queue;
use App\Models\User;
use App\Services\PatientServiceForms;
use App\Services\PatientServiceVisits;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrenatalRecord>
 */
class PrenatalRecordFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'queue_id' => Queue::factory()->state(['service' => 'Pre-Natal', 'status' => 'Completed', 'completed_at' => now()]),
            'patient_id' => fn (array $attributes): int => Queue::findOrFail($attributes['queue_id'])->patient_id,
            'handled_by' => User::factory()->state(['role' => 'Doctor']),
            'visit_date' => fn (array $attributes): string => Queue::findOrFail($attributes['queue_id'])->queue_date->toDateString(),
            'patient_snapshot' => fn (array $attributes): array => PatientServiceVisits::patientSnapshot(Queue::findOrFail($attributes['queue_id'])),
            'form_data' => array_replace(PatientServiceForms::emptyData('Pre-Natal'), ['remarks' => 'Routine prenatal visit']),
        ];
    }
}

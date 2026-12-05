<?php

namespace Database\Factories;

use App\Models\MedicalRecord;
use App\Models\Prescription;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Prescription>
 */
class PrescriptionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'medical_record_id' => MedicalRecordFactory::new(),
            'doctor_id' => fn (array $attributes): int => MedicalRecord::findOrFail($attributes['medical_record_id'])->handled_by,
            'doctor_name' => fn (array $attributes): string => User::findOrFail($attributes['doctor_id'])->fullName(),
            'prescribed_on' => now('Asia/Manila')->toDateString(),
        ];
    }
}

<?php

namespace Database\Seeders;

use App\Models\MedicalRecord;
use App\Models\PrescriptionMedication;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;

class PrescriptionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $records = MedicalRecord::where('consultation_notes', 'FICTIONAL development record. Never use for patient care.')
            ->whereHas('patient', fn (Builder $query): Builder => $query->where('address', 'like', PatientInformationSeeder::ADDRESS_PREFIX.'%'))
            ->whereHas('handledBy', fn (Builder $query): Builder => $query->where('email', 'doctor@example.test')->where('role', 'Doctor'))->with('handledBy')->get();
        foreach ($records as $record) {
            if ($record->digitalPrescription()->exists()) {
                continue;
            }
            $prescription = $record->digitalPrescription()->create([
                'doctor_id' => $record->handled_by, 'doctor_name' => $record->handledBy->fullName(),
                'prescribed_on' => $record->consultation_date,
            ]);
            PrescriptionMedication::factory()->for($prescription)->create();
        }
    }
}

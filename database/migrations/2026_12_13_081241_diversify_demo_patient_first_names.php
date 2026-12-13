<?php

use App\Services\DemoPatientNames;
use App\Services\DemoSafety;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! DemoSafety::isolatedDatabase()) {
            return;
        }

        DB::transaction(function (): void {
            DB::table('patient_information')
                ->whereExists(function (Builder $query): void {
                    $query->selectRaw('1')->from('medical_records')
                        ->whereColumn('medical_records.patient_id', 'patient_information.patient_id')
                        ->where('consultation_notes', 'like', 'FICTIONAL TEST RECORD. SEW TEST.%');
                })
                ->chunkById(500, function (Collection $patients): void {
                    foreach ($patients as $patient) {
                        DB::table('patient_information')->where('patient_id', $patient->patient_id)->update([
                            'first_name' => DemoPatientNames::firstNameForSequence($patient->patient_id, $patient->sex),
                        ]);
                    }
                }, 'patient_id');
        });
    }

    /**
     * Demo first-name corrections are permanent; original names cannot be inferred safely.
     */
    public function down(): void {}
};

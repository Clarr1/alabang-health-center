<?php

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
        DB::transaction(function (): void {
            $nameFields = ['first_name', 'middle_name', 'last_name'];

            DB::table('patient_information')
                ->where(function (Builder $query) use ($nameFields): void {
                    foreach ($nameFields as $field) {
                        $query->orWhere($field, 'like', '%SIMULATED%');
                    }
                })
                ->orderBy('patient_id')
                ->chunkById(500, function (Collection $patients) use ($nameFields): void {
                    foreach ($patients as $patient) {
                        $changes = [];
                        foreach ($nameFields as $field) {
                            if ($patient->{$field} === null) {
                                continue;
                            }

                            $name = trim(preg_replace('/\bSIMULATED\b\s*/u', '', $patient->{$field}));
                            if ($name !== $patient->{$field}) {
                                $changes[$field] = $name;
                            }
                        }

                        if ($changes !== []) {
                            DB::table('patient_information')->where('patient_id', $patient->patient_id)->update($changes);
                        }
                    }
                }, 'patient_id');
        });
    }

    /**
     * Name normalization is permanent; original labels cannot be inferred safely.
     */
    public function down(): void {}
};

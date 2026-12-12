<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('patient_information')
            ->where('address', 'FICTIONAL DEMO ADDRESS - Barangay Alabang, Muntinlupa City')
            ->update(['address' => 'Brgy. Alabang, Muntinlupa City']);
    }

    /**
     * Address normalization is permanent; original values cannot be inferred safely.
     */
    public function down(): void {}
};

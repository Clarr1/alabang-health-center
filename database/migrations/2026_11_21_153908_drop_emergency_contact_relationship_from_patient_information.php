<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('patient_information', function (Blueprint $table) {
            if (Schema::hasColumn('patient_information', 'emergency_contact_relationship')) {
                $table->dropColumn('emergency_contact_relationship');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('patient_information', function (Blueprint $table) {
            if (! Schema::hasColumn('patient_information', 'emergency_contact_relationship')) {
                $table->string('emergency_contact_relationship')->nullable()->after('emergency_contact_middle_initial');
            }
        });
    }
};

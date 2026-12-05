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
        foreach (['prenatal_records', 'vaccine_records'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('patient_id')->constrained('patient_information', 'patient_id')->restrictOnDelete();
                $table->foreignId('queue_id')->unique()->constrained('queues', 'queue_id')->restrictOnDelete();
                $table->foreignId('handled_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
                $table->date('visit_date');
                $table->json('patient_snapshot');
                $table->json('form_data');
                $table->timestamps();
                $table->index(['patient_id', 'visit_date']);
            });
        }
        Schema::table('immunization_doses', function (Blueprint $table): void {
            $table->foreignId('vaccine_record_id')->nullable()->constrained('vaccine_records')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('immunization_doses', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('vaccine_record_id');
        });
        Schema::dropIfExists('vaccine_records');
        Schema::dropIfExists('prenatal_records');
    }
};

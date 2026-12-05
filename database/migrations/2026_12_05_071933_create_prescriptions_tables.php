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
        Schema::create('prescriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('medical_record_id')->unique()->constrained('medical_records', 'medical_record_id')->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('users', 'user_id')->restrictOnDelete();
            $table->string('doctor_name');
            $table->date('prescribed_on');
            $table->timestamps();
        });
        Schema::create('prescription_medications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('prescription_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('strength')->nullable();
            $table->string('dosage');
            $table->string('route')->nullable();
            $table->string('frequency');
            $table->string('duration');
            $table->string('quantity', 100);
            $table->text('instructions')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('prescription_medications');
        Schema::dropIfExists('prescriptions');
    }
};

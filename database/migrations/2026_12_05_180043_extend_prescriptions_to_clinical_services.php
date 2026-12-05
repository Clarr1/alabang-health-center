<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('prescriptions', function (Blueprint $table): void {
            $table->unsignedBigInteger('medical_record_id')->nullable()->change();
            $table->foreignId('prenatal_record_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('vaccine_record_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });
        foreach (['prenatal_records', 'vaccine_records'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('prescription_decision', 3)->nullable()->default('no');
            });
        }
        Schema::table('medical_record_addendums', function (Blueprint $table): void {
            $table->unsignedBigInteger('medical_record_id')->nullable()->change();
            $table->foreignId('prescription_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('prescriptions')->whereNull('medical_record_id')->exists()
            || DB::table('medical_record_addendums')->whereNotNull('prescription_id')->exists()) {
            throw new RuntimeException('Cannot roll back while service prescriptions exist. Preserve these clinical records.');
        }
        Schema::table('medical_record_addendums', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('prescription_id');
            $table->unsignedBigInteger('medical_record_id')->nullable(false)->change();
        });
        foreach (['prenatal_records', 'vaccine_records'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('prescription_decision');
            });
        }
        Schema::table('prescriptions', function (Blueprint $table): void {
            $table->dropForeign(['prenatal_record_id']);
            $table->dropForeign(['vaccine_record_id']);
            $table->dropUnique(['prenatal_record_id']);
            $table->dropUnique(['vaccine_record_id']);
        });
        Schema::table('prescriptions', function (Blueprint $table): void {
            $table->dropColumn(['prenatal_record_id', 'vaccine_record_id']);
            $table->unsignedBigInteger('medical_record_id')->nullable(false)->change();
        });
    }
};

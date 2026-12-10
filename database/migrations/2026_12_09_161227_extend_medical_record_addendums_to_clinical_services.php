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
        Schema::table('medical_record_addendums', function (Blueprint $table): void {
            $table->foreignId('prenatal_record_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('vaccine_record_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('medical_record_addendums')->whereNotNull('prenatal_record_id')->orWhereNotNull('vaccine_record_id')->exists()) {
            throw new RuntimeException('Cannot remove encounter links while service addendums exist.');
        }
        Schema::table('medical_record_addendums', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('prenatal_record_id');
            $table->dropConstrainedForeignId('vaccine_record_id');
        });
    }
};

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
        Schema::table('follow_ups', function (Blueprint $table) {
            $table->foreignId('responsible_doctor_id')->nullable()->after('created_by')->index();
            $table->foreign('responsible_doctor_id')->references('user_id')->on('users')->nullOnDelete();
        });

        $doctorIds = DB::table('users')->where('role', 'Doctor')->pluck('user_id');
        foreach (DB::table('follow_ups')->whereIn('created_by', $doctorIds)->get(['id', 'created_by']) as $appointment) {
            DB::table('follow_ups')->where('id', $appointment->id)->update(['responsible_doctor_id' => $appointment->created_by]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('follow_ups', function (Blueprint $table) {
            $table->dropForeign(['responsible_doctor_id']);
            $table->dropColumn('responsible_doctor_id');
        });
    }
};

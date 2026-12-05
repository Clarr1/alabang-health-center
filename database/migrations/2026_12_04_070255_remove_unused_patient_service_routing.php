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
        if (! Schema::hasColumn('queues', 'service_type')) {
            return;
        }

        foreach (['service_intakes', 'service_clinical_records', 'pregnancy_episodes'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new LogicException('Cannot remove routing schema containing patient records.');
            }
        }

        if (DB::table('queues')->where('service_type', '!=', 'Check-up')->orWhere('status', 'In Progress')->exists()
            || DB::table('queues')->select('queue_date', 'patient_id')->whereNotIn('status', ['Completed', 'Cancelled', 'No Show'])
                ->groupBy('queue_date', 'patient_id')->havingRaw('COUNT(*) > 1')->exists()
            || (Schema::hasColumn('immunization_doses', 'queue_id') && DB::table('immunization_doses')->whereNotNull('queue_id')->exists())
            || (Schema::hasColumn('immunization_doses', 'batch_number') && DB::table('immunization_doses')->whereNotNull('batch_number')->exists())
            || (Schema::hasColumn('follow_ups', 'service_clinical_record_id') && DB::table('follow_ups')->whereNotNull('service_clinical_record_id')->exists())) {
            throw new LogicException('Existing records depend on routing schema; no schema changes were made.');
        }

        if (Schema::hasColumn('follow_ups', 'service_clinical_record_id')) {
            Schema::table('follow_ups', function (Blueprint $table): void {
                $table->dropForeign(['service_clinical_record_id']);
                $table->dropUnique(['service_clinical_record_id']);
                $table->dropColumn('service_clinical_record_id');
            });
        }
        if (Schema::hasColumn('immunization_doses', 'queue_id')) {
            Schema::table('immunization_doses', function (Blueprint $table): void {
                $table->dropForeign(['queue_id']);
                $table->dropUnique(['queue_id']);
                $table->dropColumn('queue_id');
            });
        }
        if (Schema::hasColumn('immunization_doses', 'batch_number')) {
            Schema::table('immunization_doses', fn (Blueprint $table) => $table->dropColumn('batch_number'));
        }

        Schema::dropIfExists('service_clinical_records');
        Schema::dropIfExists('service_intakes');
        Schema::dropIfExists('pregnancy_episodes');

        Schema::table('queues', function (Blueprint $table): void {
            $table->unique(['queue_date', 'active_patient_id']);
            $table->dropUnique('queues_active_patient_service_unique');
            $table->dropIndex(['service_type']);
            $table->dropColumn('service_type');
            $table->enum('status', ['Waiting', 'Called', 'Vital Signs', 'Ready for Consultation', 'In Consultation', 'Completed', 'Cancelled', 'No Show'])->default('Waiting')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    /** The removed, unused routing schema is intentionally not recreated. */
    public function down(): void {}
};

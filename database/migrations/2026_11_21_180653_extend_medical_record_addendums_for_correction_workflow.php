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
        Schema::table('medical_record_addendums', function (Blueprint $table) {
            Schema::table('medical_record_addendums', function (Blueprint $table): void {
                $table->string('addendum_type', 20)->default('supplementary')->after('id')->index();
                $table->string('corrected_field')->nullable()->after('reason');
                $table->string('corrected_field_label')->nullable()->after('corrected_field');
                $table->longText('original_value')->nullable()->after('corrected_field_label');
                $table->longText('corrected_value')->nullable()->after('original_value');
                $table->string('status', 20)->default('approved')->after('corrected_value')->index();
                $table->foreignId('approved_by')->nullable()->after('status')->constrained('users', 'user_id')->nullOnDelete();
                $table->foreignId('supervising_physician_id')->nullable()->after('approved_by')->constrained('users', 'user_id')->nullOnDelete();
                $table->timestamp('approved_at')->nullable()->after('supervising_physician_id');
            });
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('medical_record_addendums', function (Blueprint $table) {
            Schema::table('medical_record_addendums', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('approved_by');
                $table->dropConstrainedForeignId('supervising_physician_id');
                $table->dropColumn([
                    'addendum_type',
                    'corrected_field',
                    'corrected_field_label',
                    'original_value',
                    'corrected_value',
                    'status',
                    'approved_at',
                ]);
            });
        });
    }
};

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
        Schema::table('users', function (Blueprint $table): void {
            $table->string('professional_title', 50)->nullable();
            $table->string('professional_credentials', 100)->nullable();
            $table->string('professional_status', 20)->default('unverified');
            $table->unsignedInteger('professional_revision')->default(0);
            $table->foreignId('professional_reviewed_by')->nullable()->constrained('users', 'user_id')->nullOnDelete();
            $table->timestamp('professional_reviewed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['professional_reviewed_by']);
            $table->dropColumn(['professional_title', 'professional_credentials', 'professional_status', 'professional_revision', 'professional_reviewed_by', 'professional_reviewed_at']);
        });
    }
};

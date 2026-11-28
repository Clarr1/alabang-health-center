<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveillance_alerts', function (Blueprint $table): void {
            $table->string('ai_status', 20)->nullable();
            $table->uuid('ai_generation_token')->nullable();
            $table->json('ai_explanation')->nullable();
            $table->string('ai_model')->nullable();
            $table->timestamp('ai_generated_at')->nullable();
            $table->text('ai_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('surveillance_alerts', function (Blueprint $table): void {
            $table->dropColumn(['ai_status', 'ai_generation_token', 'ai_explanation', 'ai_model', 'ai_generated_at', 'ai_error']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveillance_settings', function (Blueprint $table): void {
            $table->text('sms')->nullable();
        });
        Schema::table('surveillance_alerts', function (Blueprint $table): void {
            $table->string('sms_status', 20)->nullable()->index();
            $table->timestamp('sms_due_at')->nullable()->index();
            $table->text('sms_notification')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('surveillance_alerts', function (Blueprint $table): void {
            $table->dropIndex(['sms_status']);
            $table->dropIndex(['sms_due_at']);
            $table->dropColumn(['sms_status', 'sms_due_at', 'sms_notification']);
        });
        Schema::table('surveillance_settings', function (Blueprint $table): void {
            $table->dropColumn('sms');
        });
    }
};

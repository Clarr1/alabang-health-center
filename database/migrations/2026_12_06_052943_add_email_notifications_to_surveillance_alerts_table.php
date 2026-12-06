<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveillance_alerts', function (Blueprint $table): void {
            $table->longText('email_notifications')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('surveillance_alerts', function (Blueprint $table): void {
            $table->dropColumn('email_notifications');
        });
    }
};

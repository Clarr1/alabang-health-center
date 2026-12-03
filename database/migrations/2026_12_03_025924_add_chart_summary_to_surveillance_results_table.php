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
        Schema::table('surveillance_results', function (Blueprint $table): void {
            $table->json('chart_summary')->storedAs("json_object(
                'observed', observed, 'expected', expected, 'outcome', outcome,
                'minimum', json_extract(calculation, '$.minimum_case_threshold'),
                'threshold_reached', json_extract(calculation, '$.threshold_reached'),
                'rule', syndrome_rule_version_id, 'name', syndrome_name
            )");
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('surveillance_results', function (Blueprint $table): void {
            $table->dropColumn('chart_summary');
        });
    }
};

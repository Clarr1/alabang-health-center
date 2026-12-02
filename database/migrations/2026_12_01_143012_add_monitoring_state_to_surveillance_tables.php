<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surveillance_runs', function (Blueprint $table): void {
            $table->boolean('is_replay')->default(false)->index();
        });
        Schema::table('surveillance_alerts', function (Blueprint $table): void {
            $table->json('latest_monitoring')->nullable();
        });
        DB::table('surveillance_results')->orderBy('id')->chunkById(100, function ($results): void {
            foreach ($results as $result) {
                $calculation = json_decode($result->calculation, true) ?? [];
                if (isset($calculation['classification_evidence'])) {
                    continue;
                }
                $ids = DB::table('surveillance_result_cases')->where('surveillance_result_id', $result->id)->pluck('surveillance_classification_id')
                    ->merge(collect($calculation['baseline_periods'] ?? [])->pluck('episode_classification_ids')->flatten())->unique();
                $calculation['classification_evidence'] = DB::table('surveillance_classifications')->whereIn('id', $ids)->get()
                    ->mapWithKeys(fn ($case): array => [$case->id => [
                        'medical_record_id' => $case->medical_record_id, 'syndrome_rule_version_id' => $case->syndrome_rule_version_id,
                        'occurred_at' => $case->occurred_at, 'matches' => (bool) $case->matches, 'evidence' => json_decode($case->evidence, true),
                    ]])->all();
                $calculation['evidence_preservation'] = 'Legacy evidence captured at migration; earlier corrections cannot be reconstructed.';
                DB::table('surveillance_results')->where('id', $result->id)->update(['calculation' => json_encode($calculation)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('surveillance_alerts', function (Blueprint $table): void {
            $table->dropColumn('latest_monitoring');
        });
        Schema::table('surveillance_runs', function (Blueprint $table): void {
            $table->dropIndex(['is_replay']);
            $table->dropColumn('is_replay');
        });
    }
};

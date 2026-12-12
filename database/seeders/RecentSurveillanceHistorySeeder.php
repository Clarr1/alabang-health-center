<?php

namespace Database\Seeders;

use App\Models\MedicalRecord;
use App\Models\Queue;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RecentSurveillanceHistorySeeder extends HistoricalSurveillanceSeeder
{
    public const DAYS = 5;

    public const MARKER = 'Integrated five-day surveillance history v1';

    public const RECORD_PREFIX = 'FICTIONAL TEST RECORD. SEW TEST. Integrated five-day history v1';

    public function run(): void
    {
        if (! SurveillanceEligibility::isTestMode()) {
            throw new RuntimeException('Recent surveillance history requires local/testing SURVEILLANCE_TEST_MODE=true.');
        }

        Cache::lock('integrated-recent-surveillance-history-seeder', 3600)->block(5, function (): void {
            DB::transaction(function (): void {
                if (SurveillanceAudit::where('action', self::MARKER)->exists()) {
                    $this->command?->info('Existing five-day encounters and replay results preserved; nothing duplicated.');

                    return;
                }
                $anchor = CarbonImmutable::now('UTC')->startOfMinute();
                $earliest = $anchor->setTimezone('Asia/Manila')->subDays(self::DAYS)->setTime(9, 0)->utc();
                $categories = SyndromeCategory::where('is_active', true)->with(['rules' => fn ($query) => $query
                    ->whereNotNull('approved_at')->where('approved_at', '<=', now())->where('applies_from', '<=', $earliest)
                    ->latest('version')])->get();
                if ($categories->isEmpty() || $categories->contains(fn (SyndromeCategory $category): bool => $category->rules->isEmpty())) {
                    throw new RuntimeException('Each active category needs an approved rule covering the past five days. No definitions were changed.');
                }
                if (! SurveillanceRun::forCurrentMode()->where('status', 'Completed')->where('is_replay', false)->exists()) {
                    throw new RuntimeException('Run surveillance:detect first to create the ordinary overview snapshot.');
                }
                $templates = MedicalRecord::with('patient.registrationProfile', 'vitalSign', 'symptoms', 'queue')
                    ->where('consultation_notes', 'FICTIONAL development record. Never use for patient care.')
                    ->whereHas('patient', fn ($query) => $query->where('address', 'like', PatientInformationSeeder::ADDRESS_PREFIX.'%'))
                    ->orderBy('patient_id')->get();
                if ($templates->count() !== 25 || $templates->pluck('patient_id')->unique()->count() !== 25) {
                    throw new RuntimeException('Exactly 25 original fictional consultations from DatabaseSeeder are required.');
                }
                foreach ($templates as $template) {
                    if ($template->patient->surveillance_residence !== 'Alabang'
                        || ! str_starts_with((string) $template->patient->registrationProfile?->pertinent_information, 'FICTIONAL development record.')
                        || $template->queue?->status !== 'Completed' || $template->queue?->service !== Queue::CONSULTATION_SERVICE
                        || $template->vitalSign === null || (int) $template->vitalSign->patient_id !== (int) $template->patient_id
                        || (int) $template->vitalSign->queue_id !== (int) $template->queue_id) {
                        throw new RuntimeException('The original fictional visits require completed queues and matching vital signs.');
                    }
                }
                $febrile = $templates->first(fn (MedicalRecord $record): bool => $record->symptoms->contains('name', 'Fever'));
                $control = $templates->firstWhere('diagnosis', 'Muscle strain');
                if ($febrile === null || $control === null || $control->symptoms->isEmpty()) {
                    throw new RuntimeException('Original febrile and structured-symptom control consultations are required.');
                }
                $doctor = User::where('email', 'doctor@gmail.com')->where('role', 'Doctor')->where('is_active', true)->sole();
                $staff = User::where('email', 'staff@gmail.com')->where('is_active', true)->sole();
                $recordIds = [];
                $ends = [];
                for ($daysAgo = self::DAYS; $daysAgo >= 1; $daysAgo--) {
                    $day = $anchor->setTimezone('Asia/Manila')->subDays($daysAgo)->startOfDay();
                    $caseCount = self::DAYS + 1 - $daysAgo;
                    $firstCase = intdiv($caseCount * ($caseCount - 1), 2) + 1;
                    foreach ($templates as $index => $template) {
                        $time = $day->setTime(9, 0)->utc()->addMinutes($index);
                        if ($template->patient->birthdate !== null && CarbonImmutable::parse($template->patient->birthdate)->greaterThan($time)) {
                            throw new RuntimeException('A historical encounter would precede the fictional patient birthdate.');
                        }
                        $isCase = $index >= $firstCase && $index < $firstCase + $caseCount;
                        $recordIds[] = $this->createHistoricalVisit(
                            $template, $isCase ? $febrile : $control, $time, $doctor, $staff,
                            self::RECORD_PREFIX.'; date '.$day->toDateString().'; patient '.$template->patient_id.'. Never use for patient care.'
                        )->getKey();
                    }
                    $ends[] = $day->addDay()->subMinute()->utc();
                }
                $runIds = [];
                foreach ($ends as $end) {
                    $run = app(SurveillanceEngine::class)->run('console', $end);
                    if ($run->status !== 'Completed' || ! $run->is_replay) {
                        throw new RuntimeException('Historical replay did not complete. The five-day fixture was rolled back; retry when detection is idle.');
                    }
                    $runIds[] = $run->getKey();
                }
                SurveillanceAudit::create([
                    'actor_id' => null, 'action' => self::MARKER,
                    'details' => ['anchor' => $anchor->toIso8601String(), 'patient_ids' => $templates->pluck('patient_id')->all(),
                        'record_ids' => $recordIds, 'run_ids' => $runIds,
                        'window_ends' => array_map(fn (CarbonImmutable $end): string => $end->toIso8601String(), $ends),
                        'description' => 'Five retrospective 48-hour checks over fictional visits. Calculated now, not recorded contemporaneously. Daily case groups are distinct to respect episode deduplication.',
                    ],
                ]);
                $this->command?->info('Seeded 125 visits for the same 25 patients and calculated five historical replay points. Refresh the test-mode overview graph.');
            });
        });
    }
}

<?php

namespace Database\Seeders;

use App\Models\MedicalRecord;
use App\Models\Queue;
use App\Models\SurveillanceAudit;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\SurveillanceEligibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class HistoricalSurveillanceSeeder extends Seeder
{
    public const EFFECTIVE_FROM = '2026-09-01';

    public const WEEKS = 12;

    public const MARKER = 'Integrated historical surveillance fixture v1';

    public const RECORD_PREFIX = 'FICTIONAL TEST RECORD. SEW TEST. Integrated history v1';

    public function run(): void
    {
        if (! SurveillanceEligibility::isTestMode()) {
            throw new RuntimeException('Historical surveillance fixtures require local/testing SURVEILLANCE_TEST_MODE=true.');
        }

        Cache::lock('integrated-historical-surveillance-seeder', 3600)->block(5, function (): void {
            DB::transaction(function (): void {
                if (SurveillanceAudit::where('action', self::MARKER)->exists()) {
                    $this->command?->info('Existing historical fixture preserved; dates and rule versions were not changed.');

                    return;
                }

                $templates = MedicalRecord::with('patient.registrationProfile', 'vitalSign', 'symptoms', 'queue')
                    ->where('consultation_notes', 'FICTIONAL development record. Never use for patient care.')
                    ->whereHas('patient', fn ($query) => $query->where('address', 'like', PatientInformationSeeder::ADDRESS_PREFIX.'%'))
                    ->orderBy('patient_id')->get();
                if ($templates->count() !== 25 || $templates->pluck('patient_id')->unique()->count() !== 25) {
                    throw new RuntimeException('Run DatabaseSeeder first: exactly 25 original fictional consultations are required.');
                }
                $doctor = User::where('email', 'doctor@gmail.com')->where('role', 'Doctor')->where('is_active', true)->sole();
                $staff = User::where('email', 'staff@gmail.com')->where('is_active', true)->sole();
                foreach ($templates as $template) {
                    if ($template->patient->surveillance_residence !== 'Alabang'
                        || ! str_starts_with((string) $template->patient->registrationProfile?->pertinent_information, 'FICTIONAL development record.')
                        || $template->queue?->status !== 'Completed' || $template->queue?->service !== Queue::CONSULTATION_SERVICE
                        || $template->vitalSign === null || (int) $template->vitalSign->queue_id !== (int) $template->queue_id
                        || (int) $template->vitalSign->patient_id !== (int) $template->patient_id) {
                        throw new RuntimeException('Historical fixtures require the original completed fictional patient visits and matching vital signs.');
                    }
                }
                $febrile = $templates->first(fn (MedicalRecord $record): bool => $record->symptoms->contains('name', 'Fever'));
                $control = $templates->firstWhere('diagnosis', 'Muscle strain');
                if ($febrile === null || $control === null || $control->symptoms->isEmpty()) {
                    throw new RuntimeException('Original febrile and structured-symptom control consultations are required.');
                }
                $anchor = CarbonImmutable::now('UTC')->startOfMinute();
                $effectiveFrom = CarbonImmutable::parse(self::EFFECTIVE_FROM, 'Asia/Manila')->utc();
                if ($effectiveFrom > $anchor->subWeeks(self::WEEKS)->subHours(48)) {
                    throw new RuntimeException('The fixed rule effective date does not cover all historical baseline windows.');
                }
                $ruleIds = [];
                foreach (array_keys((new SyndromeCategorySeeder)->definitions()) as $name) {
                    $category = SyndromeCategory::where('name', $name)->lockForUpdate()->sole();
                    $sourceRule = $category->rules()->latest('version')->with('symptoms')->firstOrFail();
                    if ($sourceRule->symptoms->isEmpty() || $sourceRule->symptoms->contains('is_active', false)
                        || $sourceRule->minimum_matches < 1 || $sourceRule->minimum_matches > $sourceRule->symptoms->count()) {
                        throw new RuntimeException('Review inactive or missing symptom mappings before seeding historical definitions.');
                    }
                    $rule = $category->rules()->create([
                        'version' => $sourceRule->version + 1,
                        'minimum_matches' => $sourceRule->minimum_matches,
                        'applies_from' => $effectiveFrom, 'approved_at' => null, 'approved_by' => null,
                        'rationale' => self::MARKER.'. Unapproved copy of version '.$sourceRule->version
                            .' for fictional historical baseline testing. Fixed effective date: '.self::EFFECTIVE_FROM
                            .'. Review mappings, historical applicability and minimum matches before approval. No clinical validity is implied.',
                    ]);
                    $rule->symptoms()->attach($sourceRule->symptoms->mapWithKeys(
                        fn (Symptom $symptom): array => [$symptom->getKey() => ['symptom_name' => $symptom->name]]
                    )->all());
                    $ruleIds[] = $rule->getKey();
                }

                $recordIds = [];
                for ($week = 1; $week <= self::WEEKS; $week++) {
                    foreach ($templates->values() as $index => $template) {
                        $isFebrile = ($index + $week) % 25 < 1 + $week % 2;
                        $source = $isFebrile ? $febrile : $control;
                        $time = $anchor->subWeeks($week)->subHours(2)->subMinutes($index);
                        if ($template->patient->birthdate !== null && CarbonImmutable::parse($template->patient->birthdate)->greaterThan($time)) {
                            throw new RuntimeException('A historical encounter would precede the fictional patient birthdate.');
                        }
                        $recordIds[] = $this->createHistoricalVisit(
                            $template, $source, $time, $doctor, $staff,
                            self::RECORD_PREFIX.'; week '.$week.'; patient '.$template->patient_id.'. Never use for patient care.'
                        )->getKey();
                    }
                }
                SurveillanceAudit::create([
                    'actor_id' => null, 'action' => self::MARKER,
                    'details' => ['anchor' => $anchor->toIso8601String(), 'effective_from' => self::EFFECTIVE_FROM,
                        'weeks' => self::WEEKS, 'patient_ids' => $templates->pluck('patient_id')->all(),
                        'record_ids' => $recordIds, 'draft_rule_ids' => $ruleIds,
                        'baseline' => '25 visits weekly with 1 or 2 febrile encounters and structured Body Pain controls. Overlapping draft rules may match the same fever; this is software test data, not a clinical baseline.',
                    ],
                ]);
                $this->command?->info('Seeded '.count($recordIds).' historical visits for 25 existing patients. Review and approve the new draft rule versions effective '.self::EFFECTIVE_FROM.'. No detection was run.');
                $this->command?->line('After approval, replay a historical normal window: php artisan surveillance:detect --at='.$anchor->subWeek()->format('Y-m-d\TH:i:s\Z'));
                if (MedicalRecord::whereKey($templates->modelKeys())->whereHas('classifications')->exists()) {
                    $this->command?->warn('Saved encounters retain their original rule references. Identical approved mappings can be counted across versions; changed definitions remain separate.');
                }
            });
        });
    }

    protected function createHistoricalVisit(MedicalRecord $template, MedicalRecord $source, CarbonImmutable $time, User $doctor, User $staff, string $notes): MedicalRecord
    {
        $date = $time->setTimezone('Asia/Manila')->toDateString();
        DB::table('queue_days')->insertOrIgnore(['queue_date' => $date, 'last_number' => 0]);
        $day = DB::table('queue_days')->where('queue_date', $date)->lockForUpdate()->sole();
        $number = max((int) $day->last_number, (int) Queue::whereDate('queue_date', $date)->max('queue_number')) + 1;
        DB::table('queue_days')->where('queue_date', $date)->update(['last_number' => $number]);
        $queue = new Queue([
            'patient_id' => $template->patient_id, 'queue_number' => $number, 'queue_date' => $date,
            'service' => Queue::CONSULTATION_SERVICE, 'status' => 'Completed',
            'assigned_by' => $staff->getKey(), 'consulting_doctor_id' => $doctor->getKey(),
            'called_at' => $time->addMinute(), 'completed_at' => $time->addMinutes(20),
        ]);
        $queue->forceFill(['created_at' => $time, 'updated_at' => $time->addMinutes(20)])->save();
        $vital = $template->vitalSign->replicate()->fill([
            'queue_id' => $queue->getKey(), 'recorded_by' => $staff->getKey(), 'recorded_at' => $time->addMinutes(5),
        ]);
        $vital->forceFill(['created_at' => $time->addMinutes(5), 'updated_at' => $time->addMinutes(5)])->save();
        $record = $source->replicate()->fill([
            'patient_id' => $template->patient_id, 'queue_id' => $queue->getKey(),
            'vital_signs_id' => $vital->getKey(), 'handled_by' => $doctor->getKey(),
            'consultation_date' => $date, 'encounter_at' => $time, 'created_at' => $time->addMinutes(15),
            'follow_up_date' => null, 'consultation_notes' => $notes,
        ]);
        $record->save();
        $record->symptoms()->attach($source->symptoms->mapWithKeys(
            fn (Symptom $symptom): array => [$symptom->getKey() => ['symptom_name' => $symptom->name]]
        )->all());

        return $record;
    }
}

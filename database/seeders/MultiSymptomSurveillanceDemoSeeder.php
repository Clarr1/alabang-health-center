<?php

namespace Database\Seeders;

use App\Models\MedicalRecord;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEligibility;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MultiSymptomSurveillanceDemoSeeder extends SurveillanceDemoSeeder
{
    public const MARKER = 'FICTIONAL multi-symptom demo history v1';

    /** @var array<string, array{symptoms: list<string>, current_cases: int}> */
    public const DEFINITIONS = [
        'SIMULATED Febrile Respiratory' => ['symptoms' => ['Fever', 'Cough'], 'current_cases' => 3],
        'SIMULATED Diarrhea with Vomiting' => ['symptoms' => ['Diarrhea', 'Vomiting'], 'current_cases' => 5],
        'SIMULATED Febrile Rash with Body Pain' => ['symptoms' => ['Fever', 'Rash', 'Body Pain'], 'current_cases' => 2],
    ];

    public function run(): void
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (! SurveillanceEligibility::isTestMode() || ! config('surveillance.demo')
            || (! str_starts_with($database, 'ahc_surveillance_demo_') && ! (app()->environment('testing') && $database === ':memory:'))) {
            throw new RuntimeException('Multi-symptom fixtures require test mode, SURVEILLANCE_DEMO=true and an isolated demo database.');
        }

        Cache::lock('multi-symptom-surveillance-demo-seeder', 3600)->block(5, function (): void {
            $previousUser = Auth::user();
            try {
                DB::transaction(function (): void {
                    if (SurveillanceAudit::where('action', static::MARKER)->exists()) {
                        $this->command?->info('Existing multi-symptom definitions and history preserved; nothing duplicated.');

                        return;
                    }
                    $admin = User::where('email', 'admin@surveillance-demo.test')->where('role', 'Admin')->where('is_active', true)->sole();
                    $doctor = User::where('email', 'doctor@surveillance-demo.test')->where('role', 'Doctor')->where('is_active', true)->sole();
                    $staff = User::where('email', 'staff@surveillance-demo.test')->where('is_active', true)->sole();
                    Auth::setUser($admin);
                    $anchor = CarbonImmutable::now('UTC')->startOfMinute();
                    $weeks = (int) SurveillanceSetting::current()['baseline_weeks'] + 3;
                    $administration = app(SurveillanceAdministration::class);
                    $ruleIds = [];
                    $recordIds = [];
                    foreach (static::DEFINITIONS as $name => $definition) {
                        $symptoms = Symptom::whereIn('name', $definition['symptoms'])->where('is_active', true)->get();
                        if ($symptoms->count() !== count($definition['symptoms'])) {
                            throw new RuntimeException('All multi-symptom demo mappings must already exist and be active.');
                        }
                        $rule = $administration->saveDefinition([
                            'name' => $name, 'description' => 'FICTIONAL software demo requiring every listed symptom. Not a validated clinical definition.',
                            'is_active' => true, 'symptom_ids' => $symptoms->modelKeys(), 'minimum_matches' => $symptoms->count(),
                            'applies_from' => $anchor->subWeeks($weeks + 1)->setTimezone('Asia/Manila')->toDateString(),
                            'rationale' => static::MARKER.'. SIMULATED approval for fictional software testing only; no clinical approval is implied.',
                        ]);
                        $administration->approve($rule->id);
                        $ruleIds[] = $rule->id;
                        for ($week = $weeks; $week >= 0; $week--) {
                            $count = $week === 0 ? $definition['current_cases'] : 1 + $week % 2;
                            for ($index = 0; $index < $count; $index++) {
                                $recordIds[] = $this->multiSymptomEncounter(
                                    $anchor->subWeeks($week)->subHours(3)->subMinutes($index),
                                    $definition['symptoms'], $doctor, $staff
                                )->getKey();
                            }
                        }
                    }
                    for ($week = $weeks; $week >= 1; $week--) {
                        for ($index = 0; $index < 2; $index++) {
                            $recordIds[] = $this->multiSymptomEncounter(
                                $anchor->subWeeks($week)->subHours(4)->subMinutes($index), ['Headache'], $doctor, $staff
                            )->getKey();
                        }
                    }
                    SurveillanceAudit::create([
                        'actor_id' => $admin->getKey(), 'action' => static::MARKER,
                        'details' => ['anchor' => $anchor->toIso8601String(), 'weeks' => $weeks, 'rule_ids' => $ruleIds,
                            'record_ids' => $recordIds, 'definitions' => static::DEFINITIONS,
                            'description' => 'Fictional weekly cases and controls for the configured baseline plus three historical replay windows. Existing records, rules and settings preserved.',
                        ],
                    ]);
                    $this->command?->info('Added '.count(static::DEFINITIONS).' multi-symptom demo categories and '.count($recordIds).' fictional visits spanning '.$weeks.' historical weeks plus current cases.');
                    $this->command?->line('Run surveillance:detect to calculate the new categories. Historical replays may be calculated for the preceding three weeks.');
                });
            } finally {
                if ($previousUser !== null) {
                    Auth::setUser($previousUser);
                } else {
                    Auth::forgetUser();
                }
            }
        });
    }

    /** @param list<string> $symptomNames */
    private function multiSymptomEncounter(CarbonImmutable $time, array $symptomNames, User $doctor, User $staff): MedicalRecord
    {
        $patient = $this->encounter($time, $symptomNames[0], $doctor, $staff);
        $record = MedicalRecord::where('patient_id', $patient->getKey())->sole();
        $record->update([
            'chief_complaint' => implode(', ', $symptomNames).' for two days; fictional demonstration.',
            'consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST. '.static::MARKER.'. Never use for patient care.',
        ]);
        $record->symptoms()->sync(Symptom::whereIn('name', $symptomNames)->get()->mapWithKeys(
            fn (Symptom $symptom): array => [$symptom->id => ['symptom_name' => $symptom->name]]
        )->all());

        return $record;
    }
}

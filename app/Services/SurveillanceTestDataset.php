<?php

namespace App\Services;

use App\Jobs\GenerateAlertExplanation;
use App\Jobs\RefreshSurveillanceSms;
use App\Jobs\SendSurveillanceSms;
use App\Livewire\SyndromicSurveillance;
use App\Models\Household;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceAudit;
use App\Models\SurveillanceClassification;
use App\Models\SurveillanceResult;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Models\VitalSign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use RuntimeException;

class SurveillanceTestDataset
{
    public const ACTION = 'Realtime surveillance fixture v1';

    public const PREFIX = 'SEW REALTIME';

    public const FOUR_SYNDROME_ACTION = 'Four-syndrome nine-case fixture v1';

    public const GRAPH_SAMPLE_ACTION = 'Syndrome graph sample fixture v1';

    public const RECORD_SAMPLE_ACTION = 'Patient and medical record display samples v1';

    private const SAMPLE_CATEGORIES = ['Febrile Syndrome', 'Respiratory Syndrome', 'Gastrointestinal Syndrome', 'Rash-Associated Syndrome',
        'SEW TEST Dengue-like', 'SEW TEST Chickenpox-like', 'SEW TEST Malaria-like',
        'SEW TEST No-outbreak respiratory control', 'SEW TEST Background headache'];

    /** @return array<string, mixed> */
    public function addSampleRecords(): array
    {
        $this->assertLocal();
        if (SurveillanceEligibility::isTestMode()) {
            throw new RuntimeException('Turn off SURVEILLANCE_TEST_MODE before adding normal-view sample records.');
        }
        $previousSms = config('textbee.enabled');
        $previousMailer = config('mail.default');
        config(['textbee.enabled' => false, 'mail.default' => 'array']);
        try {
            return Cache::lock('surveillance-fixture-write', 60)->block(5, function (): array {
                return DB::transaction(function (): array {
                    $existing = SurveillanceAudit::where('action', self::RECORD_SAMPLE_ACTION)->first();
                    if ($existing !== null) {
                        return $existing->details + ['reused_existing_batch' => true];
                    }
                    $admin = User::where('role', 'Admin')->where('is_active', true)->firstOrFail();
                    $doctor = User::where('role', 'Doctor')->where('is_active', true)->firstOrFail();
                    $batch = 'sew-records-'.Str::lower((string) Str::ulid());
                    $visits = [];
                    foreach ($this->categories()->whereIn('name', self::SAMPLE_CATEGORIES)->values() as $index => $category) {
                        $rule = $category->rules->first();
                        $symptoms = $rule?->symptoms->where('is_active', true)->take($rule->minimum_matches)->pluck('id')->all();
                        if ($symptoms === null) {
                            $names = $category->name === 'Gastrointestinal Syndrome' ? ['Diarrhea', 'Vomiting'] : ['Rash'];
                            $symptoms = Symptom::whereIn('name', $names)->where('is_active', true)->pluck('id')->all();
                        }
                        $time = CarbonImmutable::now('UTC')->subMinutes(15 + $index);
                        $visit = $this->visit($time, $symptoms, $batch, $index + 1, $admin, $doctor);
                        PatientInformation::findOrFail($visit['patient_id'])->update(['first_name' => 'SAMPLE PATIENT']);
                        $record = MedicalRecord::findOrFail($visit['record_id']);
                        $record->update(['diagnosis' => 'FICTIONAL SAMPLE: '.$category->name]);
                        if (app(SurveillanceEligibility::class)->decision($record->fresh())['eligible']) {
                            throw new RuntimeException('Display samples must be excluded from clinical surveillance. No samples were committed.');
                        }
                        $visits[] = $visit + ['intended_syndrome' => $category->name];
                    }
                    $report = ['batch' => $batch, 'created_patients' => count($visits), 'created_medical_records' => count($visits), 'visits' => $visits];
                    SurveillanceAudit::create(['actor_id' => $admin->getKey(), 'action' => self::RECORD_SAMPLE_ACTION, 'details' => $report]);

                    return $report;
                });
            });
        } finally {
            config(['textbee.enabled' => $previousSms, 'mail.default' => $previousMailer]);
        }
    }

    /** @return array<string, mixed> */
    public function addGraphSamples(): array
    {
        $this->assertLocal();
        $previousSms = config('textbee.enabled');
        $previousMailer = config('mail.default');
        config(['textbee.enabled' => false, 'mail.default' => 'array']);
        try {
            return $this->createGraphSamples();
        } finally {
            config(['textbee.enabled' => $previousSms, 'mail.default' => $previousMailer]);
        }
    }

    /** @return array<string, mixed> */
    private function createGraphSamples(): array
    {
        $this->assertSmsBlocked();
        if (! SurveillanceEligibility::isTestMode()) {
            throw new RuntimeException('Enable local SURVEILLANCE_TEST_MODE before adding graph samples.');
        }
        $names = self::SAMPLE_CATEGORIES;
        $categories = $this->categories()->whereIn('name', $names)->filter(fn ($category): bool => $category->rules->first() !== null
            && $category->rules->first()->symptoms->where('is_active', true)->count() >= $category->rules->first()->minimum_matches)->values();
        if ($categories->isEmpty()) {
            throw new RuntimeException('No requested syndrome has an effective approved symptom rule.');
        }
        $admin = User::where('role', 'Admin')->where('is_active', true)->firstOrFail();
        $doctor = User::where('role', 'Doctor')->where('is_active', true)->firstOrFail();

        return Cache::lock('surveillance-fixture-write', 3600)->block(5, function () use ($categories, $names, $admin, $doctor): array {
            return DB::transaction(function () use ($categories, $names, $admin, $doctor): array {
                $existing = SurveillanceAudit::where('action', self::GRAPH_SAMPLE_ACTION)->first();
                if ($existing !== null) {
                    return $existing->details + ['reused_existing_batch' => true];
                }
                $batch = 'sew-graph-'.Str::lower((string) Str::ulid());
                $visits = [];
                $runs = [];
                for ($stage = 0; $stage < 3; $stage++) {
                    foreach ($categories as $index => $category) {
                        $rule = $category->rules->first();
                        $symptoms = $rule->symptoms->where('is_active', true)->take($rule->minimum_matches)->pluck('id')->all();
                        $count = $stage < 2 ? 1 : $index + 1;
                        for ($case = 0; $case < $count; $case++) {
                            $time = CarbonImmutable::now('UTC')->startOfMinute()->subHours(2)->subMinutes(count($visits));
                            if ($rule->applies_from > $time) {
                                throw new RuntimeException('An approved rule does not cover sample encounter dates. No samples were committed.');
                            }
                            $visits[] = $this->visit($time, $symptoms, $batch, count($visits) + 1, $admin, $doctor)
                                + ['intended_syndrome' => $category->name, 'category_id' => $category->id];
                        }
                    }
                    $run = app(SurveillanceEngine::class)->run('console');
                    if ($run->status !== 'Completed') {
                        throw new RuntimeException('Detection is busy. Graph samples were rolled back; retry later.');
                    }
                    foreach ($categories as $category) {
                        $recordIds = collect($visits)->where('category_id', $category->id)->pluck('record_id');
                        $result = $run->results()->where('syndrome_category_id', $category->id)->firstOrFail();
                        if ($result->cases()->whereIn('medical_record_id', $recordIds)->count() !== $recordIds->count()) {
                            throw new RuntimeException('A sample did not qualify for its intended syndrome. Graph samples were rolled back.');
                        }
                    }
                    $runs[] = ['run_id' => $run->id, 'counts' => $run->results()->pluck('observed', 'syndrome_name')->all()];
                }
                $report = ['batch' => $batch, 'created_patients' => count($visits), 'visits' => $visits, 'stages' => $runs,
                    'skipped_categories' => array_values(array_diff($names, $categories->pluck('name')->all()))];
                SurveillanceAudit::create(['actor_id' => $admin->getKey(), 'action' => self::GRAPH_SAMPLE_ACTION, 'details' => $report]);

                return $report;
            });
        });
    }

    /** @return array<string, mixed> */
    public function addFourSyndromeCases(): array
    {
        $this->assertSmsBlocked();
        $names = ['SEW TEST Malaria-like', 'SEW TEST Chickenpox-like', 'Respiratory Syndrome', 'SEW TEST No-outbreak respiratory control'];
        $categories = $this->categories()->whereIn('name', $names);
        if ($categories->count() !== 4 || $categories->contains(fn ($category): bool => $category->rules->first() === null
            || $category->rules->first()->symptoms->where('is_active', true)->count() < $category->rules->first()->minimum_matches)) {
            throw new RuntimeException('All four named syndromes require existing active approved symptom rules. No rules will be created or changed.');
        }
        $admin = User::where('role', 'Admin')->where('is_active', true)->firstOrFail();
        $doctor = User::where('role', 'Doctor')->where('is_active', true)->firstOrFail();
        $previousUser = Auth::user();
        Auth::setUser($admin);
        try {
            return Cache::lock('surveillance-fixture-write', 3600)->block(5, function () use ($categories, $admin, $doctor): array {
                return DB::transaction(function () use ($categories, $admin, $doctor): array {
                    $existing = SurveillanceAudit::where('action', self::FOUR_SYNDROME_ACTION)->first();
                    if ($existing !== null) {
                        return $existing->details + ['reused_existing_batch' => true];
                    }
                    $detect = function (): SurveillanceRun {
                        if (Artisan::call('surveillance:detect', ['--no-interaction' => true]) !== 0) {
                            throw new RuntimeException('Detection failed. The synthetic batch transaction was rolled back.');
                        }
                        $run = SurveillanceRun::where('is_replay', false)->latest('id')->firstOrFail();
                        if ($run->status !== 'Completed') {
                            throw new RuntimeException('Detection is busy. No synthetic cases were committed; retry later.');
                        }

                        return $run;
                    };
                    $before = $detect();
                    $end = CarbonImmutable::now('UTC')->startOfMinute();
                    $batch = 'sew-four-'.Str::lower((string) Str::ulid());
                    $visits = [];
                    foreach ($categories as $category) {
                        $rule = $category->rules->first();
                        $symptoms = $rule->symptoms->where('is_active', true)->take($rule->minimum_matches)->pluck('id')->all();
                        for ($index = 0; $index < 9; $index++) {
                            $time = $end->subHours(2)->subMinutes(count($visits));
                            if ($rule->applies_from > $time) {
                                throw new RuntimeException('An approved rule does not cover the proposed encounter timestamps. No cases were committed.');
                            }
                            $visit = $this->visit($time, $symptoms, $batch, count($visits) + 1, $admin, $doctor);
                            $record = MedicalRecord::with('patient', 'vitalSign', 'queue', 'symptoms')->findOrFail($visit['record_id']);
                            $matches = app(SyndromeClassifier::class)->classify($record)->where('matches', true);
                            if (! $matches->contains('syndrome_category_id', $category->id)
                                || $record->patient->residence_verified_at === null || $record->patient->residence_verified_by === null) {
                                throw new RuntimeException('A synthetic consultation did not qualify. The batch was rolled back.');
                            }
                            $visits[] = $visit + ['intended_syndrome' => $category->name, 'matched_category_ids' => $matches->pluck('syndrome_category_id')->all()];
                        }
                    }
                    $after = $detect();
                    $recordIds = collect($visits)->pluck('record_id');
                    $countedIds = collect();
                    $summary = $after->results()->whereIn('syndrome_category_id', $categories->modelKeys())->with('cases')->get()->map(function ($result) use ($before, $recordIds, &$countedIds): array {
                        $cases = $result->cases->whereIn('medical_record_id', $recordIds);
                        $countedIds = $countedIds->merge($cases->pluck('medical_record_id'));
                        $prior = $before->results->firstWhere('syndrome_category_id', $result->syndrome_category_id);

                        return [
                            'syndrome' => $result->syndrome_name, 'category_id' => $result->syndrome_category_id,
                            'before_observed' => $prior->observed, 'observed' => $result->observed,
                            'added_case_count' => $cases->count(), 'observed_change' => $result->observed - $prior->observed,
                            'counted_record_ids' => $cases->pluck('medical_record_id')->values()->all(),
                            'expected' => $result->expected, 'minimum_cases' => $result->calculation['minimum_case_threshold'],
                            'adjusted_probability' => $result->adjusted_probability, 'outcome' => $result->outcome,
                            'reason' => $result->reason, 'baseline_periods' => count($result->calculation['baseline_periods']),
                        ];
                    })->all();
                    if ($recordIds->diff($countedIds)->isNotEmpty()) {
                        throw new RuntimeException('Detection excluded synthetic consultations. The batch was rolled back.');
                    }
                    $report = ['batch' => $batch, 'created_patients' => 36, 'before_run_id' => $before->id, 'run_id' => $after->id,
                        'window_start' => $after->window_start->toIso8601String(), 'window_end' => $after->window_end->toIso8601String(),
                        'visits' => $visits, 'summary' => $summary, 'excluded_record_ids' => []];
                    SurveillanceAudit::create(['actor_id' => $admin->getKey(), 'action' => self::FOUR_SYNDROME_ACTION, 'details' => $report]);

                    return $report;
                });
            });
        } finally {
            $previousUser === null ? Auth::forgetUser() : Auth::setUser($previousUser);
        }
    }

    private function assertLocal(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Surveillance fixtures are restricted to local/testing environments.');
        }
    }

    /** @return Collection<int, SyndromeCategory> */
    private function categories(): Collection
    {
        return SyndromeCategory::where('is_active', true)->with(['rules' => fn ($query) => $query
            ->whereNotNull('approved_at')->where('approved_at', '<=', now())->where('applies_from', '<=', now())
            ->latest('version')->with('symptoms')])->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    public function inspect(): array
    {
        $this->assertLocal();
        $unbatchedPatientIds = PatientInformation::where(fn ($query) => $query->where('first_name', '!=', self::PREFIX)->orWhereNull('first_name'))->pluck('patient_id');
        $patientIds = $this->legacyPatients();
        $recordIds = MedicalRecord::whereIn('patient_id', $patientIds)->pluck('medical_record_id');
        $mixedResults = 0;
        SurveillanceResult::query()->when($recordIds->isEmpty(), fn ($query) => $query->whereRaw('1 = 0'))->chunkById(5, function ($results) use ($recordIds, &$mixedResults): void {
            foreach ($results as $result) {
                $ids = collect($result->calculation['classification_evidence'] ?? [])->pluck('medical_record_id')
                    ->merge($result->calculation['current_attendance_record_ids'] ?? [])
                    ->merge(collect($result->calculation['baseline_periods'] ?? [])->pluck('attendance_record_ids')->flatten())->unique();
                if ($ids->intersect($recordIds)->isNotEmpty() && $ids->diff($recordIds)->isNotEmpty()) {
                    $mixedResults++;
                }
            }
        });
        $references = [];
        $schema = DB::getDriverName() === 'sqlite' ? 'main' : DB::connection()->getDatabaseName();
        foreach (Schema::getTables($schema) as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $key) {
                if (in_array($key['foreign_table'], ['patient_information', 'medical_records', 'queues', 'vital_signs'], true)) {
                    $references[] = ['table' => $table['name'], 'columns' => $key['columns'], 'parent' => $key['foreign_table']];
                }
            }
        }

        return [
            'database' => DB::connection()->getDatabaseName(), 'sms_provider_enabled' => (bool) config('textbee.enabled'),
            'configuration_fingerprints' => collect(['users', 'syndrome_categories', 'syndrome_rule_versions', 'syndrome_rule_symptoms', 'symptoms', 'surveillance_settings'])
                ->mapWithKeys(fn (string $table): array => [$table => hash('sha256', DB::table($table)->get()->toJson())])->all(),
            'settings' => SurveillanceSetting::current(), 'patients' => PatientInformation::count(), 'consultations' => MedicalRecord::count(),
            'unbatched_patients' => $unbatchedPatientIds->count(),
            'unbatched_record_fingerprints' => collect([
                'patient_information' => 'patient_id', 'medical_records' => 'medical_record_id', 'queues' => 'queue_id', 'vital_signs' => 'vital_id',
            ])->mapWithKeys(fn (string $key, string $table): array => [$table => hash('sha256', DB::table($table)
                ->whereIn('patient_id', $unbatchedPatientIds)->orderBy($key)->get()->toJson())])->all(),
            'strictly_marked_legacy_patients' => $patientIds->count(), 'legacy_consultations' => $recordIds->count(), 'mixed_historical_results' => $mixedResults,
            'batches' => SurveillanceAudit::where('action', self::ACTION)->get()->map(fn ($audit): array => [
                'batch' => $audit->details['batch'] ?? null, 'status' => $audit->details['status'] ?? null,
            ])->all(),
            'categories' => $this->categories()->map(fn ($category): array => [
                'id' => $category->id, 'name' => $category->name, 'rule_id' => $category->rules->first()?->id,
                'applies_from' => $category->rules->first()?->applies_from?->toIso8601String(),
                'minimum_matches' => $category->rules->first()?->minimum_matches,
                'symptoms' => $category->rules->first()?->symptoms->map->only(['id', 'name'])->all(),
            ])->all(),
            'latest_results' => SurveillanceRun::where('status', 'Completed')->where('is_replay', false)->latest('id')->first()?->results
                ->map->only(['syndrome_category_id', 'syndrome_name', 'observed', 'expected', 'outcome'])->all(),
            'dependent_tables' => $references,
        ];
    }

    /** @return Collection<int, int> */
    private function legacyPatients(): Collection
    {
        return PatientInformation::where('first_name', 'SEW TEST')->where('address', 'like', 'FICTIONAL TEST ADDRESS %')
            ->whereNull('contact_number')->where('sms_consent', false)->pluck('patient_id');
    }

    private function assertSmsBlocked(): void
    {
        $this->assertLocal();
        if (config('textbee.enabled')) {
            throw new RuntimeException('Stop SMS workers, set TEXTBEE_ENABLED=false, clear configuration, and restart workers before changing test data.');
        }
    }

    /** @return array<string, mixed> */
    public function recoverLock(bool $execute = false): array
    {
        $this->assertSmsBlocked();
        if (SurveillanceRun::where('status', 'Running')->where('created_at', '>', now()->subMinutes(10))->exists()) {
            throw new RuntimeException('A recent detection is still Running; do not recover its lock.');
        }
        if ($execute) {
            Cache::lock('syndromic-surveillance-detection')->forceRelease();
        }

        return ['dry_run' => ! $execute, 'message' => $execute ? 'Confirmed abandoned detector lock released.' : 'Stop every detector, surveillance worker, and scheduler before using --execute.'];
    }

    /** @return array<string, mixed> */
    public function prepare(bool $mixed = false): array
    {
        $this->assertSmsBlocked();
        if (SurveillanceAudit::where('action', self::ACTION)->get()->contains(fn ($audit): bool => ($audit->details['status'] ?? '') !== 'cleaned')) {
            throw new RuntimeException('An existing realtime batch is still present. Verify or explicitly clean it before preparing another.');
        }
        $settings = SurveillanceSetting::current();
        $end = CarbonImmutable::now('UTC')->startOfMinute();
        $earliest = $end->subWeeks((int) $settings['baseline_weeks'])->subHours((int) $settings['window_hours']);
        $categories = $this->categories()->filter(fn ($category): bool => $category->rules->first() !== null
            && $category->rules->first()->applies_from <= $earliest
            && $category->rules->first()->symptoms->where('is_active', true)->count() >= $category->rules->first()->minimum_matches)
            ->sortBy(fn ($category): string => (str_starts_with($category->name, 'SEW TEST ') ? '0' : '1').sprintf('%010d', $category->id))->take(5)->values();
        if ($categories->count() < 5) {
            throw new RuntimeException('Fewer than five existing active approved categories cover the configured historical periods. No data or rules were changed.');
        }
        if (! $settings['settings_reviewed'] || (int) $settings['window_hours'] !== 48) {
            throw new RuntimeException('The existing settings must already be reviewed and use a 48-hour window. They will not be changed by this fixture.');
        }
        $admin = User::where('role', 'Admin')->where('is_active', true)->firstOrFail();
        $doctor = User::where('role', 'Doctor')->where('is_active', true)->firstOrFail();
        $allApproved = $this->categories()->filter(fn ($category): bool => $category->rules->isNotEmpty());
        $neutral = Symptom::where('is_active', true)->get()->first(fn ($symptom): bool => $allApproved->every(fn ($category): bool => $category->rules->first()->minimum_matches > 1
            || ! $category->rules->first()->symptoms->contains('id', $symptom->id)));
        if ($neutral === null) {
            throw new RuntimeException('No existing neutral structured symptom is available for historical attendance.');
        }
        $targets = $categories->mapWithKeys(fn ($category, int $index): array => [$category->id => $mixed ? [9, 9, 12, 15, 18][$index] : 9])->all();
        $recentDistribution = $mixed ? $this->distribution($categories, $targets) : null;
        $previousUser = Auth::user();
        Auth::setUser($admin);
        try {
            $manifest = Cache::lock('surveillance-fixture-write', 3600)->block(5, function () use ($categories, $settings, $end, $admin, $doctor, $neutral, $mixed, $targets, $recentDistribution): array {
                return DB::transaction(function () use ($categories, $settings, $end, $admin, $doctor, $neutral, $mixed, $targets, $recentDistribution): array {
                    $batch = 'sewrt-'.Str::lower((string) Str::ulid());
                    $visits = [];
                    $number = 0;
                    $attendance = max(60, (int) $settings['minimum_attendance']);
                    $specimens = $categories->mapWithKeys(fn ($category): array => [$category->id => $category->rules->first()->symptoms
                        ->where('is_active', true)->take($category->rules->first()->minimum_matches)->pluck('id')->all()])->all();
                    for ($week = (int) $settings['baseline_weeks']; $week >= 1; $week--) {
                        $periodAttendance = $mixed ? max(70, $attendance) + ($week % 3) * 5 : $attendance;
                        $distribution = [];
                        foreach ($specimens as $symptoms) {
                            for ($case = 0; $case < ($mixed ? 1 + $week % 3 : 1); $case++) {
                                $distribution[] = $symptoms;
                            }
                        }
                        $headache = $categories->first(fn ($category): bool => $category->name === 'SEW TEST Background headache');
                        if ($headache !== null && ! $mixed) {
                            for ($index = 0; $index < (int) ceil($attendance * 0.4) - 2; $index++) {
                                $distribution[] = $specimens[$headache->id];
                            }
                        }
                        if ($mixed && $headache !== null) {
                            for ($case = 0; $case < 22 + $week % 3; $case++) {
                                $distribution[] = $specimens[$headache->id];
                            }
                        }
                        while (count($distribution) < $periodAttendance) {
                            $distribution[] = [$neutral->id];
                        }
                        foreach ($distribution as $index => $symptoms) {
                            $visits[] = $this->visit($end->subWeeks($week)->subHours(2)->subMinutes($index), $symptoms, $batch, ++$number, $admin, $doctor, withFamily: $mixed) + ['phase' => 'historical'];
                        }
                    }
                    foreach ($specimens as $categoryId => $symptoms) {
                        for ($case = 0; $case < ($recentDistribution[$categoryId] ?? 9); $case++) {
                            $visits[] = $this->visit($end->subHours(6)->subMinutes($number % 60), $symptoms, $batch, ++$number, $admin, $doctor, withFamily: $mixed)
                                + ['phase' => 'recent', 'category_id' => $categoryId];
                        }
                    }
                    $manifest = [
                        'batch' => $batch, 'status' => 'prepared', 'database' => DB::connection()->getDatabaseName(),
                        'anchor' => $end->toIso8601String(), 'category_ids' => $categories->modelKeys(), 'specimens' => $specimens,
                        'settings' => $settings, 'historical_consultations' => count(array_filter($visits, fn ($visit): bool => $visit['phase'] === 'historical')),
                        'recent_consultations' => count(array_filter($visits, fn ($visit): bool => $visit['phase'] === 'recent')), 'targets' => $targets, 'mixed' => $mixed, 'live_visits' => [], 'visits' => $visits,
                    ];
                    SurveillanceAudit::create(['actor_id' => $admin->getKey(), 'action' => self::ACTION, 'details' => $this->packManifest($manifest)]);

                    return $manifest;
                });
            });
            if ($mixed) {
                foreach ([3, 2, 1] as $weeksAgo) {
                    $replay = app(SurveillanceEngine::class)->run('console', $end->subWeeks($weeksAgo));
                    if ($replay->status !== 'Completed') {
                        throw new RuntimeException('Historical detection is busy; keep this batch and retry verification.');
                    }
                }
            }
            $run = app(SurveillanceEngine::class)->run('console');
            if ($run->status !== 'Completed') {
                throw new RuntimeException('Dataset was created, but detection is busy. Wait for the scheduled run and use verify.');
            }
            $audit = $this->audit($manifest['batch']);
            $manifest['initial_run_id'] = $run->id;
            $manifest['initial_summary'] = $this->summary($run, $manifest);
            $audit->update(['details' => $this->packManifest($manifest)]);

            return $this->verify($manifest['batch']);
        } finally {
            $previousUser === null ? Auth::forgetUser() : Auth::setUser($previousUser);
        }
    }

    /**
     * Account for legitimate cross-category matches without changing symptom rules.
     *
     * @param  Collection<int, SyndromeCategory>  $categories
     * @param  array<int, int>  $targets
     * @return array<int, int>
     */
    private function distribution(Collection $categories, array $targets): array
    {
        $specimens = $categories->map(fn ($category): array => $category->rules->first()->symptoms
            ->where('is_active', true)->take($category->rules->first()->minimum_matches)->pluck('id')->all());
        $matrix = $categories->map(function ($category) use ($specimens, $targets): array {
            $rule = $category->rules->first();
            $row = $specimens->map(fn (array $ids): int => count(array_intersect($ids, $rule->symptoms->modelKeys())) >= $rule->minimum_matches ? 1 : 0)->all();
            $row[] = $targets[$category->id];

            return $row;
        })->all();
        $size = count($matrix);
        for ($column = 0; $column < $size; $column++) {
            $pivot = $column;
            while ($pivot < $size && abs($matrix[$pivot][$column]) < 0.000001) {
                $pivot++;
            }
            if ($pivot === $size) {
                throw new RuntimeException('Existing symptom mappings cannot independently satisfy these targets. No records were generated.');
            }
            [$matrix[$column], $matrix[$pivot]] = [$matrix[$pivot], $matrix[$column]];
            $divisor = $matrix[$column][$column];
            for ($index = $column; $index <= $size; $index++) {
                $matrix[$column][$index] /= $divisor;
            }
            for ($row = 0; $row < $size; $row++) {
                if ($row === $column) {
                    continue;
                }
                $factor = $matrix[$row][$column];
                for ($index = $column; $index <= $size; $index++) {
                    $matrix[$row][$index] -= $factor * $matrix[$column][$index];
                }
            }
        }
        $counts = [];
        foreach ($categories as $index => $category) {
            $count = $matrix[$index][$size];
            if ($count < 0 || abs($count - round($count)) > 0.000001) {
                throw new RuntimeException('Existing overlapping mappings cannot achieve the requested integer counts. No records were generated.');
            }
            $counts[$category->id] = (int) round($count);
        }

        return $counts;
    }

    /** @param list<int> $symptomIds
     * @return array<string, mixed>
     */
    private function visit(CarbonImmutable $time, array $symptomIds, string $batch, int $number, User $admin, User $doctor, bool $live = false, bool $stage = false, bool $withFamily = false): array
    {
        $date = $time->setTimezone('Asia/Manila')->toDateString();
        $patient = PatientInformation::create([
            'first_name' => self::PREFIX, 'last_name' => $batch.'-'.$number, 'middle_name' => null,
            'birthdate' => $time->subYears(20 + $number % 40)->toDateString(), 'sex' => $number % 2 === 0 ? 'Female' : 'Male',
            'address' => 'FICTIONAL REALTIME '.$batch.' - Barangay Alabang, Muntinlupa City',
            'surveillance_residence' => 'Alabang', 'contact_number' => $withFamily ? '00000000000' : null, 'sms_consent' => false,
            'emergency_contact_first_name' => 'FICTIONAL Guardian', 'emergency_contact_last_name' => $batch.'-'.$number,
            'registration_date' => $date, 'status' => 'Active',
        ]);
        if ($withFamily) {
            $family = Household::create([
                'family_number' => 'FN-'.Str::ulid(), 'label' => 'SYNTHETIC '.$batch.' family '.$number,
                'address' => $patient->address, 'family_count' => 1, 'residency_years' => 5,
            ]);
            $family->update(['family_number' => 'FN-'.str_pad((string) $family->id, 4, '0', STR_PAD_LEFT)]);
            $patient->update(['household_id' => $family->id, 'household_relationship' => 'Head']);
            $patient->registrationProfile()->create(['prepared_by' => $admin->getKey(), 'pertinent_information' => 'FICTIONAL SOFTWARE TEST '.$batch]);
        }
        DB::table('queue_days')->insertOrIgnore(['queue_date' => $date, 'last_number' => 0]);
        $day = DB::table('queue_days')->where('queue_date', $date)->lockForUpdate()->first();
        $queueNumber = max($day->last_number, (int) Queue::whereDate('queue_date', $date)->max('queue_number')) + 1;
        DB::table('queue_days')->where('queue_date', $date)->update(['last_number' => $queueNumber]);
        $queue = Queue::create([
            'patient_id' => $patient->getKey(), 'queue_date' => $date, 'queue_number' => $queueNumber,
            'status' => $stage ? 'Ready for Consultation' : ($live ? 'In Consultation' : 'Completed'), 'assigned_by' => $admin->getKey(),
            'consulting_doctor_id' => $stage ? null : $doctor->getKey(), 'completed_at' => $live ? null : $time->addMinutes(5),
        ]);
        $queue->forceFill(['created_at' => $time, 'updated_at' => $time])->save();
        $vital = VitalSign::create([
            'patient_id' => $patient->getKey(), 'queue_id' => $queue->getKey(), 'recorded_by' => $doctor->getKey(),
            'blood_pressure' => '118/78', 'temperature' => 37.2, 'pulse_rate' => 82, 'respiratory_rate' => 18,
            'height' => 165, 'weight' => 60, 'oxygen_saturation' => 98, 'recorded_at' => $time,
        ]);
        $save = function () use ($patient, $queue, $vital, $doctor, $date, $time, $batch, $symptomIds): MedicalRecord {
            $record = MedicalRecord::create([
                'patient_id' => $patient->getKey(), 'queue_id' => $queue->getKey(), 'vital_signs_id' => $vital->getKey(),
                'handled_by' => $doctor->getKey(), 'consultation_date' => $date, 'encounter_at' => $time, 'created_at' => $time,
                'diagnosis' => 'FICTIONAL surveillance software assessment', 'chief_complaint' => 'FICTIONAL: '.Symptom::whereIn('id', $symptomIds)->pluck('name')->implode(', '),
                'assessment_notes' => 'Synthetic symptom presentation for software verification only; not a confirmed disease.',
                'treatment' => 'FICTIONAL TEST ONLY', 'consultation_notes' => 'SYNTHETIC SURVEILLANCE BATCH '.$batch,
            ]);
            $record->symptoms()->attach(Symptom::whereIn('id', $symptomIds)->pluck('name', 'id')->map(fn ($name): array => ['symptom_name' => $name])->all());

            return $record;
        };
        $record = $stage ? null : ($live ? app(QueueWorkflow::class)->saveMedicalRecord($queue->getKey(), $patient->getKey(), $vital->getKey(), $save) : $save());

        return ['patient_id' => $patient->getKey(), 'queue_id' => $queue->getKey(), 'vital_id' => $vital->getKey(),
            'record_id' => $record?->getKey(), 'symptom_ids' => $symptomIds, 'encounter_at' => $time->toIso8601String()];
    }

    private function audit(string $batch): SurveillanceAudit
    {
        if (preg_match('/^[a-z0-9-]{5,70}$/', $batch) !== 1) {
            throw new RuntimeException('Use an exact fixture batch token.');
        }
        $audit = SurveillanceAudit::where('action', self::ACTION)->get()->first(fn ($audit): bool => ($audit->details['batch'] ?? null) === $batch);
        if ($audit === null || ($audit->details['database'] ?? '') !== DB::connection()->getDatabaseName()) {
            throw new RuntimeException('No matching fixture manifest exists in this database.');
        }

        return $audit;
    }

    /** @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private function packManifest(array $manifest): array
    {
        $manifest['visits_gzip_base64'] = base64_encode(gzencode(json_encode($manifest['visits'], JSON_THROW_ON_ERROR), 9));
        unset($manifest['visits']);

        return $manifest;
    }

    /** @return array<string, mixed> */
    private function readManifest(SurveillanceAudit $audit): array
    {
        $manifest = $audit->details;
        if (isset($manifest['visits_gzip_base64'])) {
            $compressed = base64_decode($manifest['visits_gzip_base64'], true);
            $json = $compressed === false ? false : gzdecode($compressed);
            if ($json === false) {
                throw new RuntimeException('Fixture manifest is damaged. No test data was changed.');
            }
            $manifest['visits'] = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            unset($manifest['visits_gzip_base64']);
        }

        return $manifest;
    }

    /** @param array<string, mixed> $manifest
     * @return array<int, array<string, mixed>>
     */
    private function summary(SurveillanceRun $run, array $manifest): array
    {
        $recordIds = collect($manifest['visits'])->pluck('record_id');

        return $run->results()->whereIn('syndrome_category_id', $manifest['category_ids'])->with('cases')->get()->map(fn ($result): array => [
            'category_id' => $result->syndrome_category_id, 'syndrome' => $result->syndrome_name,
            'expected_test_cases' => $manifest['targets'][$result->syndrome_category_id] ?? 9, 'actual_count' => $result->observed,
            'batch_case_count' => $result->cases->whereIn('medical_record_id', $recordIds)->count(),
            'verification' => $result->cases->whereIn('medical_record_id', $recordIds)->count() === ($manifest['targets'][$result->syndrome_category_id] ?? 9) ? 'Pass' : 'Fail',
            'minimum_cases' => $result->calculation['minimum_case_threshold'], 'expected_baseline' => $result->expected,
            'model' => $result->model, 'adjusted_probability' => $result->adjusted_probability, 'outcome' => $result->outcome,
            'baseline_periods' => count($result->calculation['baseline_periods']), 'coverage' => $result->calculation['current_coverage'],
        ])->all();
    }

    /** @return array<string, mixed> */
    public function verify(string $batch): array
    {
        $this->assertLocal();
        $audit = $this->audit($batch);
        $manifest = $this->readManifest($audit);
        $changed = false;
        foreach ($manifest['visits'] as $index => $visit) {
            if ($visit['phase'] === 'pending') {
                $record = MedicalRecord::where('queue_id', $visit['queue_id'])->where('patient_id', $visit['patient_id'])
                    ->where(fn ($query) => $query->where('consultation_notes', 'SYNTHETIC SURVEILLANCE BATCH '.$batch)
                        ->orWhere('chief_complaint', 'SYNTHETIC SURVEILLANCE BATCH '.$batch))->first();
                if ($record !== null) {
                    $visit['record_id'] = $record->getKey();
                    $visit['phase'] = 'live';
                    $manifest['visits'][$index] = $visit;
                    $manifest['live_visits'][] = $visit;
                    $changed = true;
                }
            }
        }
        if ($changed) {
            $audit->update(['details' => $this->packManifest($manifest)]);
        }
        $run = SurveillanceRun::where('status', 'Completed')->where('is_replay', false)->latest('window_end')->latest('id')->firstOrFail();
        $currentCases = $run->results()->whereIn('syndrome_category_id', $manifest['category_ids'])->with('cases')->get()->flatMap->cases;
        $historicalRecordIds = collect($manifest['visits'])->where('phase', 'historical')->pluck('record_id');
        $patientIdsByRecord = MedicalRecord::whereIn('medical_record_id', $currentCases->pluck('medical_record_id'))->pluck('patient_id', 'medical_record_id');

        return [
            'batch' => $batch, 'status' => $manifest['status'], 'synthetic_patients' => count($manifest['visits']),
            'historical_consultations' => $manifest['historical_consultations'], 'recent_consultations' => $manifest['recent_consultations'],
            'live_consultations' => count($manifest['live_visits']), 'initial_run_id' => $manifest['initial_run_id'] ?? null,
            'generated_vital_signs' => VitalSign::whereIn('patient_id', collect($manifest['visits'])->pluck('patient_id'))->count(),
            'completed_queues' => Queue::whereIn('queue_id', collect($manifest['visits'])->pluck('queue_id'))->where('status', 'Completed')->count(),
            'patients_with_family' => PatientInformation::whereIn('patient_id', collect($manifest['visits'])->pluck('patient_id'))->whereNotNull('household_id')->count(),
            'initial_summary' => $manifest['initial_summary'] ?? null, 'latest_run_id' => $run->id, 'latest_source' => $run->source,
            'detection_timestamp' => $run->finished_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'window_start' => $run->window_start->setTimezone('Asia/Manila')->toIso8601String(), 'window_end' => $run->window_end->setTimezone('Asia/Manila')->toIso8601String(),
            'summary' => $this->summary($run, $manifest), 'live_visits' => $manifest['live_visits'],
            'verification_checks' => [
                'historical_cases_in_current_window' => $currentCases->whereIn('medical_record_id', $historicalRecordIds)->count(),
                'cases_outside_saved_window' => $currentCases->filter(fn ($case): bool => $case->occurred_at->lt($run->window_start) || $case->occurred_at->gte($run->window_end))->count(),
                'duplicate_patient_syndrome_episodes' => $currentCases->groupBy(fn ($case): string => $case->syndrome_category_id.':'.($patientIdsByRecord[$case->medical_record_id] ?? 'missing'))
                    ->sum(fn ($episodes): int => max(0, $episodes->count() - 1)),
            ],
            'detection_workflow' => 'scheduled',
            'alerts' => SurveillanceAlert::whereIn('syndrome_category_id', $manifest['category_ids'])
                ->where('detected_at', '>=', $audit->created_at)->get()->map(fn ($alert): array => [
                    'id' => $alert->id, 'syndrome_category_id' => $alert->syndrome_category_id, 'status' => $alert->status,
                    'statistical_outcome' => $alert->result?->outcome, 'sms_status' => $alert->sms_status,
                    'sms_attempts' => $alert->sms_notification['attempts'] ?? 0,
                    'sms_outcome' => $alert->sms_notification['outcome'] ?? null,
                ])->all(),
            'preserved_configuration_fingerprints' => collect(['users', 'syndrome_categories', 'syndrome_rule_versions', 'syndrome_rule_symptoms', 'symptoms', 'surveillance_settings'])
                ->mapWithKeys(fn (string $table): array => [$table => hash('sha256', ($table === 'users'
                    ? DB::table($table)->whereNotIn('user_id', $manifest['browser_user_ids'] ?? [])->get()
                    : DB::table($table)->get())->toJson())])->all(),
            'sms_provider_enabled' => (bool) config('textbee.enabled'),
        ];
    }

    /** @return array<string, mixed> */
    public function dashboard(): array
    {
        $this->assertLocal();
        $previousUser = Auth::user();
        Auth::setUser(User::where('role', 'Admin')->where('is_active', true)->firstOrFail());
        try {
            $component = app(SyndromicSurveillance::class);
            $component->mount();
            $data = $component->render()->getData();
            if (! view()->shared('errors')) {
                view()->share('errors', new ViewErrorBag);
            }
            $html = app('livewire')->mount(SyndromicSurveillance::class);

            return [
                'latest_run_id' => $data['latest']?->id,
                'active_alerts' => $data['activeAlerts'],
                'charts' => $data['overviewCharts'],
                'server_rendered' => str_contains($html, 'Case pattern over time') && str_contains($html, 'surveillanceCharts('),
                'refresh' => str_contains($html, 'wire:poll.60s') ? 'Existing 60-second polling' : 'Check current view',
                'browser_verified' => false,
            ];
        } finally {
            $previousUser === null ? Auth::forgetUser() : Auth::setUser($previousUser);
        }
    }

    /** @return array<string, mixed> */
    public function live(string $batch, int $categoryId, bool $stage = false): array
    {
        $this->assertSmsBlocked();
        $previousUser = Auth::user();
        $doctor = User::where('role', 'Doctor')->where('is_active', true)->firstOrFail();
        $admin = User::where('role', 'Admin')->where('is_active', true)->firstOrFail();
        Auth::setUser($doctor);
        try {
            return Cache::lock('surveillance-fixture-write', 60)->block(5, function () use ($batch, $categoryId, $doctor, $admin, $stage): array {
                return DB::transaction(function () use ($batch, $categoryId, $doctor, $admin, $stage): array {
                    $audit = $this->audit($batch);
                    $manifest = $this->readManifest($audit);
                    if ($manifest['status'] === 'cleaned' || ! isset($manifest['specimens'][$categoryId])) {
                        throw new RuntimeException('Choose an existing category from an active batch.');
                    }
                    $visit = $this->visit(CarbonImmutable::now('UTC')->subMinute(), $manifest['specimens'][$categoryId], $batch,
                        count($manifest['visits']) + 1, $admin, $doctor, live: true, stage: $stage) + ['phase' => $stage ? 'pending' : 'live', 'category_id' => $categoryId];
                    $manifest['visits'][] = $visit;
                    if (! $stage) {
                        $manifest['live_visits'][] = $visit;
                    }
                    $audit->update(['details' => $this->packManifest($manifest)]);

                    return ['batch' => $batch, 'saved_consultation' => $visit,
                        'message' => $stage ? 'Synthetic patient and vitals staged. Complete this queue consultation through the normal Doctor UI. Use consultation notes: SYNTHETIC SURVEILLANCE BATCH '.$batch
                            : 'Saved and classified through QueueWorkflow. Wait for the configured scheduled detection interval, then verify.'];
                });
            });
        } finally {
            $previousUser === null ? Auth::forgetUser() : Auth::setUser($previousUser);
        }
    }

    /** @return array<string, mixed> */
    public function cleanup(string $batch, bool $execute = false, bool $legacy = false, bool $preserveAccounts = false): array
    {
        $this->assertLocal();
        if ($execute) {
            $this->assertSmsBlocked();
        }
        if (! $legacy && $batch === '') {
            throw new RuntimeException('Cleanup requires an exact batch token or --legacy.');
        }
        $manifest = $legacy ? [] : $this->readManifest($this->audit($batch));
        $patientIds = $legacy ? $this->legacyPatients() : collect($manifest['visits'])->pluck('patient_id')->unique()->values();
        $expectedContact = ($manifest['mixed'] ?? false) ? '00000000000' : null;
        if ($patientIds->isEmpty()) {
            return ['dry_run' => ! $execute, 'patients' => 0, 'message' => 'No matching test patients remain.'];
        }
        $patients = PatientInformation::whereIn('patient_id', $patientIds)->get();
        if ($patients->count() !== $patientIds->count() || (! $legacy && $patients->contains(fn ($patient): bool => $patient->first_name !== self::PREFIX
            || $patient->address !== 'FICTIONAL REALTIME '.$batch.' - Barangay Alabang, Muntinlupa City' || $patient->contact_number !== $expectedContact || $patient->sms_consent))) {
            throw new RuntimeException('Test identity changed or a manifest contains unmarked patient IDs. Cleanup refused.');
        }
        $recordIds = MedicalRecord::whereIn('patient_id', $patientIds)->pluck('medical_record_id');
        $queueIds = Queue::whereIn('patient_id', $patientIds)->pluck('queue_id');
        $vitalIds = VitalSign::whereIn('patient_id', $patientIds)->pluck('vital_id');
        if (MedicalRecord::whereNotIn('patient_id', $patientIds)->where(fn ($query) => $query->whereIn('queue_id', $queueIds)->orWhereIn('vital_signs_id', $vitalIds))->exists()
            || DB::table('follow_ups')->whereNotIn('patient_id', $patientIds)->whereIn('medical_record_id', $recordIds)->exists()) {
            throw new RuntimeException('A genuine record references fixture visit data. Cleanup refused.');
        }
        $householdIds = $patients->pluck('household_id')->filter()->unique();
        $householdIds = Household::whereIn('id', $householdIds)->where('label', 'like', 'SYNTHETIC '.$batch.' family %')
            ->whereDoesntHave('members', fn ($query) => $query->whereNotIn('patient_id', $patientIds))->pluck('id');
        $classificationIds = SurveillanceClassification::whereIn('medical_record_id', $recordIds)->pluck('id');
        $alertIds = SurveillanceAlert::select('id', 'surveillance_result_id', 'snapshot')->with(['result' => fn ($query) => $query->select('id'), 'result.cases'])->get()->filter(function ($alert) use ($classificationIds): bool {
            $keys = $alert->result?->cases->modelKeys() ?: ($alert->snapshot['case_ids'] ?? []);

            return $keys !== [] && collect($keys)->diff($classificationIds)->isEmpty();
        })->modelKeys();
        $pureResults = [];
        $mixedResults = 0;
        SurveillanceResult::query()->chunkById(5, function ($results) use ($recordIds, &$pureResults, &$mixedResults): void {
            foreach ($results as $result) {
                $ids = collect($result->calculation['classification_evidence'] ?? [])->pluck('medical_record_id')
                    ->merge($result->calculation['current_attendance_record_ids'] ?? [])
                    ->merge(collect($result->calculation['baseline_periods'] ?? [])->pluck('attendance_record_ids')->flatten())->unique();
                if ($ids->isNotEmpty() && $ids->diff($recordIds)->isEmpty()) {
                    $pureResults[] = $result->id;
                } elseif ($ids->intersect($recordIds)->isNotEmpty()) {
                    $mixedResults++;
                }
            }
        });
        $resultIds = SurveillanceResult::whereIn('id', $pureResults)->whereNotIn('id', SurveillanceAlert::whereNotIn('id', $alertIds)
            ->whereNotNull('surveillance_result_id')->select('surveillance_result_id'))->pluck('id');
        $runCandidates = SurveillanceResult::whereIn('id', $resultIds)->pluck('surveillance_run_id')->unique();
        $runIds = SurveillanceRun::whereIn('id', $runCandidates)->whereDoesntHave('results', fn ($query) => $query->whereNotIn('id', $resultIds))->pluck('id');
        $followUpIds = DB::table('follow_ups')->whereIn('patient_id', $patientIds)->pluck('id');
        $queries = [
            ['surveillance_alert_reviews', 'surveillance_alert_id', $alertIds], ['surveillance_alerts', 'id', $alertIds],
            ['surveillance_result_cases', 'surveillance_classification_id', $classificationIds],
            ['surveillance_result_cases', 'surveillance_result_id', $resultIds], ['surveillance_results', 'id', $resultIds], ['surveillance_runs', 'id', $runIds],
            ['surveillance_classifications', 'id', $classificationIds], ['medical_record_symptoms', 'medical_record_id', $recordIds],
            ['follow_up_messages', 'follow_up_id', $followUpIds], ['follow_up_events', 'follow_up_id', $followUpIds], ['follow_ups', 'id', $followUpIds],
            ['medical_record_addendums', 'patient_id', $patientIds], ['clinical_record_audits', 'patient_id', $patientIds],
            ['patient_profile_audits', 'patient_id', $patientIds], ['patient_conditions', 'patient_id', $patientIds],
            ['immunization_doses', 'patient_id', $patientIds], ['patient_profiles', 'patient_id', $patientIds],
            ['surveillance_intakes', 'patient_id', $patientIds], ['medical_records', 'medical_record_id', $recordIds],
            ['vital_signs', 'vital_id', $vitalIds], ['queues', 'queue_id', $queueIds], ['patient_information', 'patient_id', $patientIds], ['households', 'id', $householdIds],
        ];
        $plan = ['batch' => $legacy ? 'legacy-SEW-TEST' : $batch, 'dry_run' => ! $execute,
            'households' => $householdIds->count(), 'vital_signs' => $vitalIds->count(), 'queues' => $queueIds->count(), 'runs' => $runIds->count(),
            'classifications' => $classificationIds->count(), 'patients' => $patientIds->count(), 'consultations' => $recordIds->count(), 'test_alerts' => count($alertIds),
            'pure_test_results' => $resultIds->count(), 'preserved_mixed_results' => $mixedResults, 'preserve_test_accounts' => $preserveAccounts,
            'retained' => 'All users, syndrome categories, rules, symptoms, settings, queue numbering, generic audit logs, and mixed historical snapshots.'];
        if (! $execute) {
            return $plan;
        }

        return Cache::lock('surveillance-fixture-write', 3600)->block(5, function () use ($queries, $plan, $patientIds, $alertIds, $legacy, $batch, $preserveAccounts): array {
            return Cache::lock('syndromic-surveillance-detection', 3600)->block(5, function () use ($queries, $plan, $patientIds, $alertIds, $legacy, $batch, $preserveAccounts): array {
                return DB::transaction(function () use ($queries, $plan, $patientIds, $alertIds, $legacy, $batch, $preserveAccounts): array {
                    PatientInformation::whereIn('patient_id', $patientIds)->lockForUpdate()->get();
                    $backupPath = $this->backup($queries, $plan, $legacy ? 'legacy' : $batch);
                    foreach (['jobs', 'failed_jobs'] as $table) {
                        DB::table($table)->orderBy('id')->chunkById(100, function ($jobs) use ($table, $alertIds): void {
                            foreach ($jobs as $job) {
                                $payload = json_decode($job->payload, true);
                                $name = $payload['data']['commandName'] ?? '';
                                $command = $payload['data']['command'] ?? '';
                                $field = match ($name) {
                                    SendSurveillanceSms::class, RefreshSurveillanceSms::class, GenerateAlertExplanation::class => ['alertId', $alertIds],
                                    default => null,
                                };
                                if ($field !== null && preg_match('/s:\d+:"'.$field[0].'";i:(\d+);/', $command, $match)
                                    && in_array((int) $match[1], (array) ($field[1] instanceof Collection ? $field[1]->all() : $field[1]), true)) {
                                    DB::table($table)->where('id', $job->id)->delete();
                                }
                            }
                        });
                    }
                    foreach ($queries as [$table, $column, $ids]) {
                        if (Schema::hasTable($table) && count($ids) > 0) {
                            DB::table($table)->whereIn($column, $ids)->delete();
                        }
                    }
                    if (! $legacy) {
                        $audit = $this->audit($batch);
                        $manifest = $this->readManifest($audit);
                        $manifest['status'] = 'cleaned';
                        $manifest['cleanup_backup'] = $backupPath;
                        if (! $preserveAccounts) {
                            User::whereIn('user_id', $manifest['browser_user_ids'] ?? [])->where('first_name', self::PREFIX)
                                ->where('email', 'like', $batch.'-%@example.test')->update(['is_active' => false]);
                        }
                        $audit->update(['details' => $this->packManifest($manifest)]);
                    }

                    return $plan + ['backup' => $backupPath, 'message' => 'Only marked test rows and their dependent rows were removed. Run surveillance:detect to reconcile saved current counts while SMS is blocked.'];
                });
            });
        });
    }

    /**
     * @param  list<array{0: string, 1: string, 2: mixed}>  $queries
     * @param  array<string, mixed>  $plan
     */
    private function backup(array $queries, array $plan, string $batch): string
    {
        $path = storage_path('app/private/surveillance-fixture-backup-'.$batch.'-'.Str::ulid().'.json');
        File::ensureDirectoryExists(dirname($path));
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Could not create cleanup backup. No rows were deleted.');
        }
        $write = static function (string $text) use ($stream): void {
            if (fwrite($stream, $text) !== strlen($text)) {
                throw new RuntimeException('Cleanup backup could not be completed. No rows were deleted.');
            }
        };
        try {
            $write('{"database":'.json_encode(DB::connection()->getDatabaseName(), JSON_THROW_ON_ERROR).',"plan":'.json_encode($plan, JSON_THROW_ON_ERROR).',"tables":[');
            $firstTable = true;
            foreach ($queries as [$table, $column, $ids]) {
                if (! Schema::hasTable($table) || count($ids) === 0) {
                    continue;
                }
                $write(($firstTable ? '' : ',').'{"table":'.json_encode($table, JSON_THROW_ON_ERROR).',"rows":[');
                $firstTable = false;
                $firstRow = true;
                foreach (DB::table($table)->whereIn($column, $ids)->orderBy($column)->lazy(5) as $row) {
                    $write(($firstRow ? '' : ',').json_encode($row, JSON_THROW_ON_ERROR));
                    $firstRow = false;
                }
                $write(']}');
            }
            $write(']}');
        } finally {
            fclose($stream);
        }

        return $path;
    }

    /**
     * Creates only the temporary local browser-test accounts explicitly approved
     * by the operator. Existing accounts and passwords are never changed.
     *
     * @return array<string, mixed>
     */
    public function browserAccounts(string $batch): array
    {
        $this->assertSmsBlocked();
        $audit = $this->audit($batch);
        $manifest = $this->readManifest($audit);
        $path = storage_path('app/private/surveillance-realtime-'.$batch.'-credentials.json');
        if (File::exists($path)) {
            return ['credentials_file' => $path, 'message' => 'Existing temporary test credentials retained; no password changed.'];
        }
        if ($manifest['status'] === 'cleaned') {
            throw new RuntimeException('This batch was cleaned.');
        }
        $accounts = DB::transaction(function () use ($batch, &$manifest, $audit): array {
            $accounts = [];
            foreach (['admin' => 'Admin', 'doctor' => 'Doctor'] as $key => $role) {
                $password = Str::password(32);
                $user = User::forceCreate([
                    'name' => self::PREFIX.' '.ucfirst($key), 'first_name' => self::PREFIX, 'last_name' => ucfirst($key),
                    'username' => $batch.'-'.$key, 'email' => $batch.'-'.$key.'@example.test', 'role' => $role,
                    'password' => $password, 'is_active' => true, 'email_verified_at' => now(),
                ]);
                $accounts[$key] = ['user_id' => $user->getKey(), 'email' => $user->email, 'password' => $password, 'role' => $role];
            }
            $manifest['browser_user_ids'] = array_column($accounts, 'user_id');
            $audit->update(['details' => $this->packManifest($manifest)]);

            return $accounts;
        });
        File::put($path, json_encode($accounts, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return ['credentials_file' => $path, 'message' => 'Two approved temporary local test accounts created; existing users and passwords were preserved.'];
    }
}

<?php

use App\Livewire\ConsultationRecords;
use App\Livewire\MedicalRecordsForm;
use App\Livewire\MedicalRecordsTable;
use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEngine;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DiagnosisSeeder;
use Database\Seeders\MedicalRecordSeeder;
use Database\Seeders\PatientInformationSeeder;
use Database\Seeders\QueueSeeder;
use Database\Seeders\SymptomSeeder;
use Database\Seeders\SyndromeCategorySeeder;
use Database\Seeders\UserSeeder;
use Database\Seeders\VitalSignsSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('seeds 25 completed general checkups through every queue stage with matching encounter records', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10T16:05:00Z'));
    $transitions = [];
    Queue::updated(function (Queue $queue) use (&$transitions): void {
        if ($queue->wasChanged('status')) {
            $transitions[$queue->getKey()][] = $queue->status;
        }
        if ($queue->status === 'Completed') {
            expect($queue->vitalSign()->exists())->toBeTrue()->and($queue->medicalRecord()->exists())->toBeTrue();
        }
    });
    $this->seed(DatabaseSeeder::class);

    expect(User::count())->toBe(3)->and(PatientInformation::count())->toBe(25)
        ->and(Queue::count())->toBe(25)->and(VitalSign::count())->toBe(25)->and(MedicalRecord::count())->toBe(25)
        ->and(Auth::user())->toBeNull()->and(DB::select('PRAGMA foreign_key_check'))->toBe([]);
    $staff = User::where('email', 'staff@gmail.com')->sole();
    $doctor = User::where('email', 'doctor@gmail.com')->sole();
    expect(DB::table('queue_days')->sole()->last_number)->toBe(25)
        ->and(Queue::orderBy('queue_number')->pluck('queue_number')->all())->toBe(range(1, 25));

    foreach (PatientInformation::with(['queues.vitalSign', 'queues.medicalRecord.symptoms'])->get() as $patient) {
        expect($patient->queues)->toHaveCount(1);
        $queue = $patient->queues->sole();
        $vital = $queue->vitalSign;
        $record = $queue->medicalRecord;
        expect($transitions[$queue->getKey()])->toBe(['Called', 'Vital Signs', 'Ready for Consultation', 'In Consultation', 'Completed'])
            ->and($queue->service)->toBe(Queue::CONSULTATION_SERVICE)->and($queue->status)->toBe('Completed')
            ->and($queue->queue_date->toDateString())->toBe('2026-12-11')
            ->and($queue->assigned_by)->toBe($staff->getKey())->and($queue->consulting_doctor_id)->toBe($doctor->getKey())
            ->and($queue->called_at)->not->toBeNull()->and($queue->completed_at)->not->toBeNull()
            ->and($vital->patient_id)->toBe($patient->getKey())->and($vital->recorded_by)->toBe($staff->getKey())
            ->and((float) $vital->bmi)->toBe(round($vital->weight / (($vital->height / 100) ** 2), 2))
            ->and($record->patient_id)->toBe($patient->getKey())->and($record->queue_id)->toBe($queue->getKey())
            ->and($record->vital_signs_id)->toBe($vital->getKey())->and($record->handled_by)->toBe($doctor->getKey())
            ->and($record->consultation_date->toDateString())->toBe($queue->queue_date->toDateString())
            ->and($record->encounter_at->equalTo($queue->created_at))->toBeTrue()
            ->and($queue->created_at->lessThanOrEqualTo($queue->called_at))->toBeTrue()
            ->and($queue->called_at->lessThanOrEqualTo($vital->recorded_at))->toBeTrue()
            ->and($vital->recorded_at->lessThanOrEqualTo($record->created_at))->toBeTrue()
            ->and($record->created_at->lessThanOrEqualTo($queue->completed_at))->toBeTrue()
            ->and($record->chief_complaint)->not->toBeEmpty()->and($record->physical_examination)->not->toBeEmpty()
            ->and($record->assessment_notes)->not->toBeEmpty()->and($record->follow_up_instructions)->not->toBeEmpty();
        expect($record->primaryDiagnosis->name)->toBe($record->diagnosis);
        foreach ($record->symptoms as $symptom) {
            expect($symptom->pivot->symptom_name)->toBe($symptom->name);
        }
    }
    expect(DB::table('clinical_record_audits')->where('action', 'vital-signs-recorded')->where('user_id', $staff->getKey())->count())->toBe(25)
        ->and(DB::table('clinical_record_audits')->where('action', 'consultation-completed')->where('user_id', $doctor->getKey())->count())->toBe(25)
        ->and(DB::table('prenatal_records')->count())->toBe(0)->and(DB::table('vaccine_records')->count())->toBe(0);
});

it('shows every seeded consultation in general checkup records and patient medical history', function () {
    $this->seed(DatabaseSeeder::class);
    $doctor = User::where('email', 'doctor@gmail.com')->sole();
    $listing = Livewire::actingAs($doctor)->test(MedicalRecordsTable::class)->set('service', Queue::CONSULTATION_SERVICE);
    expect($listing->get('patients')->total())->toBe(25);
    $records = Livewire::test(ConsultationRecords::class)->set('perPage', 25);
    expect($records->get('records')->total())->toBe(25);
    $workspace = Livewire::test(MedicalRecordsForm::class);
    expect($workspace->get('consultationQueue'))->toHaveCount(0)->and($workspace->get('activeConsultations'))->toHaveCount(0);
    foreach (MedicalRecord::with('patient')->get() as $record) {
        $records->call('viewDetails', $record->getKey())->assertSee($record->chief_complaint)->assertSee($record->diagnosis);
        $this->get(route('medical-records.show', ['record' => $record->patient_id]))
            ->assertOk()->assertSee($record->chief_complaint)->assertSee($record->diagnosis)->assertSee('General Check-up');
    }
});

it('continues the existing daily sequence and preserves unrelated visits', function () {
    $date = now('Asia/Manila')->toDateString();
    $existing = Queue::factory()->create(['queue_number' => 42]);
    DB::table('queue_days')->where('queue_date', $date)->update(['last_number' => 100]);
    $before = $existing->refresh()->getAttributes();
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $previousUser = Auth::user();
    $this->seed(DatabaseSeeder::class);
    expect($existing->fresh()->getAttributes())->toBe($before)
        ->and(Queue::where('queue_id', '!=', $existing->getKey())->orderBy('queue_number')->pluck('queue_number')->all())->toBe(range(101, 125))
        ->and(DB::table('queue_days')->where('queue_date', $date)->value('last_number'))->toBe(125)
        ->and(Auth::id())->toBe($previousUser->getKey());
    $this->seed(DatabaseSeeder::class);
    expect(Queue::count())->toBe(26)->and(DB::table('queue_days')->where('queue_date', $date)->value('last_number'))->toBe(125);
});

it('uses the intended queue assessment even when the patient has a newer standalone assessment', function () {
    $this->seed([UserSeeder::class, PatientInformationSeeder::class, DiagnosisSeeder::class, SymptomSeeder::class, SyndromeCategorySeeder::class, QueueSeeder::class, VitalSignsSeeder::class]);
    $patient = PatientInformation::firstOrFail();
    $queue = $patient->queues()->sole();
    $visitVital = $queue->vitalSign()->sole();
    $standalone = VitalSign::create([
        'patient_id' => $patient->getKey(), 'recorded_by' => User::where('email', 'staff@gmail.com')->sole()->getKey(),
        'recorded_at' => now()->addMinute(), 'blood_pressure' => '150/95',
    ]);
    $this->seed(MedicalRecordSeeder::class);
    expect($queue->fresh()->status)->toBe('Completed')
        ->and($queue->medicalRecord()->sole()->vital_signs_id)->toBe($visitVital->getKey())
        ->and($standalone->fresh()->queue_id)->toBeNull();
    $this->seed([QueueSeeder::class, VitalSignsSeeder::class, MedicalRecordSeeder::class]);
    expect(Queue::count())->toBe(25)->and(VitalSign::count())->toBe(26)->and(MedicalRecord::count())->toBe(25);
});

it('rolls back all integrated seed data and restores context when consultation creation fails', function () {
    config(['textbee.enabled' => true]);
    $previousMailer = config('mail.default');
    MedicalRecord::creating(function (): void {
        throw new RuntimeException('Simulated consultation failure');
    });
    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class, 'Simulated consultation failure');
    foreach (['users', 'patient_information', 'households', 'patient_profiles', 'queues', 'queue_days', 'vital_signs', 'medical_records', 'clinical_record_audits'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    expect(Auth::user())->toBeNull()->and(config('textbee.enabled'))->toBeTrue()->and(config('mail.default'))->toBe($previousMailer);
});

it('respects a conflicting active service queue instead of making another active visit', function () {
    $this->seed([UserSeeder::class, PatientInformationSeeder::class]);
    $patient = PatientInformation::firstOrFail();
    Queue::factory()->create(['patient_id' => $patient->getKey(), 'service' => 'Vaccine']);
    expect(fn () => $this->seed(QueueSeeder::class))->toThrow(ValidationException::class);
    expect(Queue::count())->toBe(1)->and(VitalSign::count())->toBe(0)->and(MedicalRecord::count())->toBe(0);
});

it('rejects clinical development seeders in production before writing', function (string $seeder) {
    app()->detectEnvironment(fn (): string => 'production');
    try {
        expect(fn () => app($seeder)->run())->toThrow(RuntimeException::class, 'local or testing');
        expect(Queue::count())->toBe(0)->and(VitalSign::count())->toBe(0)->and(MedicalRecord::count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
})->with([QueueSeeder::class, VitalSignsSeeder::class, MedicalRecordSeeder::class]);

it('distributes structured symptoms across ten draft definitions with five nonmatching controls', function () {
    $this->seed(DatabaseSeeder::class);
    $presentations = [
        'Dengue-like Syndrome' => ['Fever', 'Severe headache', 'Pain behind the eyes', 'Muscle pain', 'Joint pain'],
        'Acute Respiratory Infection (ARI)' => ['Cough', 'Sore Throat', 'Runny nose', 'Nasal congestion'],
        'Influenza-like Illness (ILI)' => ['Fever', 'Cough', 'Sore Throat', 'Chills', 'Muscle pain', 'Fatigue'],
        'Acute Gastroenteritis (AGE)' => ['Diarrhea', 'Vomiting', 'Nausea', 'Abdominal pain'],
        'Measles-like Syndrome' => ['Fever', 'Rash', 'Cough', 'Runny nose', 'Red eyes'],
        'Chickenpox-like Syndrome' => ['Fever', 'Itchy skin', 'Skin blisters', 'Fluid-filled rash'],
        'Leptospirosis-like Syndrome' => ['Fever', 'Muscle pain', 'Calf tenderness', 'Red eyes'],
        'Urinary Tract Infection (UTI) Syndrome' => ['Painful urination', 'Frequent urination', 'Urgent urination', 'Lower abdominal pain', 'Cloudy urine'],
        'Acute Febrile Illness (AFI)' => ['Fever', 'Chills', 'Headache', 'Fatigue', 'Weakness'],
        'Skin and Soft Tissue Infection (SSTI)' => ['Skin redness', 'Skin swelling', 'Skin warmth', 'Skin pain'],
    ];
    $records = MedicalRecord::with('symptoms', 'vitalSign')->orderBy('patient_id')->get();
    expect($records)->toHaveCount(25)->and(SyndromeCategory::count())->toBe(10)
        ->and(SyndromeRuleVersion::count())->toBe(10)->and(Symptom::count())->toBe(40);
    foreach (array_keys($presentations) as $index => $name) {
        $category = SyndromeCategory::where('name', $name)->sole();
        $rule = $category->rules()->sole();
        expect($category->is_active)->toBeFalse()->and($rule->approved_at)->toBeNull()
            ->and($rule->approved_by)->toBeNull()->and($rule->minimum_matches)->toBe(1);
        foreach ($records->slice($index * 2, 2) as $record) {
            expect($record->symptoms->pluck('name')->all())->toEqualCanonicalizing($presentations[$name])
                ->and(array_diff($record->symptoms->modelKeys(), $rule->symptoms->modelKeys()))->toBe([]);
            if ($record->symptoms->contains('name', 'Fever')) {
                expect($record->chief_complaint)->toContain('reported at home; afebrile')
                    ->and((float) $record->vitalSign->temperature)->toBeLessThan(38);
            }
            foreach ($record->symptoms as $symptom) {
                expect($symptom->pivot->symptom_name)->toBe($symptom->name);
            }
        }
    }
    $mappedIds = DB::table('syndrome_rule_symptoms')->pluck('symptom_id')->unique()->all();
    foreach ($records->slice(20) as $control) {
        expect(array_intersect($mappedIds, $control->symptoms->modelKeys()))->toBe([])
            ->and($control->chief_complaint)->not->toBeEmpty();
    }
    expect($records->slice(20)->pluck('diagnosis')->countBy()->all())->toBe([
        'Muscle strain' => 2, 'Seasonal allergies' => 2, 'Hypertension' => 1,
    ]);
    foreach (['surveillance_runs', 'surveillance_classifications', 'surveillance_results', 'surveillance_alerts', 'surveillance_events'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('classifies the intended presentations only after explicit test approval and preserves the engine eligibility gate', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11T06:00:00Z'));
    $this->seed(DatabaseSeeder::class);
    $records = MedicalRecord::with('symptoms', 'queue', 'vitalSign')->orderBy('patient_id')->get();
    $diagnoses = $records->pluck('diagnosis', 'medical_record_id')->all();
    $classifier = app(SyndromeClassifier::class);
    foreach ($records as $record) {
        expect($classifier->isValid($record))->toBeTrue()->and($classifier->classify($record))->toBeEmpty()
            ->and(app(SurveillanceEligibility::class)->decision($record)['reason'])->toBe('explicit_synthetic_source');
    }
    $this->actingAs(User::where('email', 'admin@gmail.com')->sole());
    $administration = app(SurveillanceAdministration::class);
    $categories = SyndromeCategory::orderBy('id')->get();
    foreach ($categories as $category) {
        $administration->approve($category->rules()->sole()->getKey());
    }
    foreach ($records as $record) {
        expect($classifier->classify($record->fresh()))->toBeEmpty();
    }
    foreach ($categories as $category) {
        $administration->toggle($category->getKey());
    }
    foreach ($records->take(20) as $index => $record) {
        $category = $categories[intdiv($index, 2)];
        $match = $classifier->classify($record->fresh())->where('syndrome_category_id', $category->getKey())->sole();
        expect($match->matches)->toBeTrue()
            ->and($match->syndrome_rule_version_id)->toBe($category->rules()->sole()->getKey());
    }
    foreach ($records->slice(20) as $record) {
        expect($classifier->classify($record->fresh())->where('matches', true))->toBeEmpty();
    }
    $this->travel(2)->minutes();
    $run = app(SurveillanceEngine::class)->run('console');
    expect($run->status)->toBe('Completed')->and($run->eligible_cases)->toBe(0)
        ->and($run->results)->toHaveCount(10)
        ->and(MedicalRecord::orderBy('patient_id')->pluck('diagnosis', 'medical_record_id')->all())->toBe($diagnoses)
        ->and(DB::table('surveillance_alerts')->count())->toBe(0);
    foreach ($run->results as $result) {
        expect($result->calculation['eligibility_exclusions']['explicit_synthetic_source'])->toBe(25);
    }
    config(['surveillance.test_mode' => true]);
    $testRun = app(SurveillanceEngine::class)->run('console');
    expect($testRun->status)->toBe('Completed')->and($testRun->eligible_cases)->toBe(25)
        ->and($testRun->settings['test_mode'])->toBeTrue()->and($testRun->results)->toHaveCount(10);
    foreach ($testRun->results as $result) {
        expect($result->observed)->toBeGreaterThanOrEqual(2)
            ->and($result->calculation['eligibility_policy'])->toBe('synthetic-test-v1')
            ->and(array_intersect($result->cases()->pluck('medical_record_id')->all(), $records->slice(20)->modelKeys()))->toBe([])
            ->and($result->outcome)->toBe('Insufficient Data');
    }
    Livewire::test(SyndromicSurveillance::class)->assertDontSee('SEW TEST MODE')
        ->assertViewHas('latest', fn ($latest): bool => $latest->getKey() === $testRun->getKey())
        ->assertViewHas('results', fn ($results): bool => $results->count() === 10 && $results->every(fn ($result): bool => $result->observed >= 2));
    expect(DB::table('surveillance_alerts')->count())->toBe(0);
    $records->first()->update(['chief_complaint' => 'Reviewed presentation retained with its historical surveillance evidence.']);
    $snapshots = [];
    foreach (['medical_records', 'medical_record_symptoms', 'syndrome_categories', 'syndrome_rule_versions', 'syndrome_rule_symptoms', 'surveillance_settings', 'surveillance_runs', 'surveillance_classifications', 'surveillance_results', 'surveillance_result_cases', 'surveillance_events'] as $table) {
        $snapshots[$table] = DB::table($table)->get()->toJson();
    }
    $this->seed(DatabaseSeeder::class);
    foreach ($snapshots as $table => $snapshot) {
        expect(DB::table($table)->get()->toJson())->toBe($snapshot);
    }
});

it('refreshes earlier fictional consultations in place and leaves patient visit identities unchanged', function () {
    $this->seed(DatabaseSeeder::class);
    $record = MedicalRecord::orderBy('patient_id')->firstOrFail();
    $record->update(['chief_complaint' => 'Earlier seeded allergy presentation.', 'diagnosis' => 'Seasonal allergies']);
    $record->symptoms()->sync([Symptom::where('name', 'Cough')->sole()->getKey() => ['symptom_name' => 'Cough']]);
    $snapshots = [];
    foreach (['patient_information', 'queues', 'vital_signs', 'clinical_record_audits'] as $table) {
        $snapshots[$table] = DB::table($table)->get()->toJson();
    }
    $identity = $record->only(['medical_record_id', 'patient_id', 'queue_id', 'vital_signs_id', 'handled_by', 'consultation_date', 'encounter_at', 'created_at']);
    $this->seed(DatabaseSeeder::class);
    expect($record->fresh()->diagnosis)->toBe('Acute febrile illness')
        ->and($record->fresh()->symptoms->pluck('name')->all())->toContain('Pain behind the eyes')
        ->and($record->fresh()->only(array_keys($identity)))->toEqual($identity)
        ->and(MedicalRecord::count())->toBe(25);
    foreach ($snapshots as $table => $snapshot) {
        expect(DB::table($table)->get()->toJson())->toBe($snapshot);
    }
});

it('rolls back consultation creation when the syndrome symptom references have not been seeded', function () {
    $this->seed([UserSeeder::class, PatientInformationSeeder::class, DiagnosisSeeder::class, SymptomSeeder::class, QueueSeeder::class, VitalSignsSeeder::class]);
    expect(fn () => $this->seed(MedicalRecordSeeder::class))->toThrow(RuntimeException::class, 'required symptom reference data');
    expect(MedicalRecord::count())->toBe(0)->and(Queue::where('status', 'Ready for Consultation')->count())->toBe(25)
        ->and(Auth::user())->toBeNull();
});

<?php

use App\Livewire\MedicalRecordsForm;
use App\Livewire\SyndromeManagement;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceClassification;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\SyndromeRuleVersion;
use App\Models\User;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEngine;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Database\Seeders\SyndromeCategorySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/** @return array<string, list<string>> */
function requestedSewMappings(): array
{
    return [
        'Dengue-like Syndrome' => ['Fever', 'Severe headache', 'Pain behind the eyes', 'Muscle pain', 'Joint pain', 'Rash', 'Nausea', 'Vomiting', 'Bleeding manifestations'],
        'Acute Respiratory Infection (ARI)' => ['Cough', 'Fever', 'Sore Throat', 'Runny nose', 'Nasal congestion', 'Difficulty breathing', 'Chest discomfort'],
        'Influenza-like Illness (ILI)' => ['Fever', 'Cough', 'Sore Throat', 'Headache', 'Muscle pain', 'Chills', 'Fatigue'],
        'Acute Gastroenteritis (AGE)' => ['Diarrhea', 'Vomiting', 'Nausea', 'Abdominal pain', 'Fever', 'Dehydration'],
        'Measles-like Syndrome' => ['Fever', 'Rash', 'Cough', 'Runny nose', 'Red eyes', 'Koplik spots'],
        'Chickenpox-like Syndrome' => ['Fever', 'Itchy skin', 'Skin blisters', 'Fluid-filled rash', 'Headache', 'Fatigue'],
        'Leptospirosis-like Syndrome' => ['Fever', 'Severe headache', 'Muscle pain', 'Calf tenderness', 'Red eyes', 'Vomiting', 'Jaundice'],
        'Urinary Tract Infection (UTI) Syndrome' => ['Painful urination', 'Frequent urination', 'Urgent urination', 'Lower abdominal pain', 'Cloudy urine', 'Fever'],
        'Acute Febrile Illness (AFI)' => ['Fever', 'Chills', 'Headache', 'Muscle pain', 'Fatigue', 'Weakness'],
        'Skin and Soft Tissue Infection (SSTI)' => ['Skin redness', 'Skin swelling', 'Skin warmth', 'Skin pain', 'Pus or discharge', 'Fever'],
    ];
}

it('seeds exactly ten inactive categories with all requested versioned symptom mappings and no clinical or surveillance data', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10T17:00:00Z'));
    $settings = DB::table('surveillance_settings')->get()->toJson();
    $this->seed(SyndromeCategorySeeder::class);
    expect(SyndromeCategory::count())->toBe(10)->and(SyndromeRuleVersion::count())->toBe(10)
        ->and(DB::table('syndrome_rule_symptoms')->count())->toBe(66)->and(Symptom::count())->toBe(40);
    foreach (requestedSewMappings() as $name => $expectedSymptoms) {
        $category = SyndromeCategory::where('name', $name)->sole();
        $rule = $category->rules()->sole();
        expect($category->is_active)->toBeFalse()->and($category->description)->toContain('not a confirmed diagnosis')
            ->and($rule->version)->toBe(1)->and($rule->minimum_matches)->toBe(1)
            ->and($rule->approved_at)->toBeNull()->and($rule->approved_by)->toBeNull()
            ->and($rule->applies_from->timezone('Asia/Manila')->format('Y-m-d H:i:s'))->toBe('2026-12-11 00:00:00')
            ->and($rule->rationale)->toContain('not a clinically approved threshold');
        expect($rule->symptoms->pluck('name')->sort()->values()->all())->toBe(collect($expectedSymptoms)->sort()->values()->all());
        foreach ($rule->symptoms as $symptom) {
            expect($symptom->is_active)->toBeTrue()->and($symptom->pivot->symptom_name)->toBe($symptom->name);
        }
    }
    expect(Symptom::where('name', 'Skin rash')->exists())->toBeFalse()
        ->and(Symptom::where('name', 'Fever')->sole()->getKey())->toBe(1)
        ->and(DB::table('syndrome_rule_symptoms')->where('symptom_id', 1)->count())->toBe(10)
        ->and(DB::table('surveillance_settings')->get()->toJson())->toBe($settings)
        ->and(DB::select('PRAGMA foreign_key_check'))->toBe([]);
    foreach (['users', 'patient_information', 'vital_signs', 'medical_records', 'surveillance_runs', 'surveillance_classifications', 'surveillance_results', 'surveillance_alerts', 'surveillance_events'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('preserves category rule symptom and mapping rows unchanged on next day reruns', function () {
    $this->seed(SyndromeCategorySeeder::class);
    $snapshots = [];
    foreach (['syndrome_categories', 'syndrome_rule_versions', 'syndrome_rule_symptoms', 'symptoms'] as $table) {
        $snapshots[$table] = DB::table($table)->get()->toJson();
    }
    $this->travel(1)->days();
    $this->seed(SyndromeCategorySeeder::class);
    foreach ($snapshots as $table => $snapshot) {
        expect(DB::table($table)->get()->toJson())->toBe($snapshot);
    }
});

it('reuses case and whitespace variants without reactivating or renaming existing records', function () {
    $category = SyndromeCategory::factory()->create(['name' => '  dengue-like   SYNDROME ', 'is_active' => false]);
    $symptom = Symptom::factory()->create(['name' => ' severe   HEADACHE ', 'is_active' => false, 'description' => 'Locally retired symptom']);
    $beforeCategory = $category->refresh()->getAttributes();
    $beforeSymptom = $symptom->refresh()->getAttributes();
    $this->seed(SyndromeCategorySeeder::class);
    expect(SyndromeCategory::count())->toBe(10)->and(Symptom::count())->toBe(40)
        ->and($category->fresh()->getAttributes())->toBe($beforeCategory)
        ->and($symptom->fresh()->getAttributes())->toBe($beforeSymptom)
        ->and($category->rules()->sole()->symptoms->modelKeys())->toContain($symptom->getKey());
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    expect(fn () => app(SurveillanceAdministration::class)->approve($category->rules()->sole()->getKey()))
        ->toThrow(ValidationException::class);
});

it('lists all definitions and symptom mappings in management and makes new symptoms selectable in consultation', function () {
    $this->seed(SyndromeCategorySeeder::class);
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $page = Livewire::test(SyndromeManagement::class);
    expect($page->viewData('categories'))->toHaveCount(10);
    foreach (requestedSewMappings() as $name => $symptoms) {
        $category = SyndromeCategory::where('name', $name)->sole();
        $page->assertSee($name)->call('edit', $category->getKey())->assertSet('isActive', false);
        expect($page->get('symptomIds'))->toEqualCanonicalizing($category->rules()->sole()->symptoms->modelKeys());
    }
    $symptom = Symptom::where('name', 'Calf tenderness')->sole();
    $queue = Queue::factory()->create(['status' => 'Ready for Consultation']);
    VitalSignFactory::new()->create(['patient_id' => $queue->patient_id, 'queue_id' => $queue->getKey()]);
    Livewire::test(MedicalRecordsForm::class)->call('startConsultation', $queue->getKey())->set('symptomSearch', 'Calf tenderness')
        ->assertSee('Calf tenderness')->call('selectSymptom', $symptom->getKey())->assertHasNoErrors()
        ->assertSet('selectedSymptomIds', [$symptom->getKey()]);
});

it('requires explicit approval and activation before the classifier uses a reviewed rule without changing diagnosis', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11T06:00:00Z'));
    $this->seed(SyndromeCategorySeeder::class);
    $admin = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($admin);
    $category = SyndromeCategory::where('name', 'Dengue-like Syndrome')->sole();
    $record = MedicalRecordFactory::new()->create(['encounter_at' => now()->subMinutes(5)]);
    $record->symptoms()->attach(Symptom::whereIn('name', ['Fever', 'Severe headache'])->get()->mapWithKeys(
        fn (Symptom $symptom): array => [$symptom->getKey() => ['symptom_name' => $symptom->name]]
    )->all());
    $diagnosis = $record->diagnosis;
    $classifier = app(SyndromeClassifier::class);
    expect($classifier->classify($record->fresh()))->toBeEmpty();
    $administration = app(SurveillanceAdministration::class);
    $administration->toggle($category->getKey());
    expect($classifier->classify($record->fresh()))->toBeEmpty();
    $rule = $administration->saveDefinition([
        'name' => $category->name, 'description' => $category->description, 'is_active' => false,
        'symptom_ids' => $category->rules()->sole()->symptoms->modelKeys(), 'minimum_matches' => 2,
        'applies_from' => now('Asia/Manila')->toDateString(), 'rationale' => 'Test-only explicit clinician review of a revised mapping; not a clinical surveillance standard.',
    ], $category->getKey());
    $administration->approve($rule->getKey());
    expect($classifier->classify($record->fresh()))->toBeEmpty();
    $administration->toggle($category->getKey());
    $match = $classifier->classify($record->fresh())->sole();
    expect($match->syndrome_rule_version_id)->toBe($rule->getKey())->and($match->matches)->toBeTrue()
        ->and($record->fresh()->diagnosis)->toBe($diagnosis)->and(SurveillanceAlert::count())->toBe(0);
});

it('preserves existing approved and draft versions and historical surveillance evidence', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11T06:00:00Z'));
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $administration = app(SurveillanceAdministration::class);
    $data = [
        'name' => 'Dengue-like Syndrome', 'description' => 'Existing locally reviewed definition', 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Fever')->sole()->getKey()], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subDay()->toDateString(), 'rationale' => 'Existing test-only locally reviewed surveillance definition.',
    ];
    $rule = $administration->saveDefinition($data);
    $administration->approve($rule->getKey());
    $category = SyndromeCategory::findOrFail($rule->syndrome_category_id);
    $administration->saveDefinition($data, $category->getKey());
    $legacy = SyndromeCategory::factory()->create(['name' => 'Febrile Syndrome']);
    $record = MedicalRecordFactory::new()->create(['encounter_at' => now()->subMinutes(10)]);
    $record->symptoms()->attach($data['symptom_ids'][0], ['symptom_name' => 'Fever']);
    $classification = app(SyndromeClassifier::class)->classify($record->fresh())->sole();
    $result = app(SurveillanceEngine::class)->run('console')->results()->where('syndrome_category_id', $category->getKey())->sole();
    $result->cases()->attach($classification->getKey());
    SurveillanceAlert::withoutEvents(fn () => SurveillanceAlert::create([
        'reference' => 'SUR-SEEDER-PRESERVATION', 'syndrome_category_id' => $category->getKey(),
        'surveillance_result_id' => $result->getKey(), 'syndrome' => $category->name, 'mode' => 'development',
        'status' => 'New', 'snapshot' => ['existing' => true], 'peak_count' => 1,
        'detected_at' => now(), 'first_detected_at' => now(), 'last_qualifying_at' => now(),
    ]));
    $beforeCategory = $category->refresh()->getAttributes();
    $beforeRules = $category->rules()->with('symptoms')->get()->toJson();
    $snapshots = [];
    foreach (['users', 'patient_information', 'vital_signs', 'medical_records', 'surveillance_settings', 'surveillance_classifications', 'surveillance_runs', 'surveillance_results', 'surveillance_result_cases', 'surveillance_alerts', 'surveillance_events'] as $table) {
        $snapshots[$table] = DB::table($table)->get()->toJson();
    }
    $this->seed(SyndromeCategorySeeder::class);
    $this->seed(SyndromeCategorySeeder::class);
    expect(SyndromeCategory::count())->toBe(11)->and($category->fresh()->getAttributes())->toBe($beforeCategory)
        ->and($category->rules()->with('symptoms')->get()->toJson())->toBe($beforeRules)
        ->and($legacy->fresh()->name)->toBe('Febrile Syndrome');
    foreach ($snapshots as $table => $snapshot) {
        expect(DB::table($table)->get()->toJson())->toBe($snapshot);
    }
    expect(DB::select('PRAGMA foreign_key_check'))->toBe([]);
});

it('rolls back categories symptoms and mappings when a draft cannot be created', function () {
    $beforeSymptoms = Symptom::all()->toJson();
    SyndromeRuleVersion::creating(function (): void {
        throw new RuntimeException('Simulated draft write failure');
    });
    expect(fn () => $this->seed(SyndromeCategorySeeder::class))->toThrow(RuntimeException::class, 'Simulated draft write failure');
    expect(SyndromeCategory::count())->toBe(0)->and(SyndromeRuleVersion::count())->toBe(0)
        ->and(DB::table('syndrome_rule_symptoms')->count())->toBe(0)->and(Symptom::all()->toJson())->toBe($beforeSymptoms)
        ->and(SurveillanceClassification::count())->toBe(0);
});

<?php

namespace Database\Seeders;

use App\Models\Symptom;
use App\Models\SyndromeCategory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SyndromeCategorySeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $categories = SyndromeCategory::orderBy('id')->get()->groupBy(fn (SyndromeCategory $category): string => $this->normalizeName($category->name))
                ->map(fn ($matches): SyndromeCategory => $matches->first());
            $symptoms = Symptom::orderBy('id')->get()->groupBy(fn (Symptom $symptom): string => $this->normalizeName($symptom->name))
                ->map(fn ($matches): Symptom => $matches->first());

            foreach ($this->definitions() as $name => $symptomNames) {
                $category = $categories->get($this->normalizeName($name)) ?? SyndromeCategory::create([
                    'name' => $name, 'is_active' => false,
                    'description' => 'Draft symptom grouping for population-level surveillance and early warning, not a confirmed diagnosis or an official case definition. Requires review and approval by authorized healthcare personnel before activation.',
                ]);
                $category = SyndromeCategory::whereKey($category->getKey())->lockForUpdate()->firstOrFail();
                if ($category->rules()->exists()) {
                    continue;
                }

                $mappings = [];
                foreach ($symptomNames as $symptomName) {
                    $normalizedName = $this->normalizeName($symptomName);
                    $symptom = $symptoms->get($normalizedName);
                    if ($symptom === null && $symptomName === 'Skin rash') {
                        $symptom = $symptoms->get($this->normalizeName('Rash'));
                    }
                    if ($symptom === null) {
                        $symptom = Symptom::create(['name' => $symptomName, 'is_active' => true]);
                    }
                    $symptoms->put($normalizedName, $symptom);
                    $mappings[$symptom->getKey()] = ['symptom_name' => $symptom->name];
                }

                $rule = $category->rules()->create([
                    'version' => 1, 'minimum_matches' => 1,
                    'applies_from' => CarbonImmutable::now('Asia/Manila')->startOfDay()->utc(),
                    'approved_at' => null, 'approved_by' => null,
                    'rationale' => 'Unreviewed surveillance symptom grouping; symptom matches do not confirm disease or an outbreak. The minimum match count of 1 is the existing form draft default, not a clinically approved threshold. Authorized healthcare personnel must review required symptoms, combinations, onset timing, exposures, overlapping manifestations, effective date, and the match count before approval and activation. Red eyes describes a sign without establishing conjunctivitis or its cause. Existing inactive symptoms require review before approval.',
                ]);
                $rule->symptoms()->attach($mappings);
            }
        });
    }

    private function normalizeName(string $name): string
    {
        return Str::lower(preg_replace('/\s+/u', ' ', trim($name)));
    }

    /** @return array<string, list<string>> */
    private function definitions(): array
    {
        return [
            'Dengue-like Syndrome' => [
                'Fever', 'Severe headache', 'Pain behind the eyes', 'Muscle pain', 'Joint pain',
                'Skin rash', 'Nausea', 'Vomiting', 'Bleeding manifestations',
            ],
            'Acute Respiratory Infection (ARI)' => [
                'Cough', 'Fever', 'Sore throat', 'Runny nose', 'Nasal congestion', 'Difficulty breathing', 'Chest discomfort',
            ],
            'Influenza-like Illness (ILI)' => [
                'Fever', 'Cough', 'Sore throat', 'Headache', 'Muscle pain', 'Chills', 'Fatigue',
            ],
            'Acute Gastroenteritis (AGE)' => [
                'Diarrhea', 'Vomiting', 'Nausea', 'Abdominal pain', 'Fever', 'Dehydration',
            ],
            'Measles-like Syndrome' => [
                'Fever', 'Skin rash', 'Cough', 'Runny nose', 'Red eyes', 'Koplik spots',
            ],
            'Chickenpox-like Syndrome' => [
                'Fever', 'Itchy skin', 'Skin blisters', 'Fluid-filled rash', 'Headache', 'Fatigue',
            ],
            'Leptospirosis-like Syndrome' => [
                'Fever', 'Severe headache', 'Muscle pain', 'Calf tenderness', 'Red eyes', 'Vomiting', 'Jaundice',
            ],
            'Urinary Tract Infection (UTI) Syndrome' => [
                'Painful urination', 'Frequent urination', 'Urgent urination', 'Lower abdominal pain', 'Cloudy urine', 'Fever',
            ],
            'Acute Febrile Illness (AFI)' => [
                'Fever', 'Chills', 'Headache', 'Muscle pain', 'Fatigue', 'Weakness',
            ],
            'Skin and Soft Tissue Infection (SSTI)' => [
                'Skin redness', 'Skin swelling', 'Skin warmth', 'Skin pain', 'Pus or discharge', 'Fever',
            ],
        ];
    }
}

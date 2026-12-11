<?php

namespace Database\Seeders;

use App\Models\Diagnosis;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\Symptom;
use App\Models\User;
use App\Services\IndividualTreatmentRecord;
use App\Services\QueueWorkflow;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class MedicalRecordSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Development consultations are permitted only in local or testing environments.');
        }

        $previousUser = Auth::user();
        $doctor = User::where('email', 'doctor@gmail.com')->sole();
        $staff = User::where('email', 'staff@gmail.com')->sole();

        try {
            Auth::setUser($doctor);
            DB::transaction(function () use ($doctor, $staff): void {
                $workflow = app(QueueWorkflow::class);
                foreach (PatientInformation::where('address', 'like', PatientInformationSeeder::ADDRESS_PREFIX.'%')->orderBy('patient_id')->get() as $index => $patient) {
                    $queue = $patient->queues()->where('service', Queue::CONSULTATION_SERVICE)
                        ->where('assigned_by', $staff->getKey())->oldest('queue_id')->lockForUpdate()->firstOrFail();
                    $vital = $queue->vitalSign()->where('patient_id', $patient->getKey())->sole();
                    $record = $queue->medicalRecord()->first();
                    if ($record !== null) {
                        if ((int) $record->patient_id !== (int) $patient->getKey() || (int) $record->vital_signs_id !== (int) $vital->getKey()) {
                            throw new RuntimeException('The sample consultation does not match its patient and visit vital signs.');
                        }
                        if ($record->consultation_notes !== 'FICTIONAL development record. Never use for patient care.'
                            || (int) $record->handled_by !== (int) $doctor->getKey()
                            || $record->addendums()->exists() || $record->classifications()->exists()
                            || $record->surveillanceEligibilityReview()->exists()) {
                            $this->command?->warn('Preserving an edited or reviewed sample consultation: '.$record->getKey());

                            continue;
                        }
                        $this->populateConsultation($record, $this->scenario($index));
                        if ($queue->status !== 'Completed') {
                            $workflow->transition($queue->getKey(), 'In Consultation', 'Completed');
                        }

                        continue;
                    }

                    if ($queue->status === 'Ready for Consultation') {
                        $queue = $workflow->transition($queue->getKey(), 'Ready for Consultation', 'In Consultation');
                    }
                    $scenario = $this->scenario($index);
                    $workflow->saveMedicalRecord($queue->getKey(), $patient->getKey(), $vital->getKey(), function (Queue $visit) use ($patient, $vital, $doctor, $scenario): MedicalRecord {
                        $record = new MedicalRecord([
                            'patient_id' => $patient->getKey(), 'queue_id' => $visit->getKey(),
                            'vital_signs_id' => $vital->getKey(), 'handled_by' => $doctor->getKey(),
                            'consultation_notes' => 'FICTIONAL development record. Never use for patient care.',
                            'consultation_date' => $visit->queue_date, 'encounter_at' => $visit->created_at,
                            'created_at' => now(), 'follow_up_date' => null,
                        ]);
                        $this->populateConsultation($record, $scenario);

                        return $record;
                    });
                }
            });
        } finally {
            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            } else {
                Auth::forgetUser();
            }
        }
    }

    /** @param array{diagnosis: string, symptoms: list<string>, complaint: string, findings: string, assessment: string, treatment: string} $scenario */
    private function populateConsultation(MedicalRecord $record, array $scenario): void
    {
        $diagnosis = Diagnosis::where('normalized_name', Diagnosis::normalizeName($scenario['diagnosis']))->sole();
        $catalog = Symptom::orderBy('id')->get()->groupBy(
            fn (Symptom $symptom): string => Str::lower(preg_replace('/\s+/u', ' ', trim($symptom->name)))
        )->map(fn ($matches): Symptom => $matches->first());
        $mappings = [];
        foreach ($scenario['symptoms'] as $name) {
            $symptom = $catalog->get(Str::lower($name));
            if ($symptom === null && $name === 'Skin rash') {
                $symptom = $catalog->get('rash');
            }
            if ($symptom === null) {
                throw new RuntimeException('Seed the required symptom reference data before consultations: '.$name);
            }
            $mappings[$symptom->getKey()] = ['symptom_name' => $symptom->name];
        }
        $examination = IndividualTreatmentRecord::emptyExamination();
        $examination['skin']['findings'] = ['Good Skin Turgor'];
        $examination['chest_lungs']['findings'] = ['Symmetrical Chest Expansion', 'Clear Breath Sounds'];
        $examination['heart']['findings'] = ['Normal Rate Regular Rhythm'];
        $complaint = $scenario['complaint'];
        if (in_array('Fever', $scenario['symptoms'], true)) {
            $complaint .= ' Fever was reported at home; afebrile at this assessment.';
        }
        $record->fill([
            'diagnosis_id' => $diagnosis->getKey(), 'diagnosis' => $diagnosis->name,
            'chief_complaint' => $complaint, 'subjective_notes' => $complaint,
            'past_medical_history' => 'Medical history, current medicines and allergies reviewed with patient or accompanying guardian.',
            'physical_examination' => $examination, 'other_pe_findings' => $scenario['findings'],
            'custom_symptoms' => [], 'assessment_notes' => $scenario['assessment'], 'treatment' => $scenario['treatment'],
            'follow_up_instructions' => 'Early follow-up as advised; seek urgent review for breathing difficulty, bleeding, persistent vomiting, reduced urine output, spreading skin redness or altered alertness.',
        ]);
        if (! $record->exists || $record->isDirty()) {
            $record->save();
        }
        $record->symptoms()->sync($mappings);
    }

    /** @return array{diagnosis: string, symptoms: list<string>, complaint: string, findings: string, assessment: string, treatment: string} */
    private function scenario(int $index): array
    {
        return match (intdiv($index, 2)) {
            0 => [
                'diagnosis' => 'Acute febrile illness',
                'symptoms' => ['Fever', 'Severe headache', 'Pain behind the eyes', 'Muscle pain', 'Joint pain'],
                'complaint' => 'Reported fever for two days with severe headache, pain behind the eyes, and muscle and joint aches; no bleeding or persistent vomiting.',
                'findings' => 'Alert, well perfused and hydrated; no bleeding or abdominal tenderness.',
                'assessment' => 'Acute febrile illness with dengue in the differential; etiology is unconfirmed.',
                'treatment' => 'Arranged same-day physician-directed laboratory assessment and close review; discussed hydration and avoidance of NSAIDs while dengue is being considered.',
            ],
            1 => [
                'diagnosis' => 'Acute upper respiratory infection',
                'symptoms' => ['Cough', 'Sore throat', 'Runny nose', 'Nasal congestion'],
                'complaint' => 'Cough, sore throat, runny nose and nasal congestion for two days; no fever or difficulty breathing.',
                'findings' => 'Mild pharyngeal erythema with clear nasal discharge; no respiratory distress.',
                'assessment' => 'Uncomplicated acute upper respiratory infection.',
                'treatment' => 'Discussed rest, oral fluids, nasal care and respiratory hygiene.',
            ],
            2 => [
                'diagnosis' => 'Acute febrile illness',
                'symptoms' => ['Fever', 'Cough', 'Sore throat', 'Chills', 'Muscle pain', 'Fatigue'],
                'complaint' => 'Reported abrupt fever yesterday with cough, sore throat, chills, muscle aches and fatigue.',
                'findings' => 'Mild throat erythema; comfortable breathing, no focal lung findings.',
                'assessment' => 'Acute febrile respiratory illness; influenza is a differential, without virologic confirmation.',
                'treatment' => 'Reviewed hydration, respiratory precautions and prompt reassessment according to age and risk factors.',
            ],
            3 => [
                'diagnosis' => 'Acute gastroenteritis',
                'symptoms' => ['Diarrhea', 'Vomiting', 'Nausea', 'Abdominal pain'],
                'complaint' => 'Loose non-bloody stools with nausea, two episodes of vomiting and intermittent abdominal cramps since yesterday.',
                'findings' => 'Soft abdomen with mild diffuse discomfort; no guarding, clinically well hydrated.',
                'assessment' => 'Acute gastroenteritis without clinical dehydration.',
                'treatment' => 'Discussed oral rehydration, continued age-appropriate feeding and food hygiene.',
            ],
            4 => [
                'diagnosis' => 'Viral exanthem',
                'symptoms' => ['Fever', 'Skin rash', 'Cough', 'Runny nose', 'Red eyes'],
                'complaint' => 'Reported fever preceding a spreading rash, with cough, runny nose and red eyes.',
                'findings' => 'Maculopapular eruption and conjunctival redness; no respiratory distress.',
                'assessment' => 'Viral exanthem with measles in the differential; no laboratory-confirmed measles diagnosis.',
                'treatment' => 'Separated from the waiting area; arranged same-day referral under local infection-control and reporting procedures.',
            ],
            5 => [
                'diagnosis' => 'Vesicular eruption',
                'symptoms' => ['Fever', 'Itchy skin', 'Skin blisters', 'Fluid-filled rash'],
                'complaint' => 'Reported low-grade fever yesterday followed by itchy fluid-filled blisters on the trunk.',
                'findings' => 'Scattered vesicular lesions at different stages without secondary bacterial infection.',
                'assessment' => 'Vesicular eruption; varicella considered clinically, without confirmed etiology.',
                'treatment' => 'Discussed skin care and isolation; arranged prompt risk assessment and avoidance of contact with pregnant or immunocompromised people.',
            ],
            6 => [
                'diagnosis' => 'Acute febrile illness',
                'symptoms' => ['Fever', 'Muscle pain', 'Calf tenderness', 'Red eyes'],
                'complaint' => 'Reported fever with muscle aches, tender calves and red eyes after recent floodwater exposure.',
                'findings' => 'Bilateral calf tenderness and conjunctival suffusion; no jaundice or circulatory instability.',
                'assessment' => 'Acute febrile illness after floodwater exposure; leptospirosis requires urgent evaluation and is not confirmed.',
                'treatment' => 'Arranged same-day referral for diagnostic evaluation and clinician-directed treatment; reviewed urine output and warning signs.',
            ],
            7 => [
                'diagnosis' => 'Acute cystitis',
                'symptoms' => ['Painful urination', 'Frequent urination', 'Urgent urination', 'Lower abdominal pain', 'Cloudy urine'],
                'complaint' => 'Painful, frequent and urgent urination with suprapubic discomfort and cloudy urine; no fever, flank pain or vomiting.',
                'findings' => 'Mild suprapubic tenderness; no costovertebral angle tenderness.',
                'assessment' => 'Clinical lower urinary tract infection; organism unconfirmed.',
                'treatment' => 'Requested urine assessment and clinician-directed management based on age and risk factors.',
            ],
            8 => [
                'diagnosis' => 'Acute febrile illness',
                'symptoms' => ['Fever', 'Chills', 'Headache', 'Fatigue', 'Weakness'],
                'complaint' => 'Reported fever since yesterday with chills, headache, fatigue and weakness; no localizing respiratory, urinary or gastrointestinal symptoms.',
                'findings' => 'Alert, well hydrated, with no focal infection found on examination.',
                'assessment' => 'Acute febrile illness of undetermined cause; no disease-specific diagnosis established.',
                'treatment' => 'Discussed hydration, observation and age-appropriate reassessment for evolving symptoms.',
            ],
            9 => [
                'diagnosis' => 'Localized skin infection',
                'symptoms' => ['Skin redness', 'Skin swelling', 'Skin warmth', 'Skin pain'],
                'complaint' => 'Small painful, red, warm and swollen area around a superficial leg abrasion; no fever or rapidly spreading redness.',
                'findings' => 'Localized erythema, warmth and tenderness around a healing abrasion; no fluctuance or systemic illness.',
                'assessment' => 'Localized superficial skin infection; no organism confirmed.',
                'treatment' => 'Discussed wound care and clinician-directed treatment with early review.',
            ],
            default => match ($index) {
                20, 23 => [
                    'diagnosis' => 'Muscle strain', 'symptoms' => ['Body Pain'],
                    'complaint' => 'Mild localized shoulder soreness after carrying groceries; no fever, generalized muscle pain or joint pain.',
                    'findings' => 'Mild muscular tenderness on movement without redness, swelling or restricted joint movement.',
                    'assessment' => 'Minor activity-related muscle strain without systemic symptoms.',
                    'treatment' => 'Discussed relative rest, gentle movement and review if pain persists.',
                ],
                24 => [
                    'diagnosis' => 'Hypertension', 'symptoms' => [],
                    'complaint' => 'Routine blood pressure follow-up without acute symptoms.',
                    'findings' => 'Comfortable and alert, with no acute abnormality.',
                    'assessment' => 'Known hypertension, controlled at this visit.',
                    'treatment' => 'Reviewed adherence, blood pressure monitoring and the existing care plan.',
                ],
                default => [
                    'diagnosis' => 'Seasonal allergies', 'symptoms' => [],
                    'complaint' => 'Intermittent sneezing and itchy nose after dust exposure; no cough or fever.',
                    'findings' => 'Pale nasal mucosa; no rash or respiratory distress.',
                    'assessment' => 'Mild allergic rhinitis without infectious symptoms.',
                    'treatment' => 'Discussed dust avoidance and supportive nasal care.',
                ],
            },
        };
    }
}

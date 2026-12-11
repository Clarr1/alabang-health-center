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
                    if ($record = $queue->medicalRecord()->first()) {
                        if ((int) $record->patient_id !== (int) $patient->getKey() || (int) $record->vital_signs_id !== (int) $vital->getKey()) {
                            throw new RuntimeException('The sample consultation does not match its patient and visit vital signs.');
                        }
                        if ($queue->status !== 'Completed') {
                            $workflow->transition($queue->getKey(), 'In Consultation', 'Completed');
                        }

                        continue;
                    }

                    if ($queue->status === 'Ready for Consultation') {
                        $queue = $workflow->transition($queue->getKey(), 'Ready for Consultation', 'In Consultation');
                    }
                    $scenario = $this->scenario($patient, $index);
                    $diagnosis = Diagnosis::where('normalized_name', Diagnosis::normalizeName($scenario['diagnosis']))->sole();
                    $symptoms = Symptom::whereIn('name', $scenario['symptoms'])->get();
                    if ($symptoms->count() !== count($scenario['symptoms'])) {
                        throw new RuntimeException('Seed the required symptom reference data before consultations.');
                    }

                    $workflow->saveMedicalRecord($queue->getKey(), $patient->getKey(), $vital->getKey(), function (Queue $visit) use ($patient, $vital, $doctor, $diagnosis, $scenario, $symptoms): MedicalRecord {
                        $examination = IndividualTreatmentRecord::emptyExamination();
                        $examination['skin']['findings'] = ['Good Skin Turgor'];
                        $examination['chest_lungs']['findings'] = ['Symmetrical Chest Expansion', 'Clear Breath Sounds'];
                        $examination['heart']['findings'] = ['Normal Rate Regular Rhythm'];
                        $examination['heent']['other'] = $scenario['findings'];
                        $record = MedicalRecord::create([
                            'patient_id' => $patient->getKey(), 'queue_id' => $visit->getKey(),
                            'vital_signs_id' => $vital->getKey(), 'handled_by' => $doctor->getKey(),
                            'diagnosis_id' => $diagnosis->getKey(), 'diagnosis' => $diagnosis->name,
                            'chief_complaint' => $scenario['complaint'], 'subjective_notes' => $scenario['complaint'],
                            'past_medical_history' => $scenario['history'], 'physical_examination' => $examination,
                            'custom_symptoms' => [], 'assessment_notes' => $scenario['assessment'],
                            'treatment' => $scenario['treatment'], 'follow_up_instructions' => $scenario['advice'],
                            'consultation_notes' => 'FICTIONAL development record. Never use for patient care.',
                            'consultation_date' => $visit->queue_date, 'encounter_at' => $visit->created_at,
                            'created_at' => now(), 'follow_up_date' => null,
                        ]);
                        $record->symptoms()->attach($symptoms->mapWithKeys(
                            fn (Symptom $symptom): array => [$symptom->getKey() => ['symptom_name' => $symptom->name]]
                        )->all());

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

    /** @return array{diagnosis: string, symptoms: list<string>, complaint: string, history: string, findings: string, assessment: string, treatment: string, advice: string} */
    private function scenario(PatientInformation $patient, int $index): array
    {
        if ($patient->age >= 40 && $index % 3 === 2) {
            return [
                'diagnosis' => 'Hypertension', 'symptoms' => [],
                'complaint' => 'Scheduled blood pressure follow-up; no chest pain, headache, or dizziness.',
                'history' => 'Known hypertension; reports adherence to the previously prescribed regimen.',
                'findings' => 'No acute abnormality; alert and comfortable.',
                'assessment' => 'Known hypertension, controlled at this visit; no acute symptoms.',
                'treatment' => 'Reviewed adherence and home blood pressure log; reinforced reduced salt intake and regular activity.',
                'advice' => 'Continue the existing care plan and routine blood pressure review. Seek urgent care for chest pain, weakness, or severe headache.',
            ];
        }

        if ($index % 2 === 0) {
            return [
                'diagnosis' => 'Seasonal allergies', 'symptoms' => ['Cough'],
                'complaint' => 'Intermittent sneezing, itchy nose, and mild dry cough after dust exposure; no fever.',
                'history' => 'Similar episodes with dust exposure; no known asthma or medication allergy.',
                'findings' => 'Pale nasal mucosa with clear discharge; no respiratory distress.',
                'assessment' => 'Symptoms consistent with allergic rhinitis; stable vital signs and clear lungs.',
                'treatment' => 'Discussed dust avoidance, cleaning sleeping areas, and supportive nasal care.',
                'advice' => 'Return if symptoms persist or disrupt sleep. Seek prompt review for wheezing, breathing difficulty, or fever.',
            ];
        }

        return [
            'diagnosis' => 'Acute upper respiratory infection', 'symptoms' => ['Cough', 'Sore Throat'],
            'complaint' => 'Mild cough and sore throat for two days without fever or difficulty breathing.',
            'history' => 'No known chronic respiratory disease or medication allergy.',
            'findings' => 'Mild pharyngeal erythema without exudate; well hydrated.',
            'assessment' => 'Uncomplicated upper respiratory symptoms; stable vital signs without respiratory distress.',
            'treatment' => 'Supportive care with rest, adequate oral fluids, and avoidance of smoke exposure.',
            'advice' => 'Return if symptoms persist or worsen. Seek urgent review for breathing difficulty, persistent fever, or poor oral intake.',
        ];
    }
}

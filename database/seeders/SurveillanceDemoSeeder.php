<?php

namespace Database\Seeders;

use App\Models\Diagnosis;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\AuditLogger;
use App\Services\DemoSafety;
use App\Services\PatientCategories;
use App\Services\PatientRegistration;
use App\Services\PatientServiceForms;
use App\Services\PatientServiceVisits;
use App\Services\QueueWorkflow;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEngine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class SurveillanceDemoSeeder extends Seeder
{
    public const PASSWORD = 'SurveillanceDemo!2026';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) && ! (app()->environment('staging') && config('surveillance.demo'))) {
            throw new RuntimeException('Fictional demonstrations are not permitted in production.');
        }
        if (! SurveillanceEligibility::isTestMode()) {
            throw new RuntimeException('The fictional demo requires SURVEILLANCE_TEST_MODE=true. Use surveillance:demo to prepare it.');
        }
        if (! DemoSafety::isolatedDatabase()) {
            throw new RuntimeException('Fictional data is permitted only in a separate ahc_surveillance_demo_ database.');
        }
        foreach (DB::getSchemaBuilder()->getTables() as $table) {
            if (! in_array($table['name'], ['migrations', 'symptoms', 'surveillance_settings'], true) && DB::table($table['name'])->exists()) {
                throw new RuntimeException('The demo requires an empty database; existing records will not be changed.');
            }
        }
        $previousUser = Auth::user();
        $password = config('surveillance.demo_password') ?: self::PASSWORD;
        if (app()->environment('staging') && ($password === self::PASSWORD || ! DemoSafety::strongPassword($password))) {
            throw new RuntimeException('Configure a unique SURVEILLANCE_DEMO_PASSWORD of at least 16 characters with upper/lowercase letters, numbers and symbols for hosted demos.');
        }
        try {
            app(DemoSafety::class)->withoutOutbound(fn () => DB::transaction(function () use ($password): void {
                $accounts = [];
                foreach (['admin' => 'Admin', 'doctor' => 'Doctor', 'staff' => 'Local Health Unit Staff'] as $key => $role) {
                    $accounts[$key] = User::forceCreate([
                        'first_name' => 'SIMULATED', 'last_name' => ucfirst($key), 'middle_name' => null,
                        'name' => 'SIMULATED '.ucfirst($key), 'username' => 'surveillance_demo_'.$key,
                        'email' => $key.'@surveillance-demo.test', 'password' => Hash::make($password), 'role' => $role,
                        'is_active' => true, 'email_verified_at' => now(),
                    ]);
                }
                Auth::setUser($accounts['admin']);
                $end = CarbonImmutable::now('UTC')->startOfMinute();
                $administration = app(SurveillanceAdministration::class);
                foreach (['Febrile' => 'Fever', 'Respiratory' => 'Cough', 'Gastrointestinal' => 'Diarrhea'] as $name => $symptom) {
                    $rule = $administration->saveDefinition([
                        'name' => 'SIMULATED '.$name, 'description' => 'FICTIONAL software demonstration. This symptom mapping is not a validated clinical definition.',
                        'is_active' => true, 'symptom_ids' => [Symptom::where('name', $symptom)->value('id')], 'minimum_matches' => 1,
                        'applies_from' => $end->subWeeks(16)->setTimezone('Asia/Manila')->toDateString(),
                        'rationale' => 'SIMULATED approval by a fictional demo account solely to exercise the software. No clinical or operational approval is implied.',
                    ]);
                    $administration->approve($rule->id);
                }
                SyndromeCategory::create(['name' => 'SIMULATED Rash - Unreviewed', 'description' => 'FICTIONAL unapproved category demonstrating Insufficient Data.', 'is_active' => true]);
                $settings = SurveillanceSetting::current();
                $settings['settings_reviewed'] = true;
                $administration->saveSettings($settings);
                for ($week = 12; $week >= 1; $week--) {
                    for ($index = 0; $index < 20; $index++) {
                        $symptom = match ($index) {
                            0 => 'Fever', 1 => 'Cough', 2 => 'Diarrhea', default => 'Headache'
                        };
                        $this->encounter($end->subWeeks($week)->subHours(2)->subMinutes($index), $symptom, $accounts['doctor'], $accounts['staff']);
                    }
                }
                $firstCurrentPatient = null;
                for ($index = 0; $index < 20; $index++) {
                    $symptom = match (true) {
                        $index < 12 => 'Fever', $index < 17 => 'Cough', $index === 17 => 'Diarrhea', default => 'Headache'
                    };
                    $patient = $this->encounter($end->subHours(2)->subMinutes($index), $symptom, $accounts['doctor'], $accounts['staff']);
                    $firstCurrentPatient ??= $patient;
                }
                $this->encounter($end->subHour(), 'Fever', $accounts['doctor'], $accounts['staff'], patient: $firstCurrentPatient);
                $this->encounter($end->subHour(), 'Fever', $accounts['doctor'], $accounts['staff'], residence: 'Outside Scope');
                $this->encounter($end->subHour(), 'Fever', $accounts['doctor'], $accounts['staff'], residence: 'Unverified');
                $this->encounter($end->subHour(), 'Fever', $accounts['doctor'], $accounts['staff'], status: 'Cancelled');
                $this->encounter($end->subHours(49), 'Fever', $accounts['doctor'], $accounts['staff']);
                $engine = app(SurveillanceEngine::class);
                foreach ([3, 2, 1] as $weeksAgo) {
                    $engine->run('console', $end->subWeeks($weeksAgo));
                }
                $run = $engine->run('console');
                $outcomes = $run->results->pluck('outcome', 'syndrome_name')->all();
                foreach (['SIMULATED Febrile' => 'Alert', 'SIMULATED Respiratory' => 'Watch', 'SIMULATED Gastrointestinal' => 'Normal', 'SIMULATED Rash - Unreviewed' => 'Insufficient Data'] as $name => $expected) {
                    if (($outcomes[$name] ?? null) !== $expected) {
                        throw new RuntimeException('The fictional scenario did not produce its expected detection outcome: '.$name);
                    }
                }
                $engine->run('console');
                if (SurveillanceAlert::count() !== 1 || SurveillanceRun::where('status', 'Failed')->exists()) {
                    throw new RuntimeException('Fictional alert generation or duplicate prevention failed.');
                }
                $this->clinicalScenarios($accounts['doctor'], $accounts['staff'], $firstCurrentPatient);
            }));
        } finally {
            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            } else {
                Auth::forgetUser();
            }
        }
    }

    protected function clinicalScenarios(User $doctor, User $staff, PatientInformation $consultationPatient): void
    {
        Auth::setUser($staff);
        $family = null;
        foreach (['Mother' => 28, 'Child' => 1, 'Member' => 35] as $relationship => $age) {
            $patient = PatientInformation::create([
                'first_name' => 'SIMULATED '.$relationship, 'last_name' => 'Demo Family',
                'birthdate' => now('Asia/Manila')->subYears($age)->toDateString(),
                'sex' => $relationship === 'Mother' ? 'Female' : 'Male',
                'address' => 'Brgy. Alabang, Muntinlupa City', 'status' => 'Active',
                'registration_date' => now('Asia/Manila')->toDateString(), 'sms_consent' => false,
                'surveillance_residence' => 'Unverified',
            ]);
            app(PatientRegistration::class)->save($patient, [
                'patientCategory' => app(PatientCategories::class)->suggest($patient->birthdate),
                'householdMode' => $family === null ? 'new' : 'existing',
                'householdId' => $family?->id, 'householdRelationship' => $relationship,
                'householdData' => [
                    'label' => 'SIMULATED Demo Family - fictional only',
                    'address' => 'Brgy. Alabang, Muntinlupa City', 'family_count' => 3,
                    'residency_years' => 0, 'previous_address' => 'FICTIONAL', 'home_ownership' => 'Own',
                    'water_source' => 'Individual Connection', 'drinking_water' => 'Maynilad',
                    'toilet_facility' => 'Pour/Flush Toilet Connected to Septic Tank', 'garbage_disposal' => 'Collected',
                    'income_source' => 'N/A', 'multi_income' => 'No', 'average_income' => 0,
                ],
            ], 0, 0);
            $family ??= $patient->fresh()->household;
            $service = match ($relationship) {
                'Mother' => 'Pre-Natal', 'Child' => 'Vaccine', default => Queue::CONSULTATION_SERVICE,
            };
            Auth::setUser($staff);
            $queue = app(QueueWorkflow::class)->addPatient($patient->getKey(), $service);
            if ($relationship === 'Member') {
                continue;
            }
            $this->prepareVitals($queue, $staff);
            Auth::setUser($doctor);
            $visits = app(PatientServiceVisits::class);
            $visits->open($queue->getKey(), $service);
            $data = PatientServiceForms::emptyData($service);
            if ($service === 'Pre-Natal') {
                $data['lmp'] = now('Asia/Manila')->subMonths(4)->toDateString();
                $data['remarks'] = 'FICTIONAL software exercise. Never use for pregnancy care.';
            } else {
                $data['mother_name'] = 'SIMULATED Mother Demo Family';
                $data['epi_number'] = 'FICTIONAL-DEMO-NOT-AN-OFFICIAL-ID';
                $data['immunizations'] = [['antigen' => 'IPV', 'dose' => '1', 'date' => now('Asia/Manila')->toDateString()]];
            }
            $visits->save($queue->getKey(), $patient->getKey(), $service, $data);
            $medications = $service === 'Pre-Natal' ? [[
                'name' => 'DEMO PLACEHOLDER - NOT A MEDICINE', 'strength' => '',
                'dosage' => 'Not for administration', 'route' => '', 'frequency' => 'Demo only',
                'duration' => 'Demo only', 'quantity' => '0 - not for dispensing',
                'instructions' => 'FICTIONAL software demonstration. Invalid for clinical use or dispensing.',
            ]] : [];
            $visits->finishPrescription($queue->getKey(), $patient->getKey(), $service, $medications ? 'yes' : 'no', $medications);
            Auth::setUser($staff);
        }
        $queue = app(QueueWorkflow::class)->addPatient($consultationPatient->getKey());
        $this->prepareVitals($queue, $staff);
        Auth::setUser($doctor);
        $record = $consultationPatient->medicalRecords()->whereHas('queue', fn ($query) => $query->where('status', 'Completed'))->firstOrFail();
        $addendum = MedicalRecordAddendum::create([
            'medical_record_id' => $record->getKey(), 'patient_id' => $consultationPatient->getKey(),
            'user_id' => $doctor->getKey(), 'addendum_type' => 'supplementary',
            'reason' => 'Additional Clinical Notes', 'content' => 'FICTIONAL demo addendum. Exercises immutable supplemental documentation; never use for care.',
            'status' => 'approved', 'approved_by' => $doctor->getKey(), 'approved_at' => now(), 'created_at' => now(),
        ]);
        app(AuditLogger::class)->recordCreate($addendum);
    }

    protected function prepareVitals(Queue $queue, User $staff): void
    {
        Auth::setUser($staff);
        $workflow = app(QueueWorkflow::class);
        $workflow->transition($queue->getKey(), 'Waiting', 'Called');
        $workflow->transition($queue->getKey(), 'Called', 'Vital Signs');
        $workflow->saveVitalSigns($queue->getKey(), $queue->patient_id, fn (Queue $visit): VitalSign => VitalSign::create([
            'patient_id' => $visit->patient_id, 'queue_id' => $visit->getKey(), 'recorded_by' => $staff->getKey(),
            'recorded_at' => now(), 'temperature' => 36.7,
        ]));
    }

    protected function encounter(CarbonImmutable $time, string $symptomName, User $doctor, User $staff, ?PatientInformation $patient = null, string $residence = 'Alabang', string $status = 'Completed'): PatientInformation
    {
        $date = $time->setTimezone('Asia/Manila')->toDateString();
        if ($patient === null) {
            $number = PatientInformation::count() + 1;
            $firstNames = ['Rafael', 'Maricel', 'Paolo', 'Camille', 'Ernesto', 'Rosalinda', 'Janelle', 'Joshua', 'Adrian', 'Kristine', 'Gabriel', 'Lucia'];
            $lastNames = ['Dela Cruz', 'Bautista', 'Navarro', 'Ramos', 'Villanueva', 'Santos', 'Garcia', 'Mendoza', 'Torres', 'Reyes', 'Aquino', 'Flores'];
            $patient = PatientInformation::forceCreate([
                'first_name' => 'SIMULATED '.$firstNames[($number - 1) % 12], 'middle_name' => 'Santos', 'last_name' => $lastNames[intdiv($number - 1, 12) % 12],
                'birthdate' => $time->subYears(18 + $number % 50)->toDateString(), 'sex' => $number % 2 === 0 ? 'Female' : 'Male', 'status' => 'Active',
                'address' => 'Brgy. Alabang, Muntinlupa City', 'contact_number' => null, 'emergency_contact' => null,
                'sms_consent' => false, 'surveillance_residence' => $residence, 'registration_date' => $date,
            ]);
        }
        DB::table('queue_days')->insertOrIgnore(['queue_date' => $date, 'last_number' => 0]);
        $queue = Queue::forceCreate([
            'patient_id' => $patient->getKey(), 'queue_number' => (int) Queue::whereDate('queue_date', $date)->max('queue_number') + 1,
            'queue_date' => $date, 'status' => $status, 'assigned_by' => $staff->getKey(),
            'consulting_doctor_id' => $doctor->getKey(), 'completed_at' => $status === 'Completed' ? $time : null,
        ]);
        $vitals = VitalSign::forceCreate([
            'patient_id' => $patient->getKey(), 'queue_id' => $queue->getKey(), 'recorded_by' => $staff->getKey(), 'recorded_at' => $time,
            'temperature' => $symptomName === 'Fever' ? 38.1 : 36.7,
            'blood_pressure' => '118/78', 'height' => 160, 'weight' => 55, 'bmi' => 21.48,
            'pulse_rate' => $symptomName === 'Fever' ? 96 : 78, 'respiratory_rate' => 18, 'oxygen_saturation' => 98,
        ]);
        $diagnosisName = match ($symptomName) {
            'Fever' => 'Acute febrile illness', 'Cough' => 'Acute upper respiratory infection',
            'Diarrhea' => 'Acute gastroenteritis', default => 'Tension-type headache',
        };
        $diagnosis = Diagnosis::firstOrCreate(['normalized_name' => Diagnosis::normalizeName($diagnosisName)], ['name' => $diagnosisName]);
        $record = MedicalRecord::forceCreate([
            'patient_id' => $patient->getKey(), 'queue_id' => $queue->getKey(), 'vital_signs_id' => $vitals->getKey(), 'handled_by' => $doctor->getKey(),
            'diagnosis' => $diagnosis->name, 'diagnosis_id' => $diagnosis->getKey(), 'chief_complaint' => $symptomName.' for two days without reported warning signs.',
            'consultation_date' => $date, 'encounter_at' => $time, 'created_at' => $time,
            'assessment_notes' => 'Stable outpatient presentation; specific infectious cause unconfirmed.',
            'treatment' => 'Supportive care and clinician-directed follow-up; fictional demonstration only.', 'consultation_notes' => 'FICTIONAL TEST RECORD. SEW TEST. Never use for actual patient care.', 'follow_up_date' => null,
        ]);
        $symptom = Symptom::where('name', $symptomName)->firstOrFail();
        $record->symptoms()->attach($symptom->id, ['symptom_name' => $symptom->name]);

        return $patient;
    }
}

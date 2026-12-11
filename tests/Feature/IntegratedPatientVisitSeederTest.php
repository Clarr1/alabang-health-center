<?php

use App\Livewire\ConsultationRecords;
use App\Livewire\MedicalRecordsForm;
use App\Livewire\MedicalRecordsTable;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DiagnosisSeeder;
use Database\Seeders\MedicalRecordSeeder;
use Database\Seeders\PatientInformationSeeder;
use Database\Seeders\QueueSeeder;
use Database\Seeders\SymptomSeeder;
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
    $this->seed([UserSeeder::class, PatientInformationSeeder::class, DiagnosisSeeder::class, SymptomSeeder::class, QueueSeeder::class, VitalSignsSeeder::class]);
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

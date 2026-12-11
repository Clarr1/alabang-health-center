<?php

use App\Livewire\PatientInformationForm;
use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\PatientProfile;
use App\Models\User;
use App\Services\PatientCategories;
use App\Services\PatientRegistration;
use App\Services\PatientRegistrationSchema;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PatientInformationSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;

it('seeds the requested patients families and completed visits and preserves them on reruns', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10T06:00:00Z'));
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
    config(['textbee.enabled' => true]);
    $previousMailer = config('mail.default');
    $this->seed(DatabaseSeeder::class);

    expect(User::count())->toBe(3)->and(PatientInformation::count())->toBe(25)
        ->and(PatientProfile::count())->toBe(25)->and(Household::count())->toBe(5)
        ->and(config('textbee.enabled'))->toBeTrue()->and(config('mail.default'))->toBe($previousMailer);
    expect(Household::orderBy('id')->pluck('family_number')->all())->toBe(['FN-0001', 'FN-0002', 'FN-0003', 'FN-0004', 'FN-0005']);
    foreach (Household::withCount('members')->get() as $household) {
        expect($household->members_count)->toBe(5);
        $rules = app(PatientRegistration::class)->fieldRules('household', PatientRegistrationSchema::householdFields(), $household->getAttributes(), true);
        expect(Validator::make(['household' => $household->getAttributes()], $rules)->errors()->all())->toBe([]);
    }
    $staff = User::where('email', 'staff@gmail.com')->sole();
    $this->actingAs($staff);
    $form = new PatientInformationForm;
    $categories = app(PatientCategories::class);
    $patients = PatientInformation::with('registrationProfile', 'household')->get();
    expect($patients->pluck('contact_number')->unique())->toHaveCount(25)
        ->and($patients->pluck('registrationProfile.email')->unique())->toHaveCount(25);
    foreach ($patients as $patient) {
        $form->birthdate = $patient->birthdate;
        expect(Validator::make($patient->getAttributes(), $form->rules())->errors()->all())->toBe([]);
        expect($patient->surveillance_residence)->toBe('Alabang')
            ->and($patient->residence_verified_at)->not->toBeNull()
            ->and($patient->residence_verified_by)->toBe($staff->getKey())
            ->and($patient->registrationProfile->prepared_by)->toBe($staff->getKey())
            ->and($patient->registrationProfile->civil_status)->not->toBeEmpty()
            ->and($patient->household->address)->toBe($patient->address)
            ->and($patient->age)->toBe($categories->age($patient->birthdate))
            ->and($patient->patient_category)->toBe($categories->suggest($patient->birthdate))
            ->and($patient->sms_consent)->toBeFalse();
        app(PatientRegistration::class)->validate([
            'patientCategory' => $patient->patient_category, 'profile' => $patient->registrationProfile->only([
                'civil_status', 'birthplace', 'education', 'religion', 'email', 'mother_name', 'four_ps', 'pwd', 'preparer_designation', 'pertinent_information',
            ]),
            'householdMode' => 'existing', 'householdId' => $patient->household_id,
            'householdRelationship' => $patient->household_relationship,
        ], $patient->birthdate);
    }
    foreach (['vital_signs', 'medical_records', 'queues'] as $table) {
        expect(DB::table($table)->count())->toBe(25);
    }
    expect(DB::table('diagnoses')->count())->toBe(10)->and(DB::table('symptoms')->count())->toBe(40)
        ->and(DB::table('syndrome_categories')->count())->toBe(10)
        ->and(DB::table('queue_days')->count())->toBe(1);
    foreach (['prescriptions', 'prescription_medications', 'prenatal_records', 'vaccine_records', 'immunization_doses', 'patient_conditions', 'follow_ups', 'surveillance_runs', 'surveillance_alerts'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    expect(DB::select('PRAGMA foreign_key_check'))->toBe([]);
    $snapshots = [];
    foreach (['users', 'patient_information', 'patient_profiles', 'households', 'queues', 'queue_days', 'vital_signs', 'medical_records', 'medical_record_symptoms', 'clinical_record_audits', 'audit_logs', 'diagnoses', 'symptoms', 'syndrome_categories', 'syndrome_rule_versions', 'syndrome_rule_symptoms', 'surveillance_settings'] as $table) {
        $snapshots[$table] = DB::table($table)->get()->toJson();
    }
    $this->travel(1)->days();
    $this->seed(DatabaseSeeder::class);
    foreach ($snapshots as $table => $snapshot) {
        expect(DB::table($table)->get()->toJson())->toBe($snapshot);
    }
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('authenticates each predefined account with the existing account type and role', function (string $email, string $password, string $type, string $role, string $destination) {
    $this->seed(DatabaseSeeder::class);
    $user = User::where('email', $email)->sole();
    expect($user->role)->toBe($role)->and($user->is_active)->toBeTrue()
        ->and(Hash::check($password, $user->password))->toBeTrue();
    $this->post('/login', ['email' => $email, 'password' => $password, 'account_type' => $type])
        ->assertSessionHasNoErrors()->assertRedirect(route($destination));
    $this->assertAuthenticatedAs($user);
    $this->get(route($destination))->assertOk();
})->with([
    ['admin@gmail.com', 'admin', 'Admin', 'Admin', 'dashboard'],
    ['staff@gmail.com', 'staff123', 'Staff', 'Local Health Unit Staff', 'patients.index'],
    ['doctor@gmail.com', 'doctor123', 'Healthcare Personnel', 'Doctor', 'doctors-consultation.index'],
]);

it('rejects development seeding in production without writes', function (string $seeder) {
    app()->detectEnvironment(fn (): string => 'production');
    try {
        expect(fn () => app($seeder)->run())->toThrow(RuntimeException::class, 'local or testing');
        expect(User::count())->toBe(0)->and(PatientInformation::count())->toBe(0)->and(Household::count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
})->with([DatabaseSeeder::class, PatientInformationSeeder::class]);

it('does not replace incompatible accounts and rolls back earlier seeder writes', function (array $attributes, string $message) {
    $user = User::factory()->create(['email' => 'staff@gmail.com', ...$attributes]);
    $before = $user->refresh()->getAttributes();
    config(['textbee.enabled' => true]);
    $previousMailer = config('mail.default');
    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class, $message);
    expect($user->fresh()->getAttributes())->toBe($before)
        ->and(User::count())->toBe(1)->and(PatientInformation::count())->toBe(0)->and(Household::count())->toBe(0)
        ->and(config('textbee.enabled'))->toBeTrue()->and(config('mail.default'))->toBe($previousMailer);
})->with([
    [['role' => 'Doctor'], 'incompatible'],
    [['is_active' => false], 'incompatible'],
    [['password' => 'different-password'], 'different password'],
]);

it('preserves unrelated existing patients and family numbers when seeding', function () {
    $household = Household::factory()->create(['family_number' => 'FN-0001']);
    $patient = PatientInformation::factory()->create(['household_id' => $household->id]);
    $before = $patient->refresh()->getAttributes();
    $existingUser = User::factory()->create();
    $this->seed(DatabaseSeeder::class);
    expect($patient->fresh()->getAttributes())->toBe($before)
        ->and($existingUser->fresh()->email)->toBe($existingUser->email)
        ->and(PatientInformation::count())->toBe(26)->and(Household::count())->toBe(6)
        ->and(Household::orderBy('id')->pluck('family_number')->all())->toBe(['FN-0001', 'FN-0002', 'FN-0003', 'FN-0004', 'FN-0005', 'FN-0006']);
    $this->seed(DatabaseSeeder::class);
    expect(PatientInformation::count())->toBe(26)->and(Household::count())->toBe(6);
});

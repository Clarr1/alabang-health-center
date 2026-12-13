<?php

use App\Models\Household;
use App\Models\PatientInformation;
use App\Models\Prescription;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceResult;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;

beforeEach(function () {
    config(['app.name' => 'Laravel']);
});

it('renders descriptive titles on public and guest pages', function (string $url, string $title) {
    $this->get($url)->assertOk()->assertSeeHtml('<title>'.$title.' | Alabang Health Center</title>');
})->with([
    ['/', 'Staff Sign In'],
    ['/login', 'Staff Sign In'],
    ['/forgot-password', 'Forgot Password'],
    ['/reset-password/test-token', 'Reset Password'],
]);

it('renders descriptive titles for every module and account page', function (string $route, string $title) {
    $this->actingAs(User::factory()->create(['role' => 'Admin']))
        ->get(route($route))->assertOk()->assertSeeHtml('<title>'.e($title).' | Alabang Health Center</title>');
})->with([
    ['admin.dashboard', 'Admin Dashboard'],
    ['dashboard', 'Admin Dashboard'],
    ['patients.index', 'Patient Records'],
    ['patient.information-form', 'Patient Registration'],
    ['families.index', 'Family Records'],
    ['medical-records.families.index', 'Family Medical Records'],
    ['medical-records.index', 'Medical Records'],
    ['queues.index', 'Queue Management'],
    ['queues.display', 'Queue Display'],
    ['patient.vital-signs-form', 'Vital Signs'],
    ['vital-signs.records', 'Vital Signs Records'],
    ['doctors-consultation.index', 'Doctor Consultation'],
    ['consultation.records', 'General Check-up Records'],
    ['pre-natal.index', 'Pre-Natal Consultation'],
    ['pre-natal.records', 'Pre-Natal Records'],
    ['vaccine.index', 'Vaccine Consultation'],
    ['vaccine.records', 'Vaccine Records'],
    ['follow-ups.index', 'Follow-ups'],
    ['doctor-schedule.index', 'Doctor Schedule'],
    ['reports.index', 'Reports & Analytics'],
    ['surveillance.index', 'Syndromic Surveillance'],
    ['surveillance.alerts', 'Surveillance Alerts'],
    ['surveillance.history', 'Surveillance History'],
    ['surveillance.settings', 'Detection Settings'],
    ['surveillance.definitions', 'Syndrome Categories'],
    ['users-roles.index', 'User Management'],
    ['audit-logs.index', 'Audit Logs'],
    ['profile.edit', 'My Profile'],
    ['register', 'Create User Account'],
    ['password.confirm', 'Confirm Password'],
]);

it('renders the staff dashboard and email verification titles', function () {
    $this->actingAs(User::factory()->create(['email_verified_at' => null]))
        ->get(route('dashboard'))->assertOk()->assertSeeHtml('<title>Dashboard | Alabang Health Center</title>');
    $this->get(route('verification.notice'))->assertOk()->assertSeeHtml('<title>Verify Email | Alabang Health Center</title>');
});

it('distinguishes patient and family subpage titles', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $household = Household::factory()->create();
    $patient = PatientInformation::factory()->create(['household_id' => $household->id]);
    $pages = [
        ['patients.edit', ['patient' => $patient], 'Edit Patient Information'],
        ['medical-records.index', ['patient_id' => $patient->getKey()], 'Medical Records'],
        ['patient.vital-signs-form', ['patient_id' => $patient->getKey()], 'Vital Signs'],
        ['families.show', ['household' => $household], 'Family Record Details'],
        ['medical-records.families.show', ['household' => $household], 'Family Medical Record Details'],
        ['medical-records.show', ['record' => $patient->getKey()], 'Medical Record Details'],
        ['medical-records.history', ['record' => $patient->getKey()], 'Full Medical History'],
        ['families.members.show', ['familyHouseholdId' => $household->id, 'record' => $patient->getKey()], 'Family Member Patient Record'],
        ['medical-records.families.members.show', ['familyHouseholdId' => $household->id, 'record' => $patient->getKey()], 'Family Member Medical History'],
    ];
    foreach ($pages as [$route, $parameters, $title]) {
        $this->get(route($route, $parameters))->assertOk()->assertSeeHtml('<title>'.$title.' | Alabang Health Center</title>');
    }
});

it('renders titles for queue-specific vital signs and consultations', function () {
    $user = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($user);
    $vitalsQueue = Queue::factory()->create(['status' => 'Vital Signs']);
    $consultationQueue = Queue::factory()->create(['status' => 'In Consultation', 'consulting_doctor_id' => $user->getKey()]);
    VitalSignFactory::new()->create(['patient_id' => $consultationQueue->patient_id, 'queue_id' => $consultationQueue->queue_id]);

    foreach ([['queues.vital-signs', $vitalsQueue, 'Vital Signs'], ['queues.consultation', $consultationQueue, 'Doctor Consultation']] as [$route, $queue, $title]) {
        $this->get(route($route, ['queue_id' => $queue->getKey(), 'patient_id' => $queue->patient_id]))
            ->assertOk()->assertSeeHtml('<title>'.$title.' | Alabang Health Center</title>');
    }
});

it('returns the destination title on successive Livewire navigation requests', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    foreach ([
        ['patients.index', 'Patient Records'],
        ['vaccine.index', 'Vaccine Consultation'],
        ['pre-natal.index', 'Pre-Natal Consultation'],
        ['surveillance.index', 'Syndromic Surveillance'],
        ['surveillance.alerts', 'Surveillance Alerts'],
        ['surveillance.history', 'Surveillance History'],
        ['patients.index', 'Patient Records'],
    ] as [$route, $title]) {
        $response = $this->get(route($route), ['X-Livewire-Navigate' => 'true'])->assertOk();
        $response->assertSeeHtml('<title>'.$title.' | Alabang Health Center</title>');
        expect(substr_count($response->getContent(), '<title>'))->toBe(1);
    }
});

it('gives alert investigation its own title', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $category = SyndromeCategory::factory()->create();
    $run = SurveillanceRun::create([
        'source' => 'manual', 'status' => 'Completed', 'window_start' => now()->subHours(48),
        'window_end' => now(), 'settings' => [],
    ]);
    $result = SurveillanceResult::create([
        'surveillance_run_id' => $run->id, 'syndrome_category_id' => $category->id,
        'syndrome_name' => $category->name, 'observed' => 5, 'expected' => 1,
        'outcome' => 'Alert', 'reason' => 'Test observation', 'calculation' => [],
    ]);
    $alert = SurveillanceAlert::withoutEvents(fn (): SurveillanceAlert => SurveillanceAlert::create([
        'reference' => 'TITLE-TEST', 'syndrome' => $category->name, 'mode' => 'actual',
        'syndrome_category_id' => $category->id, 'surveillance_result_id' => $result->id,
        'snapshot' => [], 'peak_count' => 5, 'first_detected_at' => now(),
        'last_qualifying_at' => now(), 'detected_at' => now(),
    ]));

    $this->get(route('surveillance.investigation', ['alertId' => $alert->id]))->assertOk()
        ->assertSeeHtml('<title>Alert Investigation | Alabang Health Center</title>');
});

it('renders consistent titles for standalone print and document pages', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $patient = PatientInformation::factory()->create(['household_id' => Household::factory()]);
    $record = MedicalRecordFactory::new()->create(['patient_id' => $patient->getKey()]);
    $prescription = Prescription::factory()->create(['medical_record_id' => $record->getKey()]);

    foreach ([
        route('patients.card.show', $patient),
        route('medical-records.print', ['patient' => $patient, 'record' => $record]),
        route('prescriptions.show', $prescription),
        route('reports.print', ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()]),
    ] as $url) {
        $response = $this->get($url)->assertOk();
        preg_match('/<title>(.*?)<\/title>/s', $response->getContent(), $matches);
        expect($matches[1])->toEndWith(' | Alabang Health Center')->not->toContain('Laravel');
    }
});

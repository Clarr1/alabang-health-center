<?php

use App\Livewire\UsersRoles;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\Queue;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Services\DigitalPrescriptions;
use App\Services\ProfessionalInformation;
use Database\Factories\MedicalRecordFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** @param array{role?: string, first_name?: ?string, middle_name?: ?string, last_name?: ?string, name?: string, is_active?: bool, professional_title?: ?string, professional_credentials?: ?string, professional_status?: string, professional_revision?: int} $attributes */
function professionalDoctor(array $attributes = []): User
{
    return User::factory()->create(array_replace([
        'role' => 'Doctor', 'first_name' => 'Clara', 'middle_name' => null, 'last_name' => 'Dela Cruz',
    ], $attributes));
}

function issueProfessionalPrescription(User $doctor, string $service): Prescription
{
    $queue = Queue::factory()->create(['service' => $service, 'consulting_doctor_id' => $doctor->getKey()]);
    $attributes = ['queue_id' => $queue->getKey(), 'patient_id' => $queue->patient_id, 'handled_by' => $doctor->getKey()];
    $record = match ($service) {
        'Pre-Natal' => PrenatalRecord::factory()->create($attributes),
        'Vaccine' => VaccineRecord::factory()->create($attributes),
        default => MedicalRecordFactory::new()->create($attributes),
    };

    return DB::transaction(fn (): Prescription => app(DigitalPrescriptions::class)->create($record, [[
        'name' => 'Test medicine', 'dosage' => 'Test dose', 'frequency' => 'Test frequency',
        'duration' => 'Test duration', 'quantity' => '1',
    ]]));
}

it('shows professional information only to healthcare personnel', function (string $role, bool $allowed) {
    $user = User::factory()->create(['role' => $role]);
    $response = $this->actingAs($user)->get(route('profile.edit'))->assertOk();
    if ($allowed) {
        $response->assertSee('Professional Information')->assertSee('Unverified');
    } else {
        $response->assertDontSee('professional_title');
        $this->patch(route('profile.professional-information.update'), ['professional_title' => 'Dr.'])->assertForbidden();
    }
})->with([['Doctor', true], ['Admin', false], ['Local Health Unit Staff', false]]);

it('saves sanitized own details as pending and ignores forged ownership and verification', function () {
    $doctor = professionalDoctor();
    $other = professionalDoctor();
    $this->actingAs($doctor)->patch(route('profile.professional-information.update'), [
        'professional_title' => ' <b>Dr.</b> ', 'professional_credentials' => ' , MD, MD ,, PhD, ',
        'user_id' => $other->getKey(), 'professional_status' => 'approved', 'professional_reviewed_by' => $other->getKey(),
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));
    $doctor->refresh();
    expect($doctor->professional_title)->toBe('Dr.')->and($doctor->professional_credentials)->toBe('MD, PhD')
        ->and($doctor->professional_status)->toBe('pending')->and($doctor->professional_revision)->toBe(1)
        ->and($doctor->professional_reviewed_by)->toBeNull()->and($doctor->prescriptionName())->toBe('Clara Dela Cruz')
        ->and($other->fresh()->professional_title)->toBeNull();
    $this->get(route('profile.edit'))->assertSee('value="Dr."', false)->assertSee('value="MD, PhD"', false)->assertSee('Pending');
});

it('validates invalid and excessive professional information', function (string $field, mixed $value) {
    $doctor = professionalDoctor();
    $this->actingAs($doctor)->patch(route('profile.professional-information.update'), [$field => $value])
        ->assertSessionHasErrors($field);
    expect($doctor->fresh()->professional_status)->toBe('unverified');
})->with([
    ['professional_title', str_repeat('x', 51)], ['professional_credentials', str_repeat('x', 101)],
    ['professional_title', ['Dr.']], ['professional_credentials', 'MD;alert(1)'],
]);

it('requires authentication and rejects inactive healthcare personnel', function () {
    $this->patch(route('profile.professional-information.update'), [])->assertRedirect(route('login'));
    $this->actingAs(professionalDoctor(['is_active' => false]))
        ->patch(route('profile.professional-information.update'), ['professional_title' => 'Dr.'])->assertForbidden();
});

it('allows admin review and delivers persistent approval or rejection notifications', function (string $decision) {
    $doctor = professionalDoctor(['professional_title' => 'Dr.', 'professional_credentials' => 'MD', 'professional_status' => 'pending', 'professional_revision' => 1]);
    $admin = User::factory()->create(['role' => 'Admin']);
    Livewire::actingAs($admin)->test(UsersRoles::class)->assertSee('Credentials: MD')
        ->call('reviewProfessionalInformation', $doctor->getKey(), 1, $decision)->assertHasNoErrors();
    $doctor->refresh();
    expect($doctor->professional_status)->toBe($decision)->and($doctor->professional_reviewed_by)->toBe($admin->getKey())
        ->and($doctor->professional_reviewed_at)->not->toBeNull()
        ->and($doctor->professionalReviewer->is($admin))->toBeTrue()
        ->and($doctor->unreadNotifications()->count())->toBe(1)
        ->and($doctor->notifications()->sole()->data['status'])->toBe($decision);
    $this->actingAs($doctor)->get(route('dashboard'))->assertSee('view notification');
    $this->get(route('profile.edit'))->assertSee('Your professional information was '.$decision.'.');
    expect($doctor->unreadNotifications()->count())->toBe(0);
})->with(['approved', 'rejected']);

it('requires new approval after changes and prevents stale or repeated reviews', function () {
    $doctor = professionalDoctor();
    $admin = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($doctor)->patch(route('profile.professional-information.update'), ['professional_title' => 'Dr.', 'professional_credentials' => 'MD']);
    $review = Livewire::actingAs($admin)->test(UsersRoles::class);
    $this->actingAs($doctor)->patch(route('profile.professional-information.update'), ['professional_title' => 'Dr.', 'professional_credentials' => 'PhD']);
    Livewire::actingAs($admin);
    $review->call('reviewProfessionalInformation', $doctor->getKey(), 1, 'approved')->assertHasErrors('professionalReview');
    expect($doctor->fresh()->professional_status)->toBe('pending');
    $review->call('reviewProfessionalInformation', $doctor->getKey(), 2, 'approved')->assertHasNoErrors()
        ->call('reviewProfessionalInformation', $doctor->getKey(), 2, 'rejected')->assertHasErrors('professionalReview');
    $this->actingAs($doctor)->patch(route('profile.professional-information.update'), ['professional_title' => 'Dr.', 'professional_credentials' => 'PhD']);
    expect($doctor->fresh()->professional_status)->toBe('approved');
    $this->patch(route('profile.professional-information.update'), ['professional_credentials' => 'MD'])->assertSessionHasNoErrors();
    expect($doctor->fresh()->professional_status)->toBe('pending')->and($doctor->fresh()->professional_reviewed_by)->toBeNull()
        ->and($doctor->fresh()->prescriptionName())->toBe('Clara Dela Cruz');
    $this->patch(route('profile.professional-information.update'), ['professional_title' => '', 'professional_credentials' => '']);
    expect($doctor->fresh()->professional_status)->toBe('unverified')->and($doctor->fresh()->professional_credentials)->toBeNull();
});

it('reauthorizes admin review on every call', function (string $role, bool $active) {
    $doctor = professionalDoctor(['professional_title' => 'Dr.', 'professional_status' => 'pending', 'professional_revision' => 1]);
    $admin = User::factory()->create(['role' => 'Admin']);
    $form = Livewire::actingAs($admin)->test(UsersRoles::class);
    $admin->forceFill(['role' => $role, 'is_active' => $active])->save();
    $form->call('reviewProfessionalInformation', $doctor->getKey(), 1, 'approved')->assertForbidden();
    expect($doctor->fresh()->professional_status)->toBe('pending')->and($doctor->notifications()->count())->toBe(0);
})->with([['Doctor', true], ['Local Health Unit Staff', true], ['Admin', false]]);

it('formats optional approved title and credentials without duplicated punctuation', function (?string $title, ?string $credentials, string $expected) {
    $doctor = professionalDoctor(['professional_title' => $title, 'professional_credentials' => $credentials, 'professional_status' => 'approved']);
    expect($doctor->prescriptionName())->toBe($expected);
})->with([
    ['Dr.', 'MD', 'Dr. Clara Dela Cruz, MD'], ['Dr.', null, 'Dr. Clara Dela Cruz'],
    [null, 'MD', 'Clara Dela Cruz, MD'], [null, null, 'Clara Dela Cruz'],
]);

it('avoids repeating approved title or credentials already in a legacy name', function (string $name, string $credentials) {
    $doctor = professionalDoctor(['first_name' => null, 'last_name' => null, 'name' => $name,
        'professional_title' => 'Dr.', 'professional_credentials' => $credentials, 'professional_status' => 'approved']);
    expect($doctor->prescriptionName())->toBe('Dr. Clara Dela Cruz, '.$credentials);
})->with([['Dr. Dr. Clara Dela Cruz, MD, MD', 'MD'], ['Dr. Clara Dela Cruz, MD', 'MD, PhD']]);

it('excludes unapproved details from each clinical service', function (string $service, string $status) {
    $doctor = professionalDoctor(['professional_title' => 'Dr.', 'professional_credentials' => 'MD', 'professional_status' => $status]);
    $this->actingAs($doctor);
    $prescription = issueProfessionalPrescription($doctor, $service);
    expect($prescription->doctor_name)->toBe('Clara Dela Cruz');
    $this->get(route('prescriptions.show', $prescription))->assertOk()
        ->assertSee('<p class="doctor-name">Clara Dela Cruz</p>', false)
        ->assertSee('<p class="signature-name">Clara Dela Cruz</p>', false);
})->with(['General Check-up', 'Pre-Natal', 'Vaccine'])->with(['pending', 'rejected', 'unverified']);

it('freezes approved identity for every service in the shared view print pdf and history', function (string $service) {
    $doctor = professionalDoctor(['professional_title' => 'Dr.', 'professional_credentials' => 'MD', 'professional_status' => 'pending', 'professional_revision' => 1]);
    $admin = User::factory()->create(['role' => 'Admin']);
    app(ProfessionalInformation::class)->review($admin, $doctor->getKey(), 1, 'approved');
    $this->actingAs($doctor);
    $prescription = issueProfessionalPrescription($doctor, $service);
    expect($prescription->doctor_name)->toBe('Dr. Clara Dela Cruz, MD');
    $this->patch(route('profile.professional-information.update'), ['professional_credentials' => 'PhD']);
    $this->patch(route('profile.update'), ['name' => 'Changed Full Name', 'email' => $doctor->email])->assertSessionHasNoErrors();
    app(ProfessionalInformation::class)->review($admin, $doctor->getKey(), 2, 'approved');
    $this->actingAs($admin);
    foreach ([[], ['print' => 1]] as $parameters) {
        $response = $this->get(route('prescriptions.show', ['prescription' => $prescription, ...$parameters]))->assertOk();
        expect(substr_count($response->getContent(), 'Dr. Clara Dela Cruz, MD'))->toBe(2);
        $response->assertDontSee('Changed Full Name')->assertDontSee('PhD');
    }
    $pdf = $this->get(route('prescriptions.pdf', $prescription))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF');
    $prescription->refresh();
    expect($prescription->recordSummary())->toContain('Dr. Clara Dela Cruz, MD')->and($prescription->doctor_id)->toBe($doctor->getKey());
    $html = view('prescriptions.document', ['prescription' => $prescription, 'patient' => $prescription->originRecord()->patient, 'age' => 30])->render();
    expect(substr_count($html, 'Dr. Clara Dela Cruz, MD'))->toBe(2);
    $this->actingAs($doctor);
    $next = issueProfessionalPrescription($doctor, $service);
    expect($next->doctor_name)->toBe('Changed Full Name, PhD')->and($prescription->fresh()->doctor_name)->toBe('Dr. Clara Dela Cruz, MD');
})->with(['General Check-up', 'Pre-Natal', 'Vaccine']);

it('keeps existing prescription snapshots unchanged when credentials are later approved', function () {
    $prescription = Prescription::factory()->create();
    $original = $prescription->refresh()->getAttributes();
    $doctor = $prescription->doctor;
    app(ProfessionalInformation::class)->submit($doctor, 'Dr.', 'MD');
    app(ProfessionalInformation::class)->review(User::factory()->create(['role' => 'Admin']), $doctor->getKey(), 1, 'approved');
    expect($prescription->fresh()->getAttributes())->toBe($original);
});

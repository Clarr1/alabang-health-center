<?php

use App\Livewire\PatientTable;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Services\PatientCard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('opens existing patient details from signed cards without changing directory state or records', function (string $role) {
    $patient = PatientInformation::factory()->create();
    $other = PatientInformation::factory()->create(['first_name' => 'UniqueManualSearch']);
    $before = PatientInformation::orderBy('patient_id')->get()->toArray();
    $component = Livewire::actingAs(User::factory()->create(['role' => $role]))->test(PatientTable::class)
        ->set('search', 'unmatched manual search')->set('sex', 'Male')->set('recordStatus', 'Active')->set('lastVisit', 'never')
        ->call('viewPatient', $other->patient_id)
        ->call('scanQr', app(PatientCard::class)->qrPayload($patient))
        ->assertReturned(true)->assertHasNoErrors()->assertSet('selectedPatientId', $patient->patient_id)
        ->assertSet('showPatientModal', true)->assertSee('Patient Details')->assertSee($patient->address)
        ->assertSet('search', 'unmatched manual search')->assertSet('sex', 'Male')->assertSet('lastVisit', 'never')->assertSet('recordStatus', 'Active')
        ->assertNoRedirect();
    if ($role !== 'Admin') {
        $component->assertDontSee('Recent Vital Signs')->assertDontSee('Medical Records');
    }
    $component->call('closePatientModal')->set('search', 'UniqueManualSearch')->set('sex', '')->set('lastVisit', '');
    expect($component->get('patients')->modelKeys())->toBe([$other->patient_id])
        ->and(PatientInformation::orderBy('patient_id')->get()->toArray())->toBe($before)
        ->and(Queue::count())->toBe(0);
})->with(['Admin', 'Local Health Unit Staff']);

it('rejects invalid or tampered cards without showing patient details', function (string $payload) {
    Livewire::actingAs(User::factory()->create())->test(PatientTable::class)
        ->call('scanQr', $payload)->assertReturned(false)->assertHasErrors('qr')
        ->assertSee('Invalid QR code')->assertSet('selectedPatientId', null)->assertSet('showPatientModal', false);
    expect(PatientInformation::count())->toBe(0)->and(Queue::count())->toBe(0);
})->with(['', 'Maria Santos', 'AHC:patient:1', 'AHC:patient:1:'.str_repeat('0', 64), str_repeat('x', 129)]);

it('reports signed cards for patients who no longer exist and allows a subsequent valid scan', function () {
    $missing = PatientInformation::factory()->create();
    $payload = app(PatientCard::class)->qrPayload($missing);
    $missing->delete();
    $patient = PatientInformation::factory()->create();
    Livewire::actingAs(User::factory()->create())->test(PatientTable::class)
        ->call('scanQr', $payload)->assertReturned(false)->assertSee('No registered patient matches this card.')
        ->assertSet('showPatientModal', false)->call('scanQr', app(PatientCard::class)->qrPayload($patient))
        ->assertReturned(true)->assertHasNoErrors('qr')->assertSet('selectedPatientId', $patient->patient_id);
});

it('authorizes every QR lookup including permissions revoked after page load', function (string $role, bool $active) {
    $patient = PatientInformation::factory()->create();
    $user = User::factory()->create();
    $component = Livewire::actingAs($user)->test(PatientTable::class);
    $user->forceFill(['role' => $role, 'is_active' => $active])->saveQuietly();
    $component->call('scanQr', app(PatientCard::class)->qrPayload($patient))->assertForbidden();
})->with([['Doctor', true], ['Admin', false]]);

it('denies unauthenticated QR lookup', function () {
    $patient = PatientInformation::factory()->create();
    (new PatientTable)->scanQr(app(PatientCard::class)->qrPayload($patient));
})->throws(AuthorizationException::class);

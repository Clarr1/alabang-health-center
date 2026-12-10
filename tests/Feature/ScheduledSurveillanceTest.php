<?php

use App\Livewire\MedicalRecordDetails;
use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\Queue;
use App\Models\SurveillanceClassification;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\Symptom;
use App\Models\User;
use App\Services\QueueWorkflow;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEligibility;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue as BusQueue;
use Livewire\Livewire;

beforeEach(function () {
    BusQueue::fake();
    Http::preventStrayRequests();
    config(['textbee.enabled' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-12-02 06:00:00', 'UTC'));
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'Scheduled regression syndrome', 'description' => null, 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Fever')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'Isolated scheduled regression fixture.',
    ]);
    app(SurveillanceAdministration::class)->approve($rule->id);
});

function completeScheduledConsultation(): MedicalRecord
{
    $doctor = User::factory()->create(['role' => 'Doctor']);
    test()->actingAs($doctor);
    $queue = Queue::factory()->create(['status' => 'In Consultation', 'consulting_doctor_id' => $doctor->user_id]);
    $queue->patient->update(['surveillance_residence' => 'Alabang']);
    $vital = VitalSignFactory::new()->create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id]);

    $record = app(QueueWorkflow::class)->saveMedicalRecord($queue->queue_id, $queue->patient_id, $vital->vital_id,
        function () use ($queue, $vital): MedicalRecord {
            $record = MedicalRecordFactory::new()->create([
                'queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'vital_signs_id' => $vital->vital_id,
            ]);
            $symptom = Symptom::where('name', 'Fever')->firstOrFail();
            $record->symptoms()->attach($symptom->id, ['symptom_name' => $symptom->name]);

            return $record;
        });
    app(SurveillanceEligibility::class)->review($record->fresh(), 'Clinical', 'Alabang', 'Isolated positive clinical eligibility fixture with independently supplied residency evidence.');

    return $record;
}

it('classifies completed consultations immediately but waits for the configured scheduler interval to detect', function () {
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    $record = completeScheduledConsultation();
    expect($record->queue->status)->toBe('Completed')->and($record->classifications()->sole()->matches)->toBeTrue()
        ->and(SurveillanceRun::count())->toBe(1)->and(SurveillanceRun::sole()->results()->sole()->observed)->toBe(0);
    BusQueue::assertNotPushed('App\\Jobs\\ProcessSurveillanceConsultation');
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::count())->toBe(1);
    $this->travel((int) SurveillanceSetting::current()['frequency_minutes'])->minutes();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    $latest = SurveillanceRun::latest('id')->firstOrFail();
    expect(SurveillanceRun::count())->toBe(2)->and($latest->source)->toBe('scheduled')
        ->and($latest->results()->sole()->observed)->toBe(1)
        ->and($latest->window_start->diffInHours($latest->window_end))->toBe(48.0);
    Http::assertNothingSent();
});

it('rolls back consultation classification with the enclosing transaction without dispatching detection', function () {
    DB::beginTransaction();
    completeScheduledConsultation();
    expect(SurveillanceClassification::count())->toBe(1);
    DB::rollBack();
    expect(MedicalRecord::count())->toBe(0)->and(SurveillanceClassification::count())->toBe(0)->and(SurveillanceRun::count())->toBe(0);
    BusQueue::assertNotPushed('App\\Jobs\\ProcessSurveillanceConsultation');
});

it('refreshes saved dashboard snapshots through Livewire polling while retaining charts and unsaved review state', function () {
    $dashboard = Livewire::test(SyndromicSurveillance::class)->set('notes', 'Unsaved investigation draft')->set('statusFilter', 'New');
    completeScheduledConsultation();
    $this->travel(1)->minutes();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    $dashboard->call('$refresh')->assertSet('notes', 'Unsaved investigation draft')->assertSet('statusFilter', 'New')
        ->assertViewHas('latest', fn ($run): bool => $run->id === SurveillanceRun::sole()->id)
        ->assertSee('wire:poll.60s', false)->assertDontSee('surveillanceRealtime', false)
        ->assertSee('surveillanceCharts(', false)->assertSee('Case pattern over time');
    $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-surveillance'])->assertNotFound();
});

it('preserves symptom-removal corrections without queuing detection or overwriting the original symptoms', function () {
    $record = completeScheduledConsultation();
    Livewire::test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->getKey())->set('addendumType', 'correction')
        ->set('correctedField', 'symptoms')->set('correctedValue', '')
        ->set('correctionReason', 'The original symptom was entered in error.')
        ->call('saveAddendum')->assertHasNoErrors();
    expect(MedicalRecordAddendum::sole()->corrected_value)->toBe('')->and($record->symptoms()->count())->toBe(1)
        ->and(SurveillanceRun::count())->toBe(0);
    $this->travel(1)->minutes();
    $this->artisan('surveillance:detect --scheduled')->assertSuccessful();
    expect(SurveillanceRun::sole()->results()->sole()->observed)->toBe(0);
    BusQueue::assertNotPushed('App\\Jobs\\ProcessSurveillanceConsultation');
});

it('keeps dashboard access independent of broadcasting permissions', function (string $role, bool $active, int $status) {
    $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]));
    $this->get(route('surveillance.index'))->assertStatus($status);
})->with([
    ['Admin', true, 200], ['Doctor', true, 200], ['Local Health Unit Staff', true, 403], ['Doctor', false, 403],
]);

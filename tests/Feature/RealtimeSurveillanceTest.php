<?php

use App\Events\SurveillanceUpdated;
use App\Jobs\ProcessSurveillanceConsultation;
use App\Livewire\MedicalRecordDetails;
use App\Livewire\SyndromicSurveillance;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\Symptom;
use App\Models\User;
use App\Services\QueueWorkflow;
use App\Services\SurveillanceAdministration;
use App\Services\SurveillanceEngine;
use App\Services\SurveillanceReview;
use App\Services\SyndromeClassifier;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue as BusQueue;
use Livewire\Livewire;

beforeEach(function () {
    $this->markTestSkipped('Historical real-time implementation retired; see ScheduledSurveillanceTest for the restored workflow.');
    BusQueue::fake();
    Event::fake([SurveillanceUpdated::class]);
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
});

function realtimeSurveillanceRecord(): MedicalRecord
{
    $rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'Realtime test syndrome', 'description' => null, 'is_active' => true,
        'symptom_ids' => [Symptom::where('name', 'Fever')->value('id')], 'minimum_matches' => 1,
        'applies_from' => now('Asia/Manila')->subWeeks(14)->toDateString(), 'rationale' => 'Isolated surveillance regression fixture.',
    ]);
    app(SurveillanceAdministration::class)->approve($rule->id);
    $record = MedicalRecordFactory::new()->create(['encounter_at' => now()->subHour()]);
    $record->patient->update(['surveillance_residence' => 'Alabang', 'residence_verified_at' => now()]);
    $record->symptoms()->attach(Symptom::where('name', 'Fever')->value('id'), ['symptom_name' => 'Fever']);

    return $record;
}

function completeRealtimeConsultation(): MedicalRecord
{
    $doctor = User::factory()->create(['role' => 'Doctor']);
    test()->actingAs($doctor);
    $queue = Queue::factory()->create(['status' => 'In Consultation', 'consulting_doctor_id' => $doctor->user_id]);
    $vital = VitalSignFactory::new()->create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id]);

    return app(QueueWorkflow::class)->saveMedicalRecord($queue->queue_id, $queue->patient_id, $vital->vital_id,
        fn (): MedicalRecord => MedicalRecordFactory::new()->create([
            'queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'vital_signs_id' => $vital->vital_id,
        ]));
}

it('queues completed consultations only after the enclosing transaction commits', function () {
    DB::beginTransaction();
    $record = completeRealtimeConsultation();
    BusQueue::assertNotPushed(ProcessSurveillanceConsultation::class);
    DB::commit();
    BusQueue::assertPushed(ProcessSurveillanceConsultation::class, fn ($job): bool => $job->recordId === $record->getKey()
        && $job->connection === 'database' && $job->queue === 'surveillance');
});

it('does not queue consultations when the enclosing transaction rolls back', function () {
    DB::beginTransaction();
    completeRealtimeConsultation();
    DB::rollBack();
    BusQueue::assertNotPushed(ProcessSurveillanceConsultation::class);
    expect(MedicalRecord::count())->toBe(0);
});

it('retains the completed consultation when surveillance queue dispatch fails', function () {
    BusQueue::shouldReceive('connection')->with('database')->andThrow(new RuntimeException('Surveillance queue unavailable'));
    $record = completeRealtimeConsultation();
    expect($record->fresh())->not->toBeNull()->and($record->queue->status)->toBe('Completed');
});

it('evaluates committed cases immediately and deduplicates retried processing and broadcasts', function () {
    $record = realtimeSurveillanceRecord();
    $job = new ProcessSurveillanceConsultation($record->getKey());
    $job->handle(app(SurveillanceEngine::class), app(SyndromeClassifier::class));
    $job->handle(app(SurveillanceEngine::class), app(SyndromeClassifier::class));
    expect(SurveillanceRun::count())->toBe(1)
        ->and(SurveillanceRun::sole()->results()->sole()->observed)->toBe(1)
        ->and(SurveillanceRun::sole()->results()->sole()->outcome)->toBe('Insufficient Data')
        ->and(SurveillanceAlert::count())->toBe(0);
    Event::assertDispatchedTimes(SurveillanceUpdated::class, 1);
});

it('retries busy detection without writing partial results', function () {
    $record = realtimeSurveillanceRecord();
    $lock = Cache::lock('syndromic-surveillance-detection', 60);
    $lock->get();
    try {
        expect(fn () => (new ProcessSurveillanceConsultation($record->getKey()))->handle(app(SurveillanceEngine::class), app(SyndromeClassifier::class)))
            ->toThrow(RuntimeException::class, 'Surveillance is busy');
        expect(SurveillanceRun::sole()->results()->count())->toBe(0);
        Event::assertNotDispatched(SurveillanceUpdated::class);
    } finally {
        $lock->release();
    }
    (new ProcessSurveillanceConsultation($record->getKey()))->handle(app(SurveillanceEngine::class), app(SyndromeClassifier::class));
    expect(SurveillanceRun::where('status', 'Completed')->count())->toBe(1);
});

it('suppresses repeated unchanged broadcasts and excludes historical replay notifications', function () {
    realtimeSurveillanceRecord();
    $this->travelTo(CarbonImmutable::now('UTC')->startOfSecond());
    $engine = app(SurveillanceEngine::class);
    $engine->run('console');
    $engine->run('console');
    $engine->run('console', CarbonImmutable::now('UTC')->subDay());
    Event::assertDispatchedTimes(SurveillanceUpdated::class, 1);
});

it('applies approved symptom removal without overwriting historical detection evidence', function () {
    $record = realtimeSurveillanceRecord();
    $engine = app(SurveillanceEngine::class);
    $original = $engine->run('console')->results()->sole();
    $evidence = $original->calculation;
    $correction = MedicalRecordAddendum::create([
        'medical_record_id' => $record->getKey(), 'patient_id' => $record->patient_id, 'user_id' => auth()->id(),
        'addendum_type' => 'correction', 'reason' => 'Correction', 'content' => 'Remove incorrect symptom.',
        'corrected_field' => 'symptoms', 'corrected_value' => '', 'status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now(),
    ]);
    BusQueue::assertPushed(ProcessSurveillanceConsultation::class, fn ($job): bool => $job->correctionId === $correction->id);
    (new ProcessSurveillanceConsultation($record->getKey(), $correction->id))->handle($engine, app(SyndromeClassifier::class));
    expect(SurveillanceRun::latest('id')->first()->results()->sole()->observed)->toBe(0)
        ->and($original->fresh()->calculation)->toBe($evidence)->and($original->fresh()->observed)->toBe(1)
        ->and($record->classifications()->count())->toBe(1);
});

it('ignores pending corrections and supplementary addendums', function (string $type, string $status) {
    $record = realtimeSurveillanceRecord();
    MedicalRecordAddendum::create([
        'medical_record_id' => $record->getKey(), 'patient_id' => $record->patient_id, 'user_id' => auth()->id(),
        'addendum_type' => $type, 'reason' => 'Correction', 'content' => 'Supplementary evidence only.',
        'corrected_field' => 'symptoms', 'corrected_value' => '', 'status' => $status,
    ]);
    BusQueue::assertNotPushed(ProcessSurveillanceConsultation::class);
    expect(app(SurveillanceEngine::class)->run('console')->results()->sole()->observed)->toBe(1);
})->with([['correction', 'pending'], ['supplementary', 'approved']]);

it('queues reprocessing when the supervising doctor quietly approves a pending correction', function () {
    $record = realtimeSurveillanceRecord();
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $correction = MedicalRecordAddendum::create([
        'medical_record_id' => $record->getKey(), 'patient_id' => $record->patient_id, 'user_id' => auth()->id(),
        'addendum_type' => 'correction', 'reason' => 'Correction', 'content' => 'Correct structured symptom list.',
        'corrected_field' => 'symptoms', 'corrected_value' => 'Cough', 'status' => 'pending', 'supervising_physician_id' => $doctor->user_id,
    ]);
    BusQueue::assertNotPushed(ProcessSurveillanceConsultation::class);
    Livewire::actingAs($doctor)->test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('approveCorrection', $correction->id)->assertHasNoErrors();
    BusQueue::assertPushed(ProcessSurveillanceConsultation::class, fn ($job): bool => $job->correctionId === $correction->id);
    expect($correction->fresh()->status)->toBe('approved');
});

it('allows the correction form to remove every structured symptom while retaining the original entry', function () {
    $record = completeRealtimeConsultation();
    $symptom = Symptom::where('name', 'Fever')->firstOrFail();
    $record->symptoms()->attach($symptom->id, ['symptom_name' => $symptom->name]);
    Livewire::test(MedicalRecordDetails::class, ['record' => $record->patient])
        ->call('openAddendum', $record->getKey())->set('addendumType', 'correction')
        ->set('correctedField', 'symptoms')->set('correctedValue', '')
        ->set('correctionReason', 'The original symptom was entered in error.')
        ->call('saveAddendum')->assertHasNoErrors();
    $correction = MedicalRecordAddendum::sole();
    expect($correction->status)->toBe('approved')->and($correction->corrected_value)->toBe('')
        ->and($record->symptoms()->count())->toBe(1);
    BusQueue::assertPushed(ProcessSurveillanceConsultation::class, fn ($job): bool => $job->correctionId === $correction->id);
});

it('broadcasts committed alert reviews and suppresses rolled back review notifications', function () {
    realtimeSurveillanceRecord();
    $result = app(SurveillanceEngine::class)->run('console')->results()->sole();
    $alert = SurveillanceAlert::create([
        'reference' => 'REALTIME-REVIEW', 'surveillance_result_id' => $result->id, 'syndrome_category_id' => $result->syndrome_category_id,
        'syndrome' => $result->syndrome_name, 'status' => 'New', 'mode' => 'development', 'snapshot' => [],
        'peak_count' => 1, 'first_detected_at' => now(), 'last_qualifying_at' => now(),
    ])->refresh();
    DB::beginTransaction();
    try {
        app(SurveillanceReview::class)->record($alert->id, $alert->version, 'Under Review', 'Review draft rolled back.', null, null);
    } finally {
        DB::rollBack();
    }
    Event::assertNotDispatched(SurveillanceUpdated::class, fn ($event): bool => $event->alertId === $alert->id);
    app(SurveillanceReview::class)->record($alert->id, $alert->version, 'Under Review', 'Committed investigation review.', null, null);
    Event::assertDispatched(SurveillanceUpdated::class, fn ($event): bool => $event->alertId === $alert->id);
});

it('authorizes each active admin and doctor session on the shared private channel', function (string $role) {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-id']);
    Broadcast::purge();
    require base_path('routes/channels.php');
    foreach (range(1, 2) as $session) {
        $this->actingAs(User::factory()->create(['role' => $role]))->postJson('/broadcasting/auth', [
            'socket_id' => $session.'.123', 'channel_name' => 'private-surveillance',
        ])->assertOk()->assertJsonStructure(['auth']);
    }
})->with(['Admin', 'Doctor']);

it('denies staff inactive and unauthorized subscriptions', function (string $role, bool $active) {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-id']);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]))->postJson('/broadcasting/auth', [
        'socket_id' => '123.456', 'channel_name' => 'private-surveillance',
    ])->assertForbidden();
})->with([['Local Health Unit Staff', true], ['Doctor', false]]);

it('denies unauthenticated channel subscriptions', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-id']);
    Broadcast::purge();
    require base_path('routes/channels.php');
    auth()->logout();
    $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-surveillance'])->assertForbidden();
});

it('broadcasts only invalidation identifiers without medical data', function () {
    $event = new SurveillanceUpdated(12, 34);
    expect($event->broadcastWith())->toBe(['run_id' => 12, 'alert_id' => 34])
        ->and($event->broadcastOn()[0]->name)->toBe('private-surveillance')
        ->and($event->broadcastQueue())->toBe('broadcasts')->and($event->connection)->toBe('database');
});

it('refreshes saved dashboard data without resetting filters or review drafts', function () {
    $record = realtimeSurveillanceRecord();
    $dashboard = Livewire::test(SyndromicSurveillance::class)->set('notes', 'Unsaved investigation draft')->set('statusFilter', 'New');
    (new ProcessSurveillanceConsultation($record->getKey()))->handle(app(SurveillanceEngine::class), app(SyndromeClassifier::class));
    $dashboard->call('synchronize')->assertSet('notes', 'Unsaved investigation draft')->assertSet('statusFilter', 'New')
        ->assertViewHas('latest', fn ($run): bool => $run->id === SurveillanceRun::sole()->id)
        ->assertSee('x-data="surveillanceRealtime"', false)->assertDontSee('wire:poll.60s', false);
});

it('retains detection when enqueueing a broadcast fails', function () {
    $record = realtimeSurveillanceRecord();
    Event::shouldReceive('dispatch')->byDefault()->andReturnNull();
    Event::shouldReceive('dispatch')->with(Mockery::type(SurveillanceUpdated::class))->once()
        ->andThrow(new RuntimeException('WebSocket queue unavailable'));
    expect(app(SurveillanceEngine::class)->run('console')->status)->toBe('Completed');
});

it('keeps the Alabang geographic restriction for event driven evaluation', function () {
    $record = realtimeSurveillanceRecord();
    $record->patient->update(['surveillance_residence' => 'Outside Alabang']);
    (new ProcessSurveillanceConsultation($record->getKey()))->handle(app(SurveillanceEngine::class), app(SyndromeClassifier::class));
    expect(SurveillanceRun::sole()->results()->sole()->observed)->toBe(0);
});

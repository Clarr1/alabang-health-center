<?php

use App\Jobs\RefreshSurveillanceSms;
use App\Jobs\SendSurveillanceSms;
use App\Livewire\DetectionSettings;
use App\Models\AuditLog;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\SurveillanceSetting;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\SurveillanceSms;
use App\Services\TextBee;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    config(['surveillance.demo' => false, 'textbee.enabled' => true, 'textbee.api_key' => 'test-key', 'textbee.device_id' => 'test-device']);
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $this->sms = app(SurveillanceSms::class);
    $this->sms->saveSettings(['enabled' => true, 'mode' => 'Test', 'cho' => '+639171234567', 'test' => '+639181234567', 'authorized' => false]);
});

function smsAlert(string $outcome = 'Alert', float $probability = 0.001): SurveillanceAlert
{
    $category = SyndromeCategory::factory()->create();
    $run = SurveillanceRun::create([
        'source' => 'scheduled', 'window_start' => now('UTC')->subHours(48), 'window_end' => now('UTC'),
        'settings' => ['alpha' => 0.01], 'status' => 'Completed',
    ]);
    $result = $run->results()->create([
        'syndrome_category_id' => $category->id, 'syndrome_name' => 'Fever-like', 'observed' => 12,
        'expected' => 2.25, 'adjusted_probability' => $probability, 'outcome' => $outcome, 'reason' => 'Test statistics', 'calculation' => [],
    ]);

    return SurveillanceAlert::create([
        'reference' => 'SMS-'.fake()->uuid(), 'syndrome' => $result->syndrome_name, 'mode' => 'development', 'snapshot' => [],
        'peak_count' => 12, 'first_detected_at' => now(), 'last_qualifying_at' => now(),
        'surveillance_result_id' => $result->id, 'syndrome_category_id' => $category->id,
    ])->fresh();
}

function smsSend(SurveillanceAlert $alert): void
{
    (new SendSurveillanceSms($alert->id))->handle(app(TextBee::class), app(SurveillanceSms::class));
}

function smsProvider(string $status = 'accepted'): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([
        '*/gateway/devices/test-device' => Http::response(['data' => ['enabled' => true, 'lastHeartbeat' => now()->toIso8601String()]]),
        '*/gateway/send-sms' => ! ctype_digit($status) ? Http::response(['data' => ['success' => true, 'smsBatchId' => 'batch-1']]) : Http::response([], (int) $status),
        '*/sms-batch/*' => Http::response(['data' => ['messages' => [['recipient' => '+639181234567', 'status' => $status]]]]),
    ]);
}

it('queues one asynchronous SMS per new significant alert without HTTP in consultation processing', function () {
    $alert = smsAlert();
    expect($alert->sms_status)->toBe('Pending');
    $this->sms->enqueue($alert->id);
    $alert->update(['status' => 'Under Review']);
    Queue::assertPushed(SendSurveillanceSms::class, 1);
    Queue::assertPushed(SendSurveillanceSms::class, fn ($job) => $job->connection === 'database' && $job->queue === 'surveillance-sms');
    Http::assertNothingSent();
    expect($alert->sms_notification['recipient'])->toBe('+639181234567')
        ->and($alert->sms_notification['body'])->toContain('TEST ONLY', 'Observed Cases: 12', 'Expected Baseline: 2.25', 'PHT', 'Barangay Alabang', 'not a confirmed outbreak')
        ->and($alert->sms_notification['body'])->not->toContain('+639', 'Patient');
});

it('only notifies significant engine outcomes including the existing below-minimum safeguard', function (string $outcome, float $probability, bool $queued) {
    $alert = smsAlert($outcome, $probability);
    expect($alert->sms_status)->toBe($queued ? 'Pending' : null);
    Queue::assertPushed(SendSurveillanceSms::class, $queued ? 1 : 0);
})->with([['Normal', 0.5, false], ['Watch', 0.02, false], ['Insufficient Data', 0.1, false], ['Alert', 0.5, false], ['Signal', 0.001, true]]);

it('atomically claims simultaneous duplicate jobs and distinguishes accepted from sent and delivered', function () {
    $alert = smsAlert();
    Http::fake(['*/gateway/devices/test-device' => Http::response(['data' => ['enabled' => true]]), '*/gateway/send-sms' => function () use ($alert) {
        smsSend($alert);

        return Http::response(['data' => ['success' => true, 'smsBatchId' => 'batch-1']]);
    }]);
    smsSend($alert);
    smsSend($alert);
    Http::assertSentCount(2);
    expect($alert->fresh()->sms_status)->toBe('Submitted')->and($alert->fresh()->sms_notification)->not->toHaveKey('sent_at');
    $this->travel(5)->minutes();
    smsProvider('sent');
    (new RefreshSurveillanceSms($alert->id))->handle(app(TextBee::class), $this->sms);
    expect($alert->fresh()->sms_status)->toBe('Sent')->and($alert->fresh()->sms_notification)->toHaveKey('sent_at');
    $this->travel(5)->minutes();
    smsProvider('delivered');
    (new RefreshSurveillanceSms($alert->id))->handle(app(TextBee::class), $this->sms);
    expect($alert->fresh()->sms_status)->toBe('Delivered')->and($alert->fresh()->status)->toBe('New');
    expect(fn () => $this->sms->retry($alert->id))->toThrow(ValidationException::class);
});

it('bounds known safe retries for rate limits and device connectivity failures', function () {
    $alert = smsAlert();
    smsProvider('429');
    for ($attempt = 0; $attempt < 3; $attempt++) {
        smsSend($alert);
        $this->travel(20)->minutes();
    }
    smsSend($alert);
    expect($alert->fresh()->sms_status)->toBe('Failed')->and($alert->fresh()->sms_notification['attempts'])->toBe(3)
        ->and($alert->fresh()->sms_notification['history'])->toHaveCount(3)->and($alert->fresh()->status)->toBe('New');
    Http::assertSentCount(6);
    $this->sms->retry($alert->id);
    expect($alert->fresh()->sms_status)->toBe('Pending')->and(AuditLog::where('record_description', 'SMS manual retry')->count())->toBe(1);
});

it('does not resend ambiguous timeouts server errors or malformed successes', function (string $failure) {
    $alert = smsAlert();
    Http::fake([
        '*/gateway/devices/test-device' => Http::response(['data' => ['enabled' => true]]),
        '*/gateway/send-sms' => match ($failure) {
            'timeout' => Http::failedConnection(),
            'server' => Http::response([], 503),
            default => Http::response(['data' => ['success' => true]]),
        },
    ]);
    smsSend($alert);
    smsSend($alert);
    expect($alert->fresh()->sms_status)->toBe('Uncertain');
    Http::assertSentCount(2);
    expect(fn () => $this->sms->retry($alert->id))->toThrow(ValidationException::class);
})->with(['timeout', 'server', 'malformed']);

it('preserves failed history and suppresses changed configuration before sending', function () {
    $alert = smsAlert();
    $this->sms->saveSettings(['enabled' => false, 'mode' => 'Test', 'cho' => '+639171234567', 'test' => '+639181234567', 'authorized' => false]);
    smsSend($alert);
    expect($alert->fresh()->sms_status)->toBe('Failed')->and($alert->fresh()->sms_notification['outcome'])->toContain('Suppressed');
    Http::assertNothingSent();
    expect(smsAlert()->sms_status)->toBe('Failed');
});

it('recovers pending dispatches and freezes crashed processing jobs without resending', function () {
    $alert = smsAlert();
    $this->artisan('surveillance:sms')->assertSuccessful();
    Queue::assertPushed(SendSurveillanceSms::class, 2);
    $alert->update(['sms_status' => 'Processing', 'sms_due_at' => now()->subMinute()]);
    $this->artisan('surveillance:sms')->assertSuccessful();
    expect($alert->fresh()->sms_status)->toBe('Uncertain');
    Http::assertNothingSent();
});

it('encrypts recipient history and excludes it from model serialization and ordinary surveillance settings', function () {
    $alert = smsAlert();
    expect(DB::table('surveillance_alerts')->where('id', $alert->id)->value('sms_notification'))->not->toContain('+639181234567', 'Fever-like')
        ->and(DB::table('surveillance_settings')->value('sms'))->not->toContain('+639171234567')
        ->and($alert->toArray())->not->toHaveKey('sms_notification')
        ->and(SurveillanceSetting::current())->not->toHaveKey('sms')
        ->and(SurveillanceSetting::find(1)->toArray())->not->toHaveKey('sms');
    Livewire::test(DetectionSettings::class)->assertSee('+63******4567')->assertSee('SMS notification history');
});

it('validates mobile numbers and blocks test sends to the CHO number', function (string $cho, string $test) {
    expect(fn () => $this->sms->saveSettings(['enabled' => true, 'mode' => 'Test', 'cho' => $cho, 'test' => $test, 'authorized' => false]))->toThrow(ValidationException::class);
})->with([['123', '+639181234567'], ['+639171234567', 'invalid'], ['+639171234567', '+639171234567'], ['', '']]);

it('requires authorization and successful current provider testing before operational sending', function () {
    $data = ['enabled' => true, 'mode' => 'Operational', 'cho' => '+639171234567', 'test' => '+639181234567', 'authorized' => true];
    expect(fn () => $this->sms->saveSettings($data))->toThrow(ValidationException::class);
    $alert = smsAlert();
    smsProvider();
    smsSend($alert);
    $this->travel(5)->minutes();
    smsProvider('sent');
    (new RefreshSurveillanceSms($alert->id))->handle(app(TextBee::class), $this->sms);
    expect(fn () => $this->sms->saveSettings([...$data, 'authorized' => false]))->toThrow(ValidationException::class);
    $this->sms->saveSettings($data);
    expect(smsAlert()->sms_notification['recipient'])->toBe('+639171234567');
    config(['textbee.api_key' => 'changed-key']);
    expect(fn () => $this->sms->saveSettings($data))->toThrow(ValidationException::class);
});

it('enforces Admin authorization at all SMS action boundaries', function (string $role, bool $active) {
    $alert = smsAlert();
    $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]));
    expect(fn () => $this->sms->retry($alert->id))->toThrow(AuthorizationException::class);
    expect(fn () => $this->sms->saveSettings(['enabled' => false, 'mode' => 'Test', 'cho' => '', 'test' => '', 'authorized' => false]))->toThrow(AuthorizationException::class);
    $this->get(route('surveillance.settings'))->assertForbidden();
    Livewire::test(DetectionSettings::class)->assertForbidden();
})->with([['Doctor', true], ['Local Health Unit Staff', true], ['Admin', false]]);

it('does not notify from page refreshes or rolled back alert creation', function () {
    $alert = smsAlert();
    Livewire::test(DetectionSettings::class)->call('$refresh')->call('$refresh');
    Queue::assertPushed(SendSurveillanceSms::class, 1);
    DB::beginTransaction();
    smsAlert();
    DB::rollBack();
    Queue::assertPushed(SendSurveillanceSms::class, 1);
    expect(SurveillanceAlert::count())->toBe(1);
});

it('queues controlled tests only to the saved test recipient and logs the Admin action', function () {
    $alert = SurveillanceAlert::withoutEvents(fn () => smsAlert());
    Livewire::test(DetectionSettings::class)->set('smsTestAlertId', (string) $alert->id)->call('queueSmsTest')->assertHasNoErrors();
    expect($alert->fresh()->sms_notification['recipient'])->toBe('+639181234567')
        ->and(AuditLog::where('record_description', 'SMS controlled test queued')->count())->toBe(1);
    Queue::assertPushed(SendSurveillanceSms::class, 1);
    Http::assertNothingSent();
});

it('offers failed never-sent alerts for a controlled test and preserves their history', function () {
    $this->sms->saveSettings(['enabled' => false, 'mode' => 'Test', 'cho' => '+639171234567', 'test' => '+639181234567', 'authorized' => false]);
    $alert = smsAlert();
    $original = $alert->sms_notification;
    expect($alert->sms_status)->toBe('Failed');
    $this->sms->saveSettings(['enabled' => true, 'mode' => 'Test', 'cho' => '+639171234567', 'test' => '+639191234567', 'authorized' => false]);

    $component = Livewire::test(DetectionSettings::class)
        ->assertViewHas('smsTestAlerts', fn ($alerts) => $alerts->modelKeys() === [$alert->id])
        ->set('smsTestAlertId', (string) $alert->id)
        ->call('queueSmsTest')->assertHasNoErrors()
        ->assertViewHas('smsTestAlerts', fn ($alerts) => $alerts->isEmpty());

    $notification = $alert->fresh()->sms_notification;
    expect($alert->fresh()->sms_status)->toBe('Pending')
        ->and($notification['recipient'])->toBe('+639191234567')
        ->and($notification['mode'])->toBe('Test')
        ->and($notification['body'])->toStartWith('TEST ONLY')
        ->and($notification['history'][0]['outcome'])->toBe($original['outcome'])
        ->and($notification['history'][0]['recipient'])->toBe($original['recipient'])
        ->and(AuditLog::where('record_description', 'SMS controlled test queued')->count())->toBe(1);
    $component->call('queueSmsTest')->assertHasErrors('smsTestAlertId');
    Queue::assertPushed(SendSurveillanceSms::class, 1);
    Http::assertNothingSent();
});

it('excludes active uncertain and previously sent notifications from controlled testing', function (string $status, bool $sent) {
    $alert = smsAlert();
    $notification = $alert->sms_notification;
    if ($sent) {
        $notification['sent_at'] = now()->toIso8601String();
    }
    $alert->update(['sms_status' => $status, 'sms_notification' => $notification]);
    Queue::fake();

    Livewire::test(DetectionSettings::class)
        ->assertViewHas('smsTestAlerts', fn ($alerts) => $alerts->isEmpty())
        ->set('smsTestAlertId', (string) $alert->id)
        ->call('queueSmsTest')->assertHasErrors('smsTestAlertId');

    expect($alert->fresh()->sms_status)->toBe($status);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with([['Pending', false], ['Processing', false], ['Submitted', false], ['Uncertain', false], ['Sent', true], ['Delivered', true], ['Failed', true]]);

it('rejects replay and statistically ineligible alerts rather than reporting a queued test', function (string $invalidReason) {
    $alert = SurveillanceAlert::withoutEvents(fn () => smsAlert());
    match ($invalidReason) {
        'replay' => $alert->result->run->update(['is_replay' => true]),
        'probability' => $alert->result->update(['adjusted_probability' => 0.5]),
        'baseline' => $alert->result->update(['expected' => null]),
        'no increase' => $alert->result->update(['observed' => 1]),
        'outcome' => $alert->result->update(['outcome' => 'Watch']),
    };

    Livewire::test(DetectionSettings::class)
        ->assertViewHas('smsTestAlerts', fn ($alerts) => $alerts->isEmpty())
        ->set('smsTestAlertId', (string) $alert->id)
        ->call('queueSmsTest')->assertHasErrors('smsTestAlertId');

    expect($alert->fresh()->sms_status)->toBeNull()
        ->and(AuditLog::where('record_description', 'SMS controlled test queued')->count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with(['replay', 'probability', 'baseline', 'no increase', 'outcome']);

it('identifies disabled server configuration when retrying a failed test', function () {
    $alert = smsAlert();
    $alert->update(['sms_status' => 'Failed']);
    config(['textbee.enabled' => false]);
    Queue::fake();

    Livewire::test(DetectionSettings::class)
        ->set('smsTestAlertId', (string) $alert->id)
        ->call('queueSmsTest')->assertHasErrors('sms')
        ->assertSee('TEXTBEE_ENABLED=true');

    expect($alert->fresh()->sms_status)->toBe('Failed');
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('temporarily defers offline devices without attempting a send', function () {
    $alert = smsAlert();
    Http::fake(['*/gateway/devices/test-device' => Http::response(['data' => ['enabled' => true, 'lastHeartbeat' => now()->subHours(3)->toIso8601String()]])]);
    smsSend($alert);
    expect($alert->fresh()->sms_status)->toBe('Pending')->and($alert->fresh()->sms_notification['outcome'])->toContain('heartbeat stale');
    Http::assertSentCount(1);
});

it('records permanent provider rejection without changing the statistical alert', function () {
    $alert = smsAlert();
    smsProvider('400');
    smsSend($alert);
    smsSend($alert);
    expect($alert->fresh()->sms_status)->toBe('Failed')->and($alert->fresh()->status)->toBe('New')
        ->and($alert->fresh()->result->outcome)->toBe('Alert');
    Http::assertSentCount(2);
});

it('retains accepted history when delivery checks time out or return another recipient', function () {
    $alert = smsAlert();
    smsProvider();
    smsSend($alert);
    $this->travel(5)->minutes();
    Http::swap(new Factory);
    Http::fake(['*/sms-batch/*' => Http::failedConnection()]);
    (new RefreshSurveillanceSms($alert->id))->handle(app(TextBee::class), $this->sms);
    expect($alert->fresh()->sms_status)->toBe('Submitted')->and($alert->fresh()->sms_notification['batch_id'])->toBe('batch-1');
    $this->travel(5)->minutes();
    Http::swap(new Factory);
    Http::fake(['*/sms-batch/*' => Http::response(['data' => ['messages' => [['recipient' => '+639171234567', 'status' => 'delivered']]]])]);
    (new RefreshSurveillanceSms($alert->id))->handle(app(TextBee::class), $this->sms);
    expect($alert->fresh()->sms_status)->toBe('Submitted')->and($alert->fresh()->sms_notification)->not->toHaveKey('delivered_at');
});

it('rechecks SMS action authorization after an Admin role is revoked', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $component = Livewire::actingAs($admin)->test(DetectionSettings::class);
    $admin->forceFill(['role' => 'Doctor'])->save();
    $component->call('checkSmsDevice')->assertForbidden();
    Http::assertNothingSent();
});

it('reports credential and device configuration errors separately from temporary preflight outages', function (int $httpStatus, string $expectedStatus) {
    Http::fake(['*/gateway/devices/test-device' => Http::response([], $httpStatus)]);
    expect(app(TextBee::class)->checkDevice()['status'])->toBe($expectedStatus);
    Http::assertSentCount(1);
})->with([[401, 'Failed'], [404, 'Failed'], [503, 'Pending']]);

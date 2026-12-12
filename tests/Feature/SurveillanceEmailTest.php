<?php

use App\Jobs\SendSurveillanceEmail;
use App\Jobs\SendSurveillanceSms;
use App\Livewire\DetectionSettings;
use App\Livewire\SyndromicSurveillance;
use App\Mail\SurveillanceAlertMail;
use App\Models\AuditLog;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\SurveillanceEmail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Resend\Client;
use Resend\Contracts\Transporter;
use Resend\Exceptions\ErrorException;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    config(['surveillance.email.enabled' => true, 'surveillance.email.recipient' => 'cho@example.org',
        'services.resend.key' => 'test-key', 'resend.api_key' => 'test-key',
        'mail.from.address' => 'alerts@health.example.org', 'mail.from.name' => 'Alabang Health Center']);
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $this->email = app(SurveillanceEmail::class);
});

function emailAlert(string $outcome = 'Alert', float $probability = 0.001): SurveillanceAlert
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
        'reference' => 'EMAIL-'.fake()->uuid(), 'syndrome' => $result->syndrome_name, 'mode' => 'development', 'snapshot' => [],
        'detected_at' => now(), 'peak_count' => 12, 'first_detected_at' => now(), 'last_qualifying_at' => now(),
        'surveillance_result_id' => $result->id, 'syndrome_category_id' => $category->id,
    ])->fresh();
}

function queueAlertEmail(SurveillanceAlert $alert): string
{
    $service = app(SurveillanceEmail::class);
    $confirmation = $service->confirmation($alert->id);
    $service->enqueue($alert->id, $confirmation);

    return $confirmation['token'];
}

function fakeResendTransport(array|Throwable $result, ?string $token = null): void
{
    $transporter = Mockery::mock(Transporter::class);
    $expectation = $transporter->shouldReceive('request')->once()->withArgs(function ($payload) use ($token): bool {
        $request = $payload->toRequest(new BaseUri('api.resend.com'), new Headers([]));
        $body = json_decode((string) $request->getBody(), true);
        expect($request->getMethod())->toBe('POST')->and($body['to'])->toBe(['cho@example.org'])
            ->and($body['subject'])->toContain('Fever-like')->and($body['html'])->toContain('12', '2.25');
        if ($token) {
            expect($request->getHeaderLine('Idempotency-Key'))->toBe('sew/'.$token);
        }

        return true;
    });
    if ($result instanceof Throwable) {
        $expectation->andThrow($result);
    } else {
        $expectation->andReturn($result);
    }
    app()->instance(Resend\Contracts\Client::class, new Client($transporter));
    app('mail.manager')->purge('resend');
}

it('requires explicit confirmation for one selected saved alert and shows its history', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $alert = emailAlert();
    $other = emailAlert();
    Queue::assertNotPushed(SendSurveillanceEmail::class);
    Queue::assertNotPushed(SendSurveillanceSms::class);
    $component = Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->assertSee('Send Alert')->call('prepareEmail')->assertSee('Send this alert to the City Health Office')
        ->assertSee($alert->reference)->assertSee('cho@example.org')
        ->assertSee('x-data="alertEmailConfirmation"', false)->call('sendAlert')->assertHasNoErrors();
    expect($alert->fresh()->email_notifications)->toHaveCount(1)
        ->and($other->fresh()->email_notifications)->toBeNull()
        ->and(AuditLog::where('record_description', 'SEW email notification requested')->count())->toBe(1);
    Queue::assertPushed(SendSurveillanceEmail::class, fn ($job) => $job->alertId === $alert->id && $job->queue === 'surveillance-email');
    $component->call('$refresh')->assertSee('Pending');
    Http::assertNothingSent();
})->with(['Admin', 'Doctor']);

it('cancels an alert email confirmation without creating a notification attempt', function () {
    $alert = emailAlert();
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->call('prepareEmail')->assertHasNoErrors()
        ->assertSee('x-data="alertEmailConfirmation"', false)
        ->call('cancelEmail')->assertSet('emailConfirmation', null)
        ->assertDontSee('x-data="alertEmailConfirmation"', false);

    expect($alert->fresh()->email_notifications)->toBeNull();
    Queue::assertNotPushed(SendSurveillanceEmail::class);
});

it('deduplicates confirmation tokens and blocks overlapping pending or uncertain sends', function () {
    $alert = emailAlert();
    $confirmation = $this->email->confirmation($alert->id);
    $this->email->enqueue($alert->id, $confirmation);
    $this->email->enqueue($alert->id, $confirmation);
    Queue::assertPushed(SendSurveillanceEmail::class, 1);
    expect(fn () => $this->email->enqueue($alert->id, $this->email->confirmation($alert->id)))->toThrow(ValidationException::class);
    $this->email->updateAttempt($alert->id, $confirmation['token'], ['status' => 'Uncertain']);
    expect(fn () => $this->email->enqueue($alert->id, $this->email->confirmation($alert->id)))->toThrow(ValidationException::class);
});

it('allows an explicitly confirmed resend and rejects stale confirmation history or data', function () {
    $alert = emailAlert();
    $token = queueAlertEmail($alert);
    $this->email->updateAttempt($alert->id, $token, ['status' => 'Accepted']);
    $confirmation = $this->email->confirmation($alert->id);
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)->call('prepareEmail')->assertSee('Confirm resend')->call('sendAlert')->assertHasNoErrors();
    expect($alert->fresh()->email_notifications)->toHaveCount(2);
    expect(fn () => $this->email->enqueue($alert->id, $confirmation))->toThrow(ValidationException::class);
});

it('records missing configuration as a failed attempt without queuing', function (string $key, mixed $value) {
    config([$key => $value]);
    $alert = emailAlert();
    $token = queueAlertEmail($alert);
    expect($alert->fresh()->email_notifications[$token]['status'])->toBe('Failed');
    Queue::assertNotPushed(SendSurveillanceEmail::class);
})->with([['services.resend.key', ''], ['surveillance.email.recipient', ''], ['mail.from.address', 'invalid'], ['surveillance.email.enabled', false]]);

it('submits through the installed Resend mail transport and records acceptance without claiming delivery', function () {
    $alert = emailAlert();
    $token = queueAlertEmail($alert);
    fakeResendTransport(['id' => 'email-123'], $token);
    $job = new SendSurveillanceEmail($alert->id, $token);
    $job->handle($this->email);
    $job->handle($this->email);
    expect($alert->fresh()->email_notifications[$token]['status'])->toBe('Accepted')
        ->and($alert->fresh()->email_notifications[$token]['message_id'])->toBe('email-123');
});

it('records provider rejection safely and allows a new confirmed attempt', function () {
    $alert = emailAlert();
    $token = queueAlertEmail($alert);
    fakeResendTransport(new ErrorException(['message' => 'secret-test-key', 'statusCode' => 403, 'name' => 'validation_error']));
    (new SendSurveillanceEmail($alert->id, $token))->handle($this->email);
    $attempt = $alert->fresh()->email_notifications[$token];
    expect($attempt['status'])->toBe('Failed')->and($attempt['failure'])->not->toContain('secret-test-key');
    queueAlertEmail($alert);
    expect($alert->fresh()->email_notifications)->toHaveCount(2);
});

it('does not retry unknown provider outcomes', function () {
    $alert = emailAlert();
    $token = queueAlertEmail($alert);
    fakeResendTransport(new RuntimeException('private-provider-error'));
    $job = new SendSurveillanceEmail($alert->id, $token);
    $job->handle($this->email);
    $job->handle($this->email);
    expect($alert->fresh()->email_notifications[$token]['status'])->toBe('Uncertain');
});

it('prevents staff and inactive users from all notification boundaries', function (string $role, bool $active) {
    $alert = emailAlert();
    $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]));
    expect(fn () => $this->email->confirmation($alert->id))->toThrow(AuthorizationException::class);
    expect(fn () => $this->email->enqueue($alert->id, []))->toThrow(AuthorizationException::class);
    Livewire::test(SyndromicSurveillance::class)->assertForbidden();
})->with([['Local Health Unit Staff', true], ['Admin', false], ['Doctor', false]]);

it('rechecks authorization on confirmation and sending after the role changes', function () {
    $alert = emailAlert();
    $component = Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)->call('prepareEmail');
    auth()->user()->forceFill(['role' => 'Local Health Unit Staff'])->save();
    $component->call('sendAlert')->assertForbidden();
});

it('encrypts history and includes only aggregate fields in mail', function () {
    $alert = emailAlert();
    $alert->reviews()->create(['user_id' => auth()->id(), 'from_status' => 'New', 'to_status' => 'Under Review', 'notes' => 'PATIENT SECRET']);
    $token = queueAlertEmail($alert);
    $mail = new SurveillanceAlertMail($alert->fresh()->email_notifications[$token]);
    $html = $mail->render();
    expect($html)->toContain('Fever-like', '12', '2.25', $alert->reference, 'does not independently confirm an outbreak')
        ->not->toContain('PATIENT SECRET')
        ->and(DB::table('surveillance_alerts')->where('id', $alert->id)->value('email_notifications'))->not->toContain('cho@example.org')
        ->and($alert->fresh()->toArray())->not->toHaveKey('email_notifications')
        ->and($mail->headers()->text)->toBe(['Resend-Idempotency-Key' => 'sew/'.$token]);
});

it('reconciles acceptance with read-only provider delivery status', function () {
    $alert = emailAlert();
    $token = queueAlertEmail($alert);
    $this->email->updateAttempt($alert->id, $token, ['status' => 'Accepted', 'message_id' => 'email-123']);
    Http::fake(['api.resend.com/emails/email-123' => Http::response(['id' => 'email-123', 'last_event' => 'delivered'])]);
    $this->artisan('surveillance:email-status')->assertSuccessful();
    expect($alert->fresh()->email_notifications[$token]['status'])->toBe('Delivered');
    Http::assertSent(fn ($request) => $request->method() === 'GET');
});

it('verifies credentials without sending or exposing them', function () {
    Http::fake(['api.resend.com/domains' => Http::response(['data' => [['name' => 'health.example.org', 'status' => 'verified']]])]);
    $this->artisan('surveillance:email-check')->expectsOutputToContain('Sender domain verified: yes')->doesntExpectOutputToContain('test-key')->assertSuccessful();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'GET');
});

it('replaces SMS controls in administrative settings', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    Livewire::test(DetectionSettings::class)->assertSee('City Health Office email notifications')->assertDontSee('Save SMS settings');
});

it('rejects sends without confirmation and prevents changing locked alert selection', function () {
    $alert = emailAlert();
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)->call('sendAlert')->assertStatus(422);
    expect(fn () => Livewire::test(SyndromicSurveillance::class)->set('selectedAlertId', $alert->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
    Queue::assertNotPushed(SendSurveillanceEmail::class);
});

it('rejects confirmation when the investigation or recipient changes', function (string $change) {
    $alert = emailAlert();
    $confirmation = $this->email->confirmation($alert->id);
    if ($change === 'recipient') {
        config(['surveillance.email.recipient' => 'another@example.org']);
    } else {
        $alert->update(['status' => 'Under Review']);
    }
    expect(fn () => $this->email->enqueue($alert->id, $confirmation))->toThrow(ValidationException::class);
    Queue::assertNotPushed(SendSurveillanceEmail::class);
})->with(['recipient', 'status']);

it('suppresses queued mail if configuration becomes unavailable', function () {
    $alert = emailAlert();
    $token = queueAlertEmail($alert);
    config(['services.resend.key' => '']);
    (new SendSurveillanceEmail($alert->id, $token))->handle($this->email);
    expect($alert->fresh()->email_notifications[$token]['status'])->toBe('Failed');
    Http::assertNothingSent();
});

it('handles failed credential verification without printing provider secrets', function () {
    Http::fake(['api.resend.com/domains' => Http::response(['message' => 'test-key'], 401)]);
    $this->artisan('surveillance:email-check')->doesntExpectOutputToContain('test-key')->assertFailed();
    Http::assertSent(fn ($request) => $request->method() === 'GET');
});

it('leaves delivery unconfirmed if provider reads fail and detects interrupted workers', function () {
    $alert = emailAlert();
    $token = queueAlertEmail($alert);
    $this->email->updateAttempt($alert->id, $token, ['status' => 'Accepted', 'message_id' => 'email-123']);
    Http::fake(['api.resend.com/emails/email-123' => Http::response([], 503)]);
    $this->artisan('surveillance:email-status')->assertSuccessful();
    expect($alert->fresh()->email_notifications[$token]['status'])->toBe('Accepted');
    $this->email->updateAttempt($alert->id, $token, ['status' => 'Processing', 'processing_at' => now()->subMinutes(6)->toIso8601String()]);
    $this->artisan('surveillance:email-status')->assertSuccessful();
    expect($alert->fresh()->email_notifications[$token]['status'])->toBe('Uncertain');
});

it('recognizes the shared testing sender while warning that recipient account ownership is unverified', function () {
    config(['mail.from.address' => 'onboarding@resend.dev']);
    Http::fake(['api.resend.com/domains' => Http::response(['data' => []])]);
    $this->artisan('surveillance:email-check')
        ->expectsOutputToContain('Recipient must be the email associated with your Resend account')
        ->doesntExpectOutputToContain('Sender domain verified: yes')
        ->assertSuccessful();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->method() === 'GET');
    Queue::assertNotPushed(SendSurveillanceEmail::class);
});

it('does not treat an unverified personal sender as the shared testing sender', function () {
    config(['mail.from.address' => 'personal@example.org']);
    Http::fake(['api.resend.com/domains' => Http::response(['data' => []])]);
    $this->artisan('surveillance:email-check')->expectsOutputToContain('Sender domain verified: no')->assertFailed();
    Http::assertSentCount(1);
});

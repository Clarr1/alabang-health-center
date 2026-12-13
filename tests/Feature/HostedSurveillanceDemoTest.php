<?php

use App\Jobs\GenerateAlertExplanation;
use App\Jobs\SendDemoSurveillanceSms;
use App\Jobs\SendFollowUpSms;
use App\Jobs\SendSurveillanceEmail;
use App\Livewire\SyndromicSurveillance;
use App\Mail\SurveillanceAlertMail;
use App\Models\MedicalRecord;
use App\Models\PatientInformation;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\DemoNotifications;
use App\Services\DemoSurveillanceSms;
use App\Services\FollowUpWorkflow;
use App\Services\SurveillanceEligibility;
use App\Services\SurveillanceEmail;
use App\Services\TextBee;
use Database\Seeders\SurveillanceDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    Mail::fake();
    config([
        'surveillance.demo' => true, 'surveillance.test_mode' => true,
        'surveillance.demo_notifications.enabled' => true,
        'surveillance.demo_notifications.email' => 'presenter@example.org',
        'surveillance.demo_notifications.mobile' => '09171234567',
        'surveillance.email.enabled' => true, 'services.resend.key' => 'test-key',
        'mail.from.address' => 'alerts@health.example.org', 'mail.from.name' => 'Demo Health Center',
        'textbee.enabled' => true, 'textbee.api_key' => 'test-key', 'textbee.device_id' => 'demo-device',
    ]);
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
});

function hostedDemoAlert(bool $replay = false): SurveillanceAlert
{
    $category = SyndromeCategory::factory()->create();
    $run = SurveillanceRun::create([
        'source' => 'console', 'status' => 'Completed', 'window_start' => now()->subHours(48),
        'window_end' => now(), 'settings' => ['test_mode' => true], 'is_replay' => $replay,
    ]);
    $result = $run->results()->create([
        'syndrome_category_id' => $category->getKey(), 'syndrome_name' => 'Demo Dengue-like', 'observed' => 14,
        'expected' => 1.5, 'outcome' => 'Alert', 'reason' => 'Fictional software exercise',
        'calculation' => ['minimum_case_threshold' => 10],
    ]);

    return SurveillanceAlert::withoutEvents(fn () => SurveillanceAlert::create([
        'reference' => 'DEMO-'.bin2hex(random_bytes(4)), 'syndrome_category_id' => $category->getKey(),
        'surveillance_result_id' => $result->getKey(), 'syndrome' => $category->name,
        'mode' => 'test', 'status' => 'New', 'snapshot' => [], 'peak_count' => 14, 'detected_at' => now(),
        'first_detected_at' => now(), 'last_qualifying_at' => now(),
    ]));
}

it('allows only explicitly opted in staging environments and preserves the production exclusion', function () {
    app()->instance('env', 'staging');
    expect(SurveillanceEligibility::isTestMode())->toBeTrue();
    config(['surveillance.demo' => false]);
    expect(SurveillanceEligibility::isTestMode())->toBeFalse();
    config(['surveillance.demo' => true]);
    app()->instance('env', 'production');
    expect(SurveillanceEligibility::isTestMode())->toBeFalse()->and(app(DemoNotifications::class)->enabled())->toBeFalse();
});

it('prepares realistic fictional staging scenarios without factories and never sends notifications while seeding', function () {
    DB::table('users')->delete();
    auth()->forgetUser();
    config(['surveillance.demo_password' => 'Private-demo-password-123']);
    $originalDatabase = DB::connection()->getDatabaseName();
    DB::connection()->setDatabaseName('ahc_surveillance_demo_hosted_test');
    app()->instance('env', 'staging');
    try {
        app(SurveillanceDemoSeeder::class)->run();
        expect(MedicalRecord::count())->toBeGreaterThan(250)
            ->and(MedicalRecord::whereNull('diagnosis_id')->count())->toBe(0)
            ->and(SurveillanceAlert::sole()->mode)->toBe('test')
            ->and(User::where('email', 'admin@surveillance-demo.test')->sole()->is_active)->toBeTrue();
    } finally {
        DB::connection()->setDatabaseName($originalDatabase);
        app()->instance('env', 'testing');
    }
    Queue::assertNotPushed(GenerateAlertExplanation::class);
    Queue::assertNotPushed(SendDemoSurveillanceSms::class);
    Queue::assertNotPushed(SendSurveillanceEmail::class);
    Mail::assertNothingSent();
    Http::assertNothingSent();
});

it('queues demo email with the SEW alert subject only to the configured presentation address', function () {
    $alert = hostedDemoAlert();
    $service = app(SurveillanceEmail::class);
    $confirmation = $service->confirmation($alert->getKey());
    expect($confirmation['recipient'])->toBe('presenter@example.org')->and($confirmation['snapshot']['is_demo'])->toBeTrue();
    $service->enqueue($alert->getKey(), $confirmation);
    $attempt = $alert->fresh()->email_notifications[$confirmation['token']];
    expect($attempt['subject'])->toBe('[DEMO] [SEW ALERT] Possible Unusual Increase in Demo Dengue-like - Alabang Health Center')
        ->and($attempt['recipient'])->toBe('presenter@example.org');
    Queue::assertPushed(SendSurveillanceEmail::class);
    expect((new SurveillanceAlertMail($attempt))->render())->toContain('DEMO ONLY: fictional patients');
    Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->getKey())
        ->assertDontSee('DEMO syndrome SMS')->assertDontSee('Send demo SMS')->assertDontSee('Check SMS delivery');
    config(['surveillance.demo_notifications.enabled' => false]);
    expect(fn () => $service->snapshot($alert->fresh()))->toThrow(HttpException::class);
});

it('fails a queued demo email if the presentation recipient changed before the worker sends it', function () {
    $alert = hostedDemoAlert();
    $service = app(SurveillanceEmail::class);
    $confirmation = $service->confirmation($alert->getKey());
    $service->enqueue($alert->getKey(), $confirmation);
    config(['surveillance.demo_notifications.email' => 'different@example.org']);
    (new SendSurveillanceEmail($alert->getKey(), $confirmation['token']))->handle($service);
    expect($alert->fresh()->email_notifications[$confirmation['token']]['status'])->toBe('Failed');
    Mail::assertNothingSent();
    Http::assertNothingSent();
});

it('sends one presentation syndrome SMS and checks delivery without resending or reviving legacy jobs', function () {
    $alert = hostedDemoAlert();
    Http::fake([
        '*/gateway/devices/demo-device' => Http::response(['data' => ['enabled' => true, 'lastHeartbeat' => now()->toIso8601String()]]),
        '*/gateway/send-sms' => Http::response(['data' => ['success' => true, 'smsBatchId' => 'batch-1']]),
        '*/gateway/devices/demo-device/sms-batch/batch-1' => Http::response(['data' => ['messages' => [['recipient' => '+639171234567', 'status' => 'delivered']]]]),
    ]);
    $sms = app(DemoSurveillanceSms::class);
    $sms->enqueue($alert->getKey());
    $token = $alert->fresh()->sms_notification['demo']['token'];
    Queue::assertPushed(SendDemoSurveillanceSms::class);
    $sms->send($alert->getKey(), $token);
    $sms->send($alert->getKey(), $token);
    expect($alert->fresh()->sms_notification['demo']['status'])->toBe('Submitted');
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/gateway/send-sms')
        && $request['recipients'] === ['+639171234567'] && str_starts_with($request['message'], '[DEMO]'));
    expect(fn () => $sms->enqueue($alert->getKey()))->toThrow(ValidationException::class);
    $sms->refresh($alert->getKey());
    expect($alert->fresh()->sms_notification['demo']['status'])->toBe('Delivered');
    $sendRequests = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/gateway/send-sms'));
    expect($sendRequests)->toHaveCount(1);
});

it('suppresses both SMS workflows for numbers outside the presentation allowlist before contacting TextBee', function () {
    expect(app(TextBee::class)->send('+639189999999', 'Follow-up reminder')['status'])->toBe('Failed');
    $alert = hostedDemoAlert();
    $sms = app(DemoSurveillanceSms::class);
    $sms->enqueue($alert->getKey());
    $token = $alert->fresh()->sms_notification['demo']['token'];
    config(['surveillance.demo_notifications.mobile' => '09189999999']);
    $sms->send($alert->getKey(), $token);
    expect($alert->fresh()->sms_notification['demo']['status'])->toBe('Failed');
    Http::assertNothingSent();
});

it('refuses replay SMS and refuses hosted preparation against the normal application database', function () {
    expect(fn () => app(DemoSurveillanceSms::class)->enqueue(hostedDemoAlert(true)->getKey()))
        ->toThrow(HttpException::class);
    $this->artisan('surveillance:prepare-hosted-demo')->assertFailed();
    Http::assertNothingSent();
});

it('sends a consented demo follow-up only to the presentation phone and labels the real SMS', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor', 'is_active' => true]));
    $patient = PatientInformation::factory()->create();
    $data = ['patient_id' => $patient->patient_id, 'medical_record_id' => null,
        'date' => now('Asia/Manila')->addDays(3)->toDateString(), 'time' => '09:00', 'purpose' => 'Demo follow-up',
        'internal_notes' => '', 'mobile' => '09189999999', 'sms_consent' => true];
    expect(fn () => app(FollowUpWorkflow::class)->save($data))->toThrow(ValidationException::class);
    $appointment = app(FollowUpWorkflow::class)->save([...$data, 'mobile' => '09171234567']);
    $message = $appointment->messages()->where('type', 'Confirmation')->sole();
    Http::fake([
        '*/gateway/devices/demo-device' => Http::response(['data' => ['enabled' => true]]),
        '*/gateway/send-sms' => Http::response(['data' => ['success' => true, 'smsBatchId' => 'follow-up-batch']]),
    ]);
    (new SendFollowUpSms($message->id))->handle(app(TextBee::class));
    expect($message->fresh()->status)->toBe('Submitted');
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/gateway/send-sms')
        && $request['recipients'] === ['+639171234567'] && str_starts_with($request['message'], '[DEMO]'));
});

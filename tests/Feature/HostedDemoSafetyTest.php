<?php

use App\Console\Commands\PrepareHostedSurveillanceDemo;
use App\Jobs\GenerateAlertExplanation;
use App\Jobs\SendFollowUpSms;
use App\Jobs\SendSurveillanceEmail;
use App\Livewire\PatientTable;
use App\Models\AuditLog;
use App\Models\Household;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\Queue as PatientQueue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Services\AlertExplanation;
use App\Services\DemoNotifications;
use App\Services\DemoSafety;
use App\Services\FollowUpWorkflow;
use App\Services\PatientCard;
use App\Services\SurveillanceEmail;
use App\Services\SyndromicAlertExplainer;
use App\Services\TextBee;
use Database\Seeders\SurveillanceDemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    config(['surveillance.demo' => true, 'surveillance.test_mode' => true,
        'surveillance.demo_password' => 'Isolated-Test-Secret!7392',
        'surveillance.demo_notifications.enabled' => true,
        'textbee.enabled' => true, 'textbee.api_key' => 'synthetic-test-key', 'textbee.device_id' => 'synthetic-device',
        'surveillance.email.enabled' => true, 'ai.providers.gemini.key' => 'synthetic-test-key']);
});

function freshHostedDemo(Closure $exercise, string $environment = 'testing', string $database = ':memory:'): mixed
{
    $connection = DB::getDefaultConnection();
    $previousEnvironment = app()->environment();
    config(['database.connections.phase4_demo' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:', 'url' => null])]);
    DB::setDefaultConnection('phase4_demo');
    DB::connection()->getPdo();
    DB::connection()->setDatabaseName($database);
    app()->instance('env', $environment);
    try {
        return $exercise();
    } finally {
        auth()->forgetUser();
        DB::setDefaultConnection($connection);
        DB::purge('phase4_demo');
        app()->instance('env', $previousEnvironment);
    }
}

it('prepares only a fresh explicitly opted in target without dispatching any integration jobs', function () {
    freshHostedDemo(function () {
        $this->artisan('surveillance:prepare-hosted-demo')->assertSuccessful();
        expect(User::count())->toBe(3)
            ->and(PatientInformation::all()->every(fn (PatientInformation $patient): bool => DemoSafety::fictionalPatient($patient)))->toBeTrue()
            ->and(Hash::check(config('surveillance.demo_password'), User::first()->password))->toBeTrue()
            ->and(PatientInformation::whereNotNull('contact_number')->count())->toBe(0)
            ->and(PatientInformation::where('sms_consent', true)->count())->toBe(0)
            ->and(Household::sole()->members()->count())->toBe(3)
            ->and(PrenatalRecord::count())->toBe(1)->and(VaccineRecord::sole()->doses()->count())->toBe(1)
            ->and(Prescription::sole()->medications()->sole()->name)->toContain('NOT A MEDICINE')
            ->and(MedicalRecordAddendum::sole()->content)->toContain('FICTIONAL')
            ->and(AuditLog::where('record_type', 'MedicalRecordAddendum')->count())->toBe(1)
            ->and(DB::table('clinical_record_audits')->where('action', 'prescription-finalized')->exists())->toBeTrue()
            ->and(PatientQueue::where('status', 'Waiting')->count())->toBe(1)
            ->and(PatientQueue::where('status', 'Ready for Consultation')->count())->toBe(1)
            ->and(SurveillanceAlert::sole()->ai_status)->toBe('failed')
            ->and(SurveillanceAlert::sole()->ai_error)->toContain('suppressed during fictional demo preparation')
            ->and(config('textbee.enabled'))->toBeTrue()->and(config('surveillance.demo_notifications.enabled'))->toBeTrue()
            ->and(config('surveillance.preparing_demo'))->toBeNull();
        $this->actingAs(User::where('role', 'Doctor')->sole())->get(route('prescriptions.show', Prescription::sole()))
            ->assertOk()->assertSee('FICTIONAL DEMO - INVALID FOR CLINICAL USE OR DISPENSING');
        $this->get(route('medical-records.index'))->assertOk()->assertDontSee('DEMO ONLY: fictional patients');
        $this->get(route('surveillance.investigation', ['alertId' => SurveillanceAlert::sole()->id]))
            ->assertOk()->assertSee('AI is suppressed during fictional demo preparation')->assertSee('Retry Generation');
        $mother = PrenatalRecord::sole()->patient;
        $directory = Livewire::actingAs(User::where('role', 'Local Health Unit Staff')->sole())->test(PatientTable::class)
            ->set('search', 'SIMULATED Mother')->assertSee('SIMULATED Mother');
        expect($directory->get('patients')->total())->toBe(1);
        $this->get(route('patients.card.show', $mother))->assertOk()->assertSee('SIMULATED Mother')
            ->assertSee('data:image/svg+xml;base64,', false);
        $cards = app(PatientCard::class);
        expect($cards->resolveQrPatient($cards->qrPayload($mother))->getKey())->toBe($mother->getKey());
        $child = VaccineRecord::sole()->patient;
        $child->update(['first_name' => 'Renamed Example']);
        expect(DemoSafety::fictionalPatient($child))->toBeTrue();
        $count = MedicalRecord::count();
        $this->artisan('surveillance:prepare-hosted-demo')->assertFailed();
        expect(MedicalRecord::count())->toBe($count);
    }, 'staging', 'ahc_surveillance_demo_phase4');
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

it('refuses forbidden environments flags and malformed target names before migrations', function (string $environment, bool $demo, bool $testMode, string $database) {
    freshHostedDemo(function () use ($demo, $testMode) {
        config(['surveillance.demo' => $demo, 'surveillance.test_mode' => $testMode]);
        $this->artisan('surveillance:prepare-hosted-demo')->assertFailed();
        expect(DB::getSchemaBuilder()->getTables())->toBe([]);
    }, $environment, $database);
})->with([
    ['production', true, true, 'ahc_surveillance_demo_test'], ['local', true, true, 'ahc_surveillance_demo_test'],
    ['staging', false, true, 'ahc_surveillance_demo_test'], ['staging', true, false, 'ahc_surveillance_demo_test'],
    ['staging', true, true, 'alabang-health-center'], ['staging', true, true, 'ahc_surveillance_demo_'],
    ['staging', true, true, 'ahc_surveillance_demo_test/other'], ['staging', true, true, ':memory:'],
]);

it('rejects weak demo passwords without printing their values or creating tables', function (string $password) {
    freshHostedDemo(function () use ($password) {
        config(['surveillance.demo_password' => $password]);
        $this->artisan('surveillance:prepare-hosted-demo')->doesntExpectOutputToContain($password)->assertFailed();
        expect(DB::getSchemaBuilder()->getTables())->toBe([]);
    });
})->with(['aaaaaaaaaaaaaaaaaaaa', 'Ab1!Ab1!Ab1!Ab1!Ab1!', 'OnlyLettersLongEnough', 'Short!123', SurveillanceDemoSeeder::PASSWORD]);

it('reports partial migration failure without leaking exception output or resetting the target', function () {
    freshHostedDemo(function () {
        Artisan::shouldReceive('call')->with('migrate', Mockery::type('array'))->once()->andReturnUsing(function (): int {
            DB::getSchemaBuilder()->create('partial_demo_schema', fn ($table) => $table->id());

            return 1;
        });
        $command = app(PrepareHostedSurveillanceDemo::class);
        $command->setLaravel(app());
        $output = new BufferedOutput;
        expect($command->run(new ArrayInput([]), $output))->toBe(1)
            ->and($output->fetch())->toContain('failed during migrations', 'partial schema');
        expect(DB::getSchemaBuilder()->hasTable('partial_demo_schema'))->toBeTrue()
            ->and(config('surveillance.preparing_demo'))->toBeNull()->and(config('textbee.enabled'))->toBeTrue();
    });
});

it('rolls back failed seeding and restores notification settings without resetting migrations', function () {
    freshHostedDemo(function () {
        $seeder = Mockery::mock(SurveillanceDemoSeeder::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $seeder->shouldReceive('clinicalScenarios')->once()->andThrow(new RuntimeException('PRIVATE_FAILURE_SENTINEL'));
        app()->instance(SurveillanceDemoSeeder::class, $seeder);
        $this->artisan('surveillance:prepare-hosted-demo')->expectsOutputToContain('failed during seeding')
            ->doesntExpectOutputToContain('PRIVATE_FAILURE_SENTINEL')->assertFailed();
        expect(DB::getSchemaBuilder()->hasTable('patients'))->toBeFalse()
            ->and(DB::getSchemaBuilder()->hasTable('patient_information'))->toBeTrue()
            ->and(User::count())->toBe(0)->and(PatientInformation::count())->toBe(0)->and(SurveillanceRun::count())->toBe(0)
            ->and(config('surveillance.preparing_demo'))->toBeNull()->and(config('surveillance.demo_notifications.enabled'))->toBeTrue();
    });
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('refuses direct seeding over unrelated existing application records', function () {
    Household::factory()->create();
    expect(fn () => app(SurveillanceDemoSeeder::class)->run())->toThrow(RuntimeException::class, 'empty database');
    expect(User::count())->toBe(0)->and(Household::count())->toBe(1);
});

function demoSafetyAlert(bool $testMode = true, bool $replay = false): SurveillanceAlert
{
    $category = SyndromeCategory::factory()->create();
    $run = SurveillanceRun::create([
        'source' => 'console', 'status' => 'Completed', 'settings' => ['test_mode' => $testMode],
        'window_start' => now()->subHours(48), 'window_end' => now(), 'is_replay' => $replay,
    ]);
    $result = $run->results()->create([
        'syndrome_category_id' => $category->id, 'syndrome_name' => $category->name,
        'observed' => 12, 'outcome' => 'Alert', 'reason' => 'FICTIONAL fixture', 'calculation' => [],
    ]);

    return SurveillanceAlert::withoutEvents(fn () => SurveillanceAlert::create([
        'reference' => 'FICTIONAL-'.bin2hex(random_bytes(6)), 'surveillance_result_id' => $result->id,
        'syndrome_category_id' => $category->id, 'syndrome' => $category->name,
        'mode' => $testMode ? 'test' : 'development', 'status' => 'New', 'snapshot' => [],
        'peak_count' => 12, 'detected_at' => now(), 'first_detected_at' => now(), 'last_qualifying_at' => now(),
    ]));
}

it('requires explicit demo opt in for AI and checks it again when queued work executes', function () {
    SyndromicAlertExplainer::fake();
    $alert = demoSafetyAlert();
    $explanations = app(AlertExplanation::class);
    config(['surveillance.demo_notifications.enabled' => false]);
    $explanations->enqueue($alert->id);
    expect($alert->fresh()->ai_status)->toBe('failed')->and($alert->fresh()->ai_error)->toContain('Demo/test AI is disabled');
    Queue::assertNothingPushed();
    config(['surveillance.demo_notifications.enabled' => true]);
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $explanations->retry($alert->id);
    Queue::assertPushed(GenerateAlertExplanation::class, 1);
    config(['surveillance.demo_notifications.enabled' => false]);
    (new GenerateAlertExplanation($alert->id, $alert->fresh()->ai_generation_token))->handle($explanations);
    expect($alert->fresh()->ai_status)->toBe('failed')->and($alert->fresh()->ai_error)->toContain('disabled');
    SyndromicAlertExplainer::assertNeverPrompted();
    Http::assertNothingSent();
});

it('records a recoverable missing Gemini configuration without contacting a provider', function () {
    SyndromicAlertExplainer::fake();
    $alert = demoSafetyAlert();
    $explanations = app(AlertExplanation::class);
    $explanations->enqueue($alert->id);
    config(['ai.providers.gemini.key' => '']);
    (new GenerateAlertExplanation($alert->id, $alert->fresh()->ai_generation_token))->handle($explanations);
    expect($alert->fresh()->ai_status)->toBe('failed')->and($alert->fresh()->ai_error)->toContain('credentials are unavailable');
    SyndromicAlertExplainer::assertNeverPrompted();
});

it('suppresses a fictional patient SMS even if demo flags were later disabled', function () {
    config(['surveillance.demo' => false, 'surveillance.test_mode' => false]);
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $patient = PatientInformation::factory()->create(['first_name' => 'SIMULATED Reminder']);
    $appointment = app(FollowUpWorkflow::class)->save([
        'patient_id' => $patient->patient_id, 'medical_record_id' => null,
        'date' => now('Asia/Manila')->addDays(3)->toDateString(), 'time' => '09:00',
        'purpose' => 'FICTIONAL reminder', 'internal_notes' => '', 'mobile' => '09000000001', 'sms_consent' => true,
    ]);
    $message = $appointment->messages()->where('type', 'Confirmation')->sole();
    (new SendFollowUpSms($message->id))->handle(app(TextBee::class));
    expect($message->fresh()->status)->toBe('Cancelled')->and($message->fresh()->outcome)->toContain('fictional patient');
    Http::assertNothingSent();
});

it('rechecks demo email safety before delivery and records a clear failed attempt', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    config(['surveillance.demo_notifications.email' => 'presenter@example.test', 'services.resend.key' => 'synthetic-key',
        'mail.from.address' => 'sender@demo.example.test']);
    $alert = demoSafetyAlert();
    $email = app(SurveillanceEmail::class);
    $confirmation = $email->confirmation($alert->id);
    $email->enqueue($alert->id, $confirmation);
    config(['surveillance.demo_notifications.enabled' => false]);
    (new SendSurveillanceEmail($alert->id, $confirmation['token']))->handle($email);
    expect($alert->fresh()->email_notifications[$confirmation['token']]['status'])->toBe('Failed')
        ->and($alert->fresh()->email_notifications[$confirmation['token']]['failure'])->toContain('safety settings changed');
    Mail::assertNothingSent();
    Http::assertNothingSent();
});

it('keeps notification boundaries disabled during preparation even if provider flags are changed', function () {
    app(DemoSafety::class)->withoutOutbound(function () {
        config(['textbee.enabled' => true, 'surveillance.email.enabled' => true, 'surveillance.demo_notifications.enabled' => true]);
        expect(app(TextBee::class)->configured())->toBeFalse()->and(app(DemoNotifications::class)->enabled())->toBeFalse()
            ->and(app(SurveillanceEmail::class)->configurationError())->toContain('suppressed');
    });
    expect(config('textbee.enabled'))->toBeTrue()->and(config('surveillance.preparing_demo'))->toBeNull();
    Http::assertNothingSent();
});

it('shows consistent mode scoped alert badges to authorized users and excludes replay alerts', function () {
    demoSafetyAlert();
    demoSafetyAlert();
    demoSafetyAlert(false);
    demoSafetyAlert(true, true);
    foreach (['Admin', 'Doctor'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]))->get(route('medical-records.index'))
            ->assertOk()->assertSee('Surveillance: 2 new')->assertDontSee('DEMO ONLY: fictional patients');
    }
    config(['surveillance.demo' => false, 'surveillance.test_mode' => false]);
    $this->get(route('medical-records.index'))->assertOk()->assertSee('Surveillance: 1 new')
        ->assertDontSee('DEMO ONLY: fictional patients');
});

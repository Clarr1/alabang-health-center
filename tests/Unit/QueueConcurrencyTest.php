<?php

use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('allocates unique sequential numbers under simultaneous MySQL assignments', function (string $scenario) {
    $usesQr = str_starts_with($scenario, 'QR ');
    $scenario = str_replace('QR ', '', $scenario);
    $schema = 'ahc_queue_test_'.bin2hex(random_bytes(6));
    $defaultConnection = DB::getDefaultConnection();
    $mysql = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.queue_test_server' => $mysql]);
    $server = DB::connection('queue_test_server');
    $server->statement("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $processes = [];

    try {
        config(['database.connections.queue_test' => array_replace($mysql, ['database' => $schema])]);
        DB::setDefaultConnection('queue_test');
        Artisan::call('migrate', ['--database' => 'queue_test', '--no-interaction' => true]);
        $staffIds = User::factory()->count(2)->create()->pluck('user_id')->all();
        $patientIds = PatientInformation::factory()->count(8)->create()->pluck('patient_id')->all();
        if ($scenario === 'same patient') {
            $patientIds[7] = $patientIds[6];
        }

        $date = now('Asia/Manila')->toDateString();
        $lastNumber = $scenario === 'existing day' ? 9000 : 0;
        if ($scenario !== 'new day') {
            DB::table('queue_days')->insert(['queue_date' => $date, 'last_number' => $lastNumber]);
        }
        DB::beginTransaction();
        DB::table('queue_days')->where('queue_date', $date)->lockForUpdate()->first();

        foreach ($patientIds as $index => $patientId) {
            $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\Auth::onceUsingId((int) getenv('QUEUE_TEST_USER'));
echo "ready\n";
flush();
try {
    if (getenv('QUEUE_TEST_QR') === '1') {
        $patient = App\Models\PatientInformation::findOrFail((int) getenv('QUEUE_TEST_PATIENT'));
        $component = Livewire\Livewire::test(App\Livewire\QueueManagement::class)
            ->call('scanQr', app(App\Services\PatientCard::class)->qrPayload($patient))
            ->set('selectedService', 'Vaccine')->call('addPatient');
        if ($component->get('scanState') === 'Patient Already Queued') {
            echo 'patient-conflict:This patient already has an active queue entry today.';
        } else {
            $component->assertHasNoErrors()->assertSet('scanState', 'Successfully Assigned');
            echo App\Models\Queue::findOrFail($component->get('scanQueueId'))->queue_number;
        }
        exit;
    }
    $queue = app(App\Services\QueueWorkflow::class)->addPatient((int) getenv('QUEUE_TEST_PATIENT'));
    echo $queue->queue_number;
} catch (Illuminate\Validation\ValidationException $exception) {
    echo 'patient-conflict:'.$exception->errors()['queue'][0];
}
PHP;
            $process = new Process([PHP_BINARY, '-r', $code], base_path(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $schema, 'DB_URL' => '',
                'DB_HOST' => (string) $mysql['host'], 'DB_PORT' => (string) $mysql['port'],
                'DB_USERNAME' => (string) $mysql['username'], 'DB_PASSWORD' => (string) $mysql['password'],
                'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'PAO_DISABLE' => '1',
                'QUEUE_TEST_USER' => (string) $staffIds[$index % 2], 'QUEUE_TEST_PATIENT' => (string) $patientId,
                'QUEUE_TEST_QR' => $usesQr ? '1' : '0',
            ]);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            $deadline = microtime(true) + 15;
            while (! str_contains($process->getOutput(), 'ready') && $process->isRunning() && microtime(true) < $deadline) {
                usleep(10000);
            }
            expect(str_contains($process->getOutput(), 'ready'))->toBeTrue();
        }

        DB::commit();
        $results = [];

        foreach ($processes as $process) {
            $exitCode = $process->wait();
            $this->assertSame(0, $exitCode, $process->getErrorOutput().$process->getOutput());
            $results[] = trim(preg_replace('/^ready\\r?\\n/', '', $process->getOutput()));
        }

        $conflicts = array_values(array_filter($results, fn (string $result): bool => str_contains($result, '-conflict:')));
        $numbers = array_map('intval', array_filter($results, fn (string $result): bool => ctype_digit($result)));
        $expectedCount = $scenario === 'same patient' ? 7 : 8;
        expect($conflicts)->toHaveCount(8 - $expectedCount)
            ->and($numbers)->toHaveCount($expectedCount)
            ->and(array_unique($numbers))->toHaveCount($expectedCount)
            ->and(Queue::count())->toBe($expectedCount)
            ->and(Queue::whereNotIn('assigned_by', $staffIds)->count())->toBe(0)
            ->and(Queue::whereNull('assigned_by')->count())->toBe(0)
            ->and(DB::table('queue_days')->value('last_number'))->toBe($lastNumber + $expectedCount);
        sort($numbers);
        expect($numbers)->toBe(range($lastNumber + 1, $lastNumber + $expectedCount));
        if ($scenario === 'same patient') {
            expect($conflicts[0])->toContain('patient-conflict:This patient already has an active queue entry today');
        }
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }

        while (DB::connection('queue_test')->transactionLevel() > 0) {
            DB::connection('queue_test')->rollBack();
        }

        DB::purge('queue_test');
        DB::setDefaultConnection($defaultConnection);
        $server->statement("DROP DATABASE `{$schema}`");
        DB::purge('queue_test_server');
    }
})->with(['new day', 'existing day', 'same patient', 'QR new day', 'QR existing day', 'QR same patient'])->group('mysql')->skip(fn (): bool => ! filter_var(getenv('QUEUE_MYSQL_TESTS'), FILTER_VALIDATE_BOOLEAN), 'Set QUEUE_MYSQL_TESTS=1 to run against a disposable MySQL schema.');

it('allows only one doctor to claim a consultation under simultaneous MySQL requests', function () {
    $schema = 'ahc_consultation_test_'.bin2hex(random_bytes(6));
    $defaultConnection = DB::getDefaultConnection();
    $mysql = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.consultation_test_server' => $mysql]);
    $server = DB::connection('consultation_test_server');
    $server->statement("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $processes = [];

    try {
        config(['database.connections.consultation_test' => array_replace($mysql, ['database' => $schema])]);
        DB::setDefaultConnection('consultation_test');
        Artisan::call('migrate', ['--database' => 'consultation_test', '--no-interaction' => true]);
        $doctors = User::factory()->count(2)->create(['role' => 'Doctor']);
        $queue = Queue::factory()->create(['queue_number' => 42, 'status' => 'Ready for Consultation']);
        VitalSign::create(['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id, 'recorded_by' => $doctors->first()->user_id]);
        DB::beginTransaction();
        Queue::whereKey($queue->queue_id)->lockForUpdate()->firstOrFail();

        foreach ($doctors as $doctor) {
            $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\Auth::onceUsingId((int) getenv('CONSULTATION_TEST_DOCTOR'));
echo "ready\n";
flush();
try {
    $queue = app(App\Services\QueueWorkflow::class)->transition((int) getenv('CONSULTATION_TEST_QUEUE'), 'Ready for Consultation', 'In Consultation');
    echo 'claimed:'.$queue->consulting_doctor_id;
} catch (Illuminate\Validation\ValidationException $exception) {
    echo 'conflict';
}
PHP;
            $process = new Process([PHP_BINARY, '-r', $code], base_path(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $schema, 'DB_URL' => '',
                'DB_HOST' => (string) $mysql['host'], 'DB_PORT' => (string) $mysql['port'],
                'DB_USERNAME' => (string) $mysql['username'], 'DB_PASSWORD' => (string) $mysql['password'],
                'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'PAO_DISABLE' => '1',
                'CONSULTATION_TEST_DOCTOR' => (string) $doctor->user_id,
                'CONSULTATION_TEST_QUEUE' => (string) $queue->queue_id,
            ]);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            $deadline = microtime(true) + 15;
            while (! str_contains($process->getOutput(), 'ready') && $process->isRunning() && microtime(true) < $deadline) {
                usleep(10000);
            }
            expect(str_contains($process->getOutput(), 'ready'))->toBeTrue();
        }
        DB::commit();
        $results = [];
        foreach ($processes as $process) {
            $exitCode = $process->wait();
            $this->assertSame(0, $exitCode, $process->getErrorOutput().$process->getOutput());
            $results[] = trim(preg_replace('/^ready\r?\n/', '', $process->getOutput()));
        }

        $claims = array_values(array_filter($results, fn (string $result): bool => str_starts_with($result, 'claimed:')));
        expect($claims)->toHaveCount(1)->and(array_filter($results, fn (string $result): bool => $result === 'conflict'))->toHaveCount(1)
            ->and($queue->fresh()->consulting_doctor_id)->toBe((int) substr($claims[0], strlen('claimed:')))
            ->and($queue->fresh()->status)->toBe('In Consultation')->and($queue->fresh()->queue_number)->toBe(42);
    } finally {
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        while (DB::connection('consultation_test')->transactionLevel() > 0) {
            DB::connection('consultation_test')->rollBack();
        }
        DB::purge('consultation_test');
        DB::setDefaultConnection($defaultConnection);
        $server->statement("DROP DATABASE `{$schema}`");
        DB::purge('consultation_test_server');
    }
})->group('mysql')->skip(fn (): bool => ! filter_var(getenv('QUEUE_MYSQL_TESTS'), FILTER_VALIDATE_BOOLEAN), 'Set QUEUE_MYSQL_TESTS=1 to run against a disposable MySQL schema.');

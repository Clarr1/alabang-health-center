<?php

use App\Models\ImmunizationDose;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use Database\Factories\MedicalRecordFactory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function addUnusedRoutingSchemaForRemoval(): void
{
    Schema::table('queues', function (Blueprint $table): void {
        $table->string('service_type')->default('Check-up')->index();
        $table->dropUnique(['queue_date', 'active_patient_id']);
        $table->unique(['queue_date', 'active_patient_id', 'service_type'], 'queues_active_patient_service_unique');
    });
    foreach (['pregnancy_episodes', 'service_intakes', 'service_clinical_records'] as $tableName) {
        Schema::create($tableName, function (Blueprint $table): void {
            $table->id();
        });
    }
    Schema::table('immunization_doses', function (Blueprint $table): void {
        $table->foreignId('queue_id')->nullable()->unique()->constrained('queues', 'queue_id');
        $table->string('batch_number')->nullable();
    });
    Schema::table('follow_ups', function (Blueprint $table): void {
        $table->foreignId('service_clinical_record_id')->nullable()->unique()->constrained();
    });
}

function routingRemovalMigration(): Migration
{
    return require database_path('migrations/2026_12_04_070255_remove_unused_patient_service_routing.php');
}

it('removes only unused routing schema while preserving legacy patient clinical and queue data', function () {
    $user = User::factory()->create();
    $patient = PatientInformation::factory()->create();
    $queue = Queue::factory()->create(['patient_id' => $patient->patient_id]);
    MedicalRecordFactory::new()->create();
    ImmunizationDose::factory()->create(['patient_id' => $patient->patient_id]);
    DB::table('follow_ups')->insert([
        'patient_id' => $patient->patient_id, 'scheduled_at' => now()->addDay(), 'purpose' => 'Existing follow-up',
        'mobile' => '09171234567', 'created_by' => $user->user_id,
    ]);
    $tables = ['patient_information', 'queues', 'vital_signs', 'medical_records', 'immunization_doses', 'follow_ups', 'queue_days', 'users'];
    $before = [];
    foreach ($tables as $table) {
        $before[$table] = DB::table($table)->get()->toJson();
    }
    addUnusedRoutingSchemaForRemoval();
    routingRemovalMigration()->up();

    foreach ($tables as $table) {
        expect(DB::table($table)->get()->toJson())->toBe($before[$table]);
    }
    foreach (['service_intakes', 'service_clinical_records', 'pregnancy_episodes'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
    expect(Schema::hasColumn('queues', 'service_type'))->toBeFalse()
        ->and(Schema::hasColumn('immunization_doses', 'queue_id'))->toBeFalse()
        ->and(Schema::hasColumn('immunization_doses', 'batch_number'))->toBeFalse()
        ->and(Schema::hasColumn('follow_ups', 'service_clinical_record_id'))->toBeFalse();
    expect(fn () => Queue::factory()->create(['patient_id' => $queue->patient_id, 'queue_number' => $queue->queue_number + 1]))
        ->toThrow(QueryException::class);
});

it('does nothing on a fresh installation with the original queue schema', function () {
    $queue = Queue::factory()->create();
    $before = $queue->fresh()->getAttributes();
    routingRemovalMigration()->up();
    expect($queue->fresh()->getAttributes())->toBe($before);
    expect(Schema::hasColumn('queues', 'service_type'))->toBeFalse();
});

it('refuses to drop routing tables containing records', function (string $table) {
    addUnusedRoutingSchemaForRemoval();
    DB::table($table)->insert(['id' => 1]);
    expect(fn () => routingRemovalMigration()->up())->toThrow(LogicException::class);
    expect(DB::table($table)->count())->toBe(1)->and(Schema::hasColumn('queues', 'service_type'))->toBeTrue();
})->with(['service_intakes', 'service_clinical_records', 'pregnancy_episodes']);

it('refuses to discard service information from a queue record', function () {
    $queue = Queue::factory()->create();
    addUnusedRoutingSchemaForRemoval();
    DB::table('queues')->where('queue_id', $queue->queue_id)->update(['service_type' => 'Vaccination']);
    expect(fn () => routingRemovalMigration()->up())->toThrow(LogicException::class);
    expect(DB::table('queues')->where('queue_id', $queue->queue_id)->value('service_type'))->toBe('Vaccination');
});

it('refuses to remove populated legacy vaccination extension fields', function () {
    $dose = ImmunizationDose::factory()->create();
    addUnusedRoutingSchemaForRemoval();
    DB::table('immunization_doses')->where('id', $dose->id)->update(['batch_number' => 'Retain this value']);
    expect(fn () => routingRemovalMigration()->up())->toThrow(LogicException::class);
    expect(DB::table('immunization_doses')->where('id', $dose->id)->value('batch_number'))->toBe('Retain this value');
});

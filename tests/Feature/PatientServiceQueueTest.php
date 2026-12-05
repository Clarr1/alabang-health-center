<?php

use App\Livewire\MedicalRecordsForm;
use App\Livewire\PatientServiceQueue;
use App\Livewire\QueueDashboard;
use App\Livewire\QueueDisplay;
use App\Livewire\QueueManagement;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\QueueWorkflow;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('assigns all services using the same consecutive daily sequence', function () {
    $this->actingAs(User::factory()->create());
    $workflow = app(QueueWorkflow::class);
    foreach (Queue::SERVICES as $index => $service) {
        $patient = PatientInformation::factory()->create();
        Livewire::test(QueueManagement::class)->call('selectPatient', $patient->patient_id)
            ->set('selectedService', $service)->call('addPatient')->assertHasNoErrors();
        $queue = $patient->queues()->sole();
        expect($queue->service)->toBe($service)->and($queue->queue_number)->toBe($index + 1);
        expect(fn () => $workflow->addPatient($patient->patient_id, Queue::CONSULTATION_SERVICE))->toThrow(ValidationException::class);
    }
});

it('rejects unsupported services before allocating a queue number', function () {
    $this->actingAs(User::factory()->create());
    $patient = PatientInformation::factory()->create();
    Livewire::test(QueueManagement::class)->call('selectPatient', $patient->patient_id)
        ->set('selectedService', 'Invalid')->call('addPatient')->assertHasErrors('selectedService');
    expect(fn () => app(QueueWorkflow::class)->addPatient($patient->patient_id, 'Invalid'))->toThrow(ValidationException::class);
    expect(Queue::count())->toBe(0);
});

it('filters the unified queue without changing records and counts services separately', function () {
    $this->actingAs(User::factory()->create());
    foreach (Queue::SERVICES as $service) {
        Queue::factory()->create(['service' => $service, 'status' => 'Waiting']);
        Queue::factory()->create(['service' => $service, 'status' => 'Called']);
        Queue::factory()->create(['service' => $service, 'status' => 'Completed']);
    }
    $component = Livewire::test(QueueManagement::class);
    expect($component->get('queues')->total())->toBe(9);
    foreach (Queue::SERVICES as $service) {
        $component->set('service', $service)->set('status', 'Waiting');
        expect($component->get('queues')->total())->toBe(1)
            ->and($component->get('queues')->first()->service)->toBe($service);
    }
    $component->set('service', '')->set('status', '');
    expect($component->get('queues')->total())->toBe(9);
    $component->set('service', 'Invalid')->assertHasErrors('service');
    expect($component->get('queues')->total())->toBe(0);
    $counts = Livewire::test(QueueDashboard::class)->viewData('serviceCounts');
    foreach (Queue::SERVICES as $service) {
        expect($counts->where('service', $service)->where('status', 'Waiting')->sum('total'))->toBe(1)
            ->and($counts->where('service', $service)->where('status', 'Called')->sum('total'))->toBe(1);
    }
});

it('keeps service patients out of general consultation and rejects forged clinical commands', function (string $service) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $this->actingAs($doctor);
    $queue = Queue::factory()->create(['service' => $service, 'status' => 'Ready for Consultation']);
    $component = Livewire::test(MedicalRecordsForm::class);
    expect($component->get('consultationQueue'))->toHaveCount(0);
    $component->call('startConsultation', $queue->queue_id)->assertHasErrors('queue');
    $queue->update(['status' => 'In Consultation', 'consulting_doctor_id' => $doctor->user_id]);
    expect(fn () => app(QueueWorkflow::class)->resumeConsultation($queue->queue_id))->toThrow(ValidationException::class);
    expect(fn () => app(QueueWorkflow::class)->saveMedicalRecord($queue->queue_id, $queue->patient_id, 1, fn () => throw new RuntimeException('Must not save')))->toThrow(ValidationException::class);
    expect($component->get('activeConsultations'))->toHaveCount(0);
    $this->get(route('queues.consultation', ['queue_id' => $queue->queue_id, 'patient_id' => $queue->patient_id]))->assertNotFound();
})->with(['Pre-Natal', 'Vaccine']);

it('shows dedicated service pages with active visits and optional queue history', function (string $service, string $route) {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $active = Queue::factory()->create(['service' => $service, 'status' => 'Ready for Consultation']);
    VitalSign::create(['queue_id' => $active->queue_id, 'patient_id' => $active->patient_id, 'recorded_by' => auth()->id()]);
    Queue::factory()->create(['service' => $service, 'status' => 'Completed', 'patient_id' => $active->patient_id]);
    Queue::factory()->create(['service' => Queue::CONSULTATION_SERVICE]);
    $this->get(route($route))->assertOk()->assertSee($service)->assertSee('Start '.$service);
    $component = Livewire::test(PatientServiceQueue::class, ['service' => $service]);
    expect($component->viewData('queues')->total())->toBe(1);
    $component->set('showHistory', true)->set('search', (string) $active->patient_id);
    expect($component->viewData('queues')->total())->toBe(2);
    $component->set('search', $active->patient->first_name.' '.$active->patient->last_name);
    expect($component->viewData('queues')->total())->toBe(2);
})->with([['Pre-Natal', 'pre-natal.index'], ['Vaccine', 'vaccine.index']]);

it('enforces existing staff healthcare and admin roles on the service routes and component', function (string $role, bool $allowed) {
    $this->actingAs(User::factory()->create(['role' => $role]));
    foreach (['pre-natal.index', 'vaccine.index'] as $route) {
        $this->get(route($route))->assertStatus($allowed ? 200 : 403);
    }
    $component = Livewire::test(PatientServiceQueue::class, ['service' => 'Vaccine']);
    if ($allowed) {
        $component->assertOk();
    } else {
        $component->assertForbidden();
    }
})->with([['Local Health Unit Staff', false], ['Doctor', true], ['Admin', true]]);

it('displays new service numbers separately without exposing patient information', function () {
    $this->actingAs(User::factory()->create());
    $prenatal = Queue::factory()->create(['service' => 'Pre-Natal', 'status' => 'Called']);
    $vaccine = Queue::factory()->create(['service' => 'Vaccine']);
    $display = Livewire::test(QueueDisplay::class)->assertDontSee($prenatal->patient->first_name);
    $stages = $display->viewData('stages');
    expect(array_column($stages['pre-natal']['serving'], 'number'))->toBe([])
        ->and($stages['vaccine']['waiting'])->toBe([])
        ->and($stages['vital-signs']['waiting'])->toBe([$vaccine->queue_number])
        ->and(array_column($stages['vital-signs']['serving'], 'number'))->toBe([$prenatal->queue_number])
        ->and($stages['consultation']['waiting'])->toBe([]);
});

it('defaults existing integrations to doctor consultation', function () {
    $queue = Queue::factory()->create();
    expect($queue->fresh()->service)->toBe(Queue::CONSULTATION_SERVICE);
});

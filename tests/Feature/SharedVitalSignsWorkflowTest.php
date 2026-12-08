<?php

use App\Livewire\MedicalRecordsForm;
use App\Livewire\PatientServiceQueue;
use App\Livewire\QueueManagement;
use App\Livewire\VitalSignsForm;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\PatientServiceVisits;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

it('routes each assigned service through the shared encounter assessment and completes its visit', function (string $service) {
    $staff = User::factory()->create();
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $patient = PatientInformation::factory()->create();
    Livewire::actingAs($staff)->test(QueueManagement::class)->call('selectPatient', $patient->patient_id)
        ->set('selectedService', $service)->call('addPatient')->assertHasNoErrors();
    $queue = $patient->queues()->sole();
    $number = $queue->queue_number;
    $assessment = Livewire::actingAs($staff)->test(VitalSignsForm::class);
    expect($assessment->get('vitalSignsQueue')->modelKeys())->toContain($queue->queue_id);
    if ($service !== Queue::CONSULTATION_SERVICE) {
        expect(Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => $service])->viewData('queues')->total())->toBe(0);
    }
    $assessment = Livewire::actingAs($staff)->test(VitalSignsForm::class)
        ->call('selectQueue', $queue->queue_id, 'Waiting')->assertSee(Queue::serviceLabel($service))
        ->set('blood_pressure', '111/71')->set('temperature', 36.5)
        ->call('saveVitalSigns')->assertHasNoErrors();
    expect($assessment->get('vitalSignsQueue')->modelKeys())->not->toContain($queue->queue_id);
    $vital = $queue->vitalSign()->sole();
    expect($queue->fresh()->status)->toBe('Ready for Consultation')
        ->and($queue->fresh()->service)->toBe($service)->and($queue->fresh()->queue_number)->toBe($number)
        ->and($vital->patient_id)->toBe($patient->patient_id)->and(Queue::count())->toBe(1);
    VitalSign::create(['patient_id' => $patient->patient_id, 'recorded_by' => $staff->user_id, 'blood_pressure' => '199/99', 'recorded_at' => now()->addMinute()]);
    if ($service === Queue::CONSULTATION_SERVICE) {
        Livewire::actingAs($doctor)->test(MedicalRecordsForm::class)
            ->call('startConsultation', $queue->queue_id)->assertSet('vital_signs_id', $vital->vital_id)->assertSee('111/71')
            ->set('diagnosis', 'Routine review')->set('treatment', 'Rest')->set('prescriptionDecision', 'no')
            ->call('saveMedicalRecord')->assertHasNoErrors();
        expect($queue->medicalRecord()->sole()->vital_signs_id)->toBe($vital->vital_id);
    } else {
        $component = Livewire::actingAs($doctor)->test(PatientServiceQueue::class, ['service' => $service]);
        expect($component->viewData('queues')->modelKeys())->toBe([$queue->queue_id]);
        $otherService = $service === 'Vaccine' ? 'Pre-Natal' : 'Vaccine';
        expect(Livewire::test(PatientServiceQueue::class, ['service' => $otherService])->viewData('queues')->total())->toBe(0);
        $component->call('openVisit', $queue->queue_id)->assertSee('111/71')->assertDontSee('199/99')
            ->call('saveVisit')->assertHasNoErrors();
        $recordClass = PatientServiceVisits::recordClass($service);
        $record = $recordClass::sole();
        expect($record->queue_id)->toBe($queue->queue_id)->and($record->patient_id)->toBe($patient->patient_id)
            ->and($record->queue->vitalSign->vital_id)->toBe($vital->vital_id);
    }
    expect($queue->fresh()->status)->toBe('Completed')->and(Queue::count())->toBe(1)
        ->and($queue->fresh()->queue_number)->toBe($number)->and(PatientInformation::count())->toBe(1);
})->with(Queue::SERVICES);

it('recovers an unfinished legacy service encounter without changing its assignment', function (string $service, string $status) {
    $this->actingAs(User::factory()->create());
    $queue = Queue::factory()->create(['service' => $service, 'status' => $status]);
    $number = $queue->queue_number;
    $component = Livewire::test(VitalSignsForm::class);
    expect($component->get('vitalSignsQueue')->modelKeys())->toContain($queue->queue_id);
    $component->call('selectQueue', $queue->queue_id, $status)->call('saveVitalSigns')->assertHasNoErrors();
    expect($queue->fresh()->status)->toBe('Ready for Consultation')->and($queue->fresh()->service)->toBe($service)
        ->and($queue->fresh()->queue_number)->toBe($number)->and($queue->vitalSign()->count())->toBe(1)->and(Queue::count())->toBe(1);
})->with(['Pre-Natal', 'Vaccine'])->with(['Ready for Consultation', 'In Consultation']);

it('rejects inactive accounts from assessment routes and livewire actions', function () {
    $user = User::factory()->create(['role' => 'Doctor']);
    $component = Livewire::actingAs($user)->test(VitalSignsForm::class);
    $user->forceFill(['is_active' => false])->save();
    $this->actingAs($user->fresh())->get(route('patient.vital-signs-form'))->assertForbidden();
    $component->call('selectQueue', 1, 'Waiting')->assertForbidden();
    expect(VitalSign::count())->toBe(0);
});

it('rejects service bypasses including forged ready and in-service states without encounter vitals', function (string $service, string $status) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $this->actingAs($doctor);
    $queue = Queue::factory()->create(['service' => $service, 'status' => $status, 'consulting_doctor_id' => $doctor->user_id]);
    VitalSign::create(['patient_id' => $queue->patient_id, 'recorded_by' => $doctor->user_id]);
    $component = Livewire::test(PatientServiceQueue::class, ['service' => $service])
        ->set('showHistory', true)
        ->call('openVisit', $queue->queue_id)->assertHasErrors('queue')->assertSet('queueId', null);
    expect($component->viewData('queues')->total())->toBe(0);
    expect($queue->fresh()->status)->toBe($status);
})->with(['Pre-Natal', 'Vaccine'])->with(['Waiting', 'Called', 'Ready for Consultation', 'In Consultation']);

it('protects the selected encounter and rejects duplicate assessment saves', function (string $service) {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $queue = Queue::factory()->create(['service' => $service]);
    $component = Livewire::test(VitalSignsForm::class)->call('selectQueue', $queue->queue_id, 'Waiting');
    expect(fn () => $component->set('queueId', 999))->toThrow(CannotUpdateLockedPropertyException::class);
    $component->call('selectPatient', PatientInformation::factory()->create()->patient_id)->assertForbidden();
    $component = Livewire::test(VitalSignsForm::class, ['patient_id' => $queue->patient_id, 'queue_id' => $queue->queue_id]);
    $otherWindow = Livewire::test(VitalSignsForm::class, ['patient_id' => $queue->patient_id, 'queue_id' => $queue->queue_id]);
    $component->call('saveVitalSigns')->assertHasNoErrors();
    $otherWindow->call('saveVitalSigns')->assertHasErrors('queue');
    expect($queue->vitalSign()->count())->toBe(1)->and(Queue::count())->toBe(1);
})->with(Queue::SERVICES);

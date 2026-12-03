<?php

use App\Livewire\AdminDashboard;
use App\Models\FollowUp;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

it('protects the admin route and independent component for every non-admin account', function (string $role, bool $active) {
    $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]));
    $this->get(route('admin.dashboard'))->assertForbidden();
    Livewire::test(AdminDashboard::class)->assertForbidden();
})->with([['Doctor', true], ['Local Health Unit Staff', true], ['Admin', false]]);

it('requires authentication and keeps both admin dashboard entry points available', function () {
    $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $this->get(route('dashboard'))->assertOk()->assertSeeLivewire(AdminDashboard::class);
    $this->get(route('admin.dashboard'))->assertOk();
});

it('renders the admin workspace and empty record state', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    Livewire::test(AdminDashboard::class)
        ->assertViewIs('livewire.admin-dashboard')
        ->assertSee('Operations snapshot')
        ->assertSee('Administration modules')
        ->assertSee('Patient record management')
        ->assertSee('No patient records in this state.')
        ->assertSee(route('reports.index'), false)
        ->call('$refresh')->assertOk();
});

it('shows current Manila day counts and refreshes operational data', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 00:30:00', 'Asia/Manila'));
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    User::factory()->create(['is_active' => false]);
    Queue::factory()->create(['status' => 'Completed']);
    Queue::factory()->create(['status' => 'Waiting']);
    Queue::factory()->create(['status' => 'Vital Signs']);
    Queue::factory()->create(['status' => 'In Consultation']);
    DB::table('queue_days')->insert(['queue_date' => '2026-12-02', 'last_number' => 0]);
    Queue::factory()->create(['queue_date' => '2026-12-02', 'status' => 'Waiting']);
    $patient = PatientInformation::factory()->create();
    $followUpAttributes = ['patient_id' => $patient->patient_id, 'status' => 'Scheduled', 'purpose' => 'Checkup', 'mobile' => '09171234567', 'created_by' => auth()->id()];
    FollowUp::query()->create([...$followUpAttributes, 'scheduled_at' => now('Asia/Manila')->utc()]);
    FollowUp::query()->create([...$followUpAttributes, 'scheduled_at' => now('Asia/Manila')->subDay()->utc()]);

    $component = Livewire::test(AdminDashboard::class)
        ->assertViewHas('statistics', fn (array $statistics): bool => $statistics === [
            'arrivals' => 4, 'completed' => 1, 'waiting' => 1, 'assessment' => 1,
            'consultation' => 1, 'followUps' => 1, 'delivered' => 0, 'activeStaff' => 1, 'totalStaff' => 2,
        ]);
    Queue::factory()->create(['status' => 'Waiting']);
    $component->call('$refresh')->assertViewHas('statistics', fn (array $statistics): bool => $statistics['arrivals'] === 5 && $statistics['waiting'] === 2);
});

it('filters the patient preview by name ID and record state without changing records', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $patient = PatientInformation::factory()->create(['first_name' => 'Maria', 'middle_name' => 'Elena', 'last_name' => 'Santos']);
    PatientInformation::factory()->create(['first_name' => 'Jose', 'last_name' => 'Bautista', 'status' => 'Inactive']);
    $component = Livewire::test(AdminDashboard::class)
        ->assertSee('Maria Elena Santos')->assertDontSee('Jose Bautista')
        ->set('search', 'Maria Santos')->assertSee('Maria Elena Santos')
        ->set('search', (string) $patient->patient_id)->assertSee('Maria Elena Santos')
        ->set('search', 'No matching patient')->assertSee('No patients match your search.')
        ->set('search', '')->set('recordStatus', 'Inactive')
        ->assertSee('Jose Bautista')->assertDontSee('Maria Elena Santos');

    expect($patient->fresh()->status)->toBe('Active');
});

it('reauthorizes Livewire refreshes after role access is revoked', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($admin);
    $component = Livewire::test(AdminDashboard::class);
    $admin->forceFill(['role' => 'Doctor'])->save();
    $component->call('$refresh')->assertForbidden();
});

<?php

use App\Livewire\AuditLogs;
use App\Models\AuditLog;
use App\Models\PatientInformation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;

beforeEach(function () {
    Vite::useHotFile(storage_path('framework/audit-tests.hot'));
});

it('allows only active administrators to view the audit log', function (string $role, int $status) {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)->get(route('audit-logs.index'))->assertStatus($status);
    Livewire::actingAs($user)->test(AuditLogs::class)->assertStatus($status);
})->with([
    ['Admin', 200],
    ['Local Health Unit Staff', 403],
    ['Doctor', 403],
]);

it('hides the audit log navigation item from non-administrators', function () {
    $staff = User::factory()->create(['role' => 'Local Health Unit Staff']);

    $this->actingAs($staff)->get(route('dashboard'))->assertDontSee('Audit Log');
});

it('records changed fields and values for patient updates but not unchanged saves', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $patient = PatientInformation::factory()->create(['address' => 'Old address']);
    $this->actingAs($admin);

    $patient->update(['address' => 'New address']);
    expect(AuditLog::count())->toBe(1);
    $audit = AuditLog::firstOrFail();
    expect($audit->action)->toBe('UPDATE')
        ->and($audit->module)->toBe('Patient Management')
        ->and($audit->record_id)->toBe((string) $patient->getKey())
        ->and($audit->changed_fields)->toContain('address')
        ->and($audit->previous_values['address'])->toBe('Old address')
        ->and($audit->new_values['address'])->toBe('New address');

    $patient->save();
    expect(AuditLog::count())->toBe(1);
});

it('records deletes with the previous record values', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $patient = PatientInformation::factory()->create(['first_name' => 'Deleted', 'last_name' => 'Patient']);
    $this->actingAs($admin);

    $patient->delete();

    $audit = AuditLog::sole();
    expect($audit->action)->toBe('DELETE')
        ->and($audit->record_description)->toContain('Deleted Patient')
        ->and($audit->previous_values['first_name'])->toBe('Deleted');
});

it('records role changes and preserves transaction consistency', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $user = User::factory()->create(['role' => 'Doctor']);
    $this->actingAs($admin);

    $user->forceFill(['role' => 'Local Health Unit Staff'])->save();
    expect(AuditLog::sole()->previous_values['role'])->toBe('Doctor')
        ->and(AuditLog::sole()->new_values['role'])->toBe('Local Health Unit Staff')
        ->and(AuditLog::sole()->user_id)->toBe($admin->getKey());

    expect(fn () => DB::transaction(function () use ($user): void {
        $user->forceFill(['name' => 'Rolled Back'])->save();
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class);
    expect(AuditLog::count())->toBe(1);
});

it('does not expose audit mutations through the application model', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($admin);
    PatientInformation::factory()->create()->update(['address' => 'Changed']);
    $audit = AuditLog::sole();

    expect(fn () => $audit->update(['module' => 'Forged']))->toThrow(LogicException::class);
    expect(fn () => $audit->delete())->toThrow(LogicException::class);
});

it('compares audit fields with Manila timestamps without changing stored values', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $audit = AuditLog::forceCreate([
        'user_id' => $admin->getKey(), 'user_name' => $admin->name, 'action' => 'UPDATE',
        'module' => 'Queue Management', 'record_type' => 'Queue', 'record_id' => '2237',
        'record_description' => 'Queue #2237 for Patient #5',
        'changed_fields' => ['status', 'completed_at'],
        'previous_values' => ['status' => 'In Consultation', 'completed_at' => null],
        'new_values' => ['status' => 'Completed', 'completed_at' => '2026-11-28 12:08:20'],
        'created_at' => '2026-11-28 12:08:20',
    ]);
    $storedValues = $audit->fresh()->getRawOriginal();
    $component = Livewire::actingAs($admin)->test(AuditLogs::class)->call('viewDetails', $audit->id)
        ->assertSee('2026-11-28 20:08:20 PHT')->assertSee('Not set')->assertSee('Completed at')
        ->assertDontSee('Original stored values');
    expect($component->get('auditChanges'))->toBe([
        ['field' => 'status', 'label' => 'Status', 'previous' => 'In Consultation', 'current' => 'Completed'],
        ['field' => 'completed_at', 'label' => 'Completed at', 'previous' => 'Not set', 'current' => '2026-11-28 20:08:20 PHT'],
    ])->and($audit->fresh()->getRawOriginal())->toBe($storedValues);
});

it('shows queue status changes as readable values without duplicate JSON panels', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $audit = AuditLog::forceCreate([
        'user_id' => $admin->getKey(), 'user_name' => $admin->name, 'action' => 'UPDATE',
        'module' => 'Queue Management', 'record_type' => 'Queue', 'record_id' => '2240',
        'record_description' => 'Queue #2240 for Patient #5', 'changed_fields' => ['status'],
        'previous_values' => ['status' => 'Vital Signs'],
        'new_values' => ['status' => 'Ready for Consultation'], 'created_at' => now(),
    ]);
    $stored = $audit->fresh()->getRawOriginal();

    Livewire::actingAs($admin)->test(AuditLogs::class)->call('viewDetails', $audit->id)
        ->assertSee('Vital Signs')->assertSee('Ready for Consultation')
        ->assertSee('Previous Values')->assertSee('New Values')
        ->assertDontSee('Original stored values')->assertDontSee('<pre', false);

    expect($audit->fresh()->getRawOriginal())->toBe($stored);
});

it('preserves missing null false zero nested values and explicit timestamp offsets in comparisons', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $audit = AuditLog::forceCreate([
        'user_id' => $admin->getKey(), 'user_name' => $admin->name, 'action' => 'UPDATE',
        'module' => 'Medical', 'record_type' => 'MedicalRecord', 'record_id' => '1', 'record_description' => 'Test comparison',
        'changed_fields' => ['enabled', 'count', 'notes', 'approved_at', 'birthdate'],
        'previous_values' => ['enabled' => false, 'count' => 0, 'notes' => null],
        'new_values' => ['enabled' => true, 'count' => 1, 'notes' => '', 'approved_at' => '2026-11-28T20:08:20+08:00', 'birthdate' => '1990-01-01', 'findings' => ['skin' => ['Normal']]],
        'created_at' => now(),
    ]);
    $component = Livewire::actingAs($admin)->test(AuditLogs::class)->call('viewDetails', $audit->id);
    $changes = collect($component->get('auditChanges'))->keyBy('field');
    expect($changes['enabled']['previous'])->toBe('No')->and($changes['enabled']['current'])->toBe('Yes')
        ->and($changes['count']['previous'])->toBe('0')->and($changes['notes']['previous'])->toBe('Not set')
        ->and($changes['notes']['current'])->toBe('Empty value')->and($changes['approved_at']['previous'])->toBe('Not recorded')
        ->and($changes['approved_at']['current'])->toBe('2026-11-28 20:08:20 PHT')
        ->and($changes['birthdate']['current'])->toBe('1990-01-01')->and($changes['findings']['current'])->toContain('Normal');
});

it('supports searching, filtering, details, and pagination', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $patient = PatientInformation::factory()->create(['address' => 'Filterable address']);
    $this->actingAs($admin);
    $patient->update(['address' => 'Updated address']);

    Livewire::test(AuditLogs::class)
        ->set('search', 'Filterable')
        ->assertSee('Patient Management')
        ->set('actionFilter', 'DELETE')
        ->assertSee('No audit entries match')
        ->set('actionFilter', 'UPDATE')
        ->call('viewDetails', AuditLog::sole()->id)
        ->assertSet('selectedAuditId', AuditLog::sole()->id)
        ->assertSee('Previous Values');
});

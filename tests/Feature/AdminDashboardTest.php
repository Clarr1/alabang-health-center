<?php

use App\Livewire\AdminDashboard;
use App\Models\User;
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

it('renders an empty admin dashboard', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    Livewire::test(AdminDashboard::class)
        ->assertViewIs('livewire.admin-dashboard')
        ->assertDontSee('Operational summary')
        ->assertDontSee('Recent Patient Registrations')
        ->assertDontSee('User Account Overview')
        ->call('$refresh')->assertOk();
});

it('reauthorizes Livewire refreshes after role access is revoked', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    $this->actingAs($admin);
    $component = Livewire::test(AdminDashboard::class);
    $admin->forceFill(['role' => 'Doctor'])->save();
    $component->call('$refresh')->assertForbidden();
});

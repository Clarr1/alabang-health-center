<?php

use App\Models\User;

it('shows the login page as the main page', function () {
    $response = $this->get('/');

    $response->assertOk()
        ->assertViewIs('auth.login')
        ->assertSee('Staff sign in')
        ->assertSee('Healthcare Staff')
        ->assertDontSee('Back to main entry');
});

it('redirects signed in users away from the main login page', function () {
    $this->actingAs(User::factory()->create())->get('/')->assertRedirect(route('dashboard'));
});

it('returns to the login page after logout', function () {
    $this->actingAs(User::factory()->create())->post('/logout')->assertRedirect('/');

    $this->get('/')->assertOk()->assertViewIs('auth.login');
});

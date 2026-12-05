<?php

use App\Livewire\SurveillanceWarning;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\SyndromeCategory;
use App\Models\User;
use App\Services\SurveillanceEngine;
use App\Services\SurveillanceReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 13:14:15', 'Asia/Manila'));
    Queue::fake();
    Http::preventStrayRequests();
    config(['textbee.enabled' => false]);
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $this->mock(SurveillanceEngine::class)->shouldNotReceive('run');
});

function savedWarningAlert(string $outcome = 'Alert', string $status = 'New', bool $replay = false): SurveillanceAlert
{
    $category = SyndromeCategory::create(['name' => 'SIMULATED warning '.fake()->uuid(), 'is_active' => true]);
    $run = SurveillanceRun::create([
        'source' => 'scheduled', 'status' => 'Completed', 'is_replay' => $replay,
        'window_start' => now()->subHours(48), 'window_end' => now(), 'settings' => [], 'finished_at' => now(),
    ]);
    $result = $run->results()->create([
        'syndrome_category_id' => $category->id, 'syndrome_name' => $category->name,
        'observed' => 10, 'expected' => 1.51, 'outcome' => $outcome, 'reason' => 'Isolated notification regression fixture.',
        'calculation' => ['minimum_case_threshold' => 5],
    ]);

    return SurveillanceAlert::withoutEvents(fn () => SurveillanceAlert::create([
        'reference' => 'SUR-'.fake()->uuid(), 'syndrome_category_id' => $category->id,
        'surveillance_result_id' => $result->id, 'syndrome' => $category->name,
        'mode' => 'development', 'status' => $status, 'snapshot' => [], 'peak_count' => 10,
        'detected_at' => now(), 'first_detected_at' => now(), 'last_qualifying_at' => now(),
    ]));
}

it('automatically reads new saved alerts on polling without invoking detection', function (string $outcome) {
    $warning = Livewire::test(SurveillanceWarning::class)->assertDontSee('Possible outbreak signal');
    $alert = savedWarningAlert($outcome);
    $warning->call('$refresh')->assertViewHas('alert', fn ($row): bool => $row->id === $alert->id)
        ->assertSee('Possible outbreak signal')->assertSee('1.51')->assertSee('48-hour window')
        ->assertSee('This is not a confirmed outbreak or diagnosis.')
        ->assertSee('wire:poll.30s', false);
    expect(SurveillanceRun::count())->toBe(1);
    Http::assertNothingSent();
})->with(['Alert', 'Signal']);

it('ignores nonqualifying results replay runs and alerts already in review', function (string $outcome, string $status, bool $replay) {
    savedWarningAlert($outcome, $status, $replay);
    Livewire::test(SurveillanceWarning::class)->assertViewHas('alert', null)->assertDontSee('Possible outbreak signal');
})->with([
    ['Normal', 'New', false], ['Insufficient Data', 'New', false], ['Watch', 'New', false],
    ['Alert', 'New', true], ['Alert', 'Under Review', false], ['Alert', 'Reviewed', false],
    ['Alert', 'Dismissed', false], ['Alert', 'Resolved', false],
]);

it('persists dismissal through navigation and later sessions without changing alert history', function () {
    $alert = savedWarningAlert();
    $original = $alert->fresh()->getAttributes();
    Livewire::test(SurveillanceWarning::class)->call('dismiss', $alert->id)->assertViewHas('alert', null);
    $this->actingAs(auth()->user()->fresh());
    Livewire::test(SurveillanceWarning::class)->call('$refresh')->assertViewHas('alert', null);
    expect($alert->fresh()->getAttributes())->toBe($original)
        ->and($alert->reviews()->count())->toBe(0)
        ->and((int) auth()->user()->fresh()->surveillance_notification_cursor)->toBe($alert->id);
});

it('delivers a backlog in order and prevents forged or stale actions from skipping notifications', function () {
    $first = savedWarningAlert();
    $second = savedWarningAlert();
    $tab = Livewire::test(SurveillanceWarning::class);
    $otherTab = Livewire::test(SurveillanceWarning::class);
    $tab->call('dismiss', $second->id)->assertViewHas('alert', fn ($row): bool => $row->id === $first->id);
    $tab->call('dismiss', $first->id)->assertViewHas('alert', fn ($row): bool => $row->id === $second->id);
    $otherTab->call('dismiss', $first->id)->assertViewHas('alert', fn ($row): bool => $row->id === $second->id);
    $tab->call('dismiss', $second->id)->assertViewHas('alert', null);
    $otherTab->call('$refresh')->assertViewHas('alert', null);
});

it('opens the original investigation without recording a clinical review', function () {
    $alert = savedWarningAlert();
    Livewire::test(SurveillanceWarning::class)->call('review', $alert->id)
        ->assertRedirect(route('surveillance.investigation', ['alertId' => $alert->id]));
    $this->get(route('surveillance.investigation', ['alertId' => $alert->id]))->assertOk()->assertSee($alert->reference);
    expect($alert->fresh()->status)->toBe('New')->and($alert->reviews()->count())->toBe(0);
});

it('delivers eligible offline alerts independently to admin and healthcare personnel', function () {
    $alert = savedWarningAlert();
    $admin = auth()->user();
    Livewire::test(SurveillanceWarning::class)->call('dismiss', $alert->id)->assertViewHas('alert', null);
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $this->actingAs($doctor);
    Livewire::test(SurveillanceWarning::class)->assertViewHas('alert', fn ($row): bool => $row->id === $alert->id);
    $this->get(route('dashboard'))->assertOk()->assertSee('surveillance-warning', false);
    expect((int) $doctor->fresh()->surveillance_notification_cursor)->toBe(0)
        ->and((int) $admin->fresh()->surveillance_notification_cursor)->toBe($alert->id);
});

it('blocks staff and inactive users on retrieval actions and alert details', function (string $role, bool $active) {
    $alert = savedWarningAlert();
    $component = Livewire::test(SurveillanceWarning::class);
    $reviewComponent = Livewire::test(SurveillanceWarning::class);
    $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => $active]));
    Livewire::test(SurveillanceWarning::class)->assertForbidden();
    $component->call('dismiss', $alert->id)->assertForbidden();
    $reviewComponent->call('review', $alert->id)->assertForbidden();
    $this->get(route('surveillance.investigation', ['alertId' => $alert->id]))->assertForbidden();
})->with([['Local Health Unit Staff', true], ['Doctor', false]]);

it('removes a warning when another clinician starts reviewing the alert', function () {
    $alert = savedWarningAlert();
    $warning = Livewire::test(SurveillanceWarning::class)->assertSee('Possible outbreak signal');
    $alert->update(['status' => 'Under Review']);
    $warning->call('$refresh')->assertViewHas('alert', null);
});

it('uses the original detection timestamp for the rolling notification window', function (int $ageInHours, bool $eligible) {
    $alert = savedWarningAlert();
    $alert->update(['detected_at' => now('UTC')->subHours($ageInHours)]);

    Livewire::test(SurveillanceWarning::class)
        ->assertViewHas('alert', fn ($row): bool => $eligible ? $row?->id === $alert->id : $row === null);
})->with([
    '24 hours ago' => [24, true],
    '47 hours ago' => [47, true],
    'exactly 48 hours ago' => [48, false],
    'older than 48 hours' => [49, false],
    'future detection' => [-1, false],
]);

it('expires a displayed warning at the 48-hour boundary on the next poll without modifying the alert', function () {
    $alert = savedWarningAlert();
    $alert->update(['detected_at' => now('UTC')->subHours(48)->addSecond()]);
    $original = $alert->fresh()->getAttributes();
    $warning = Livewire::test(SurveillanceWarning::class)->assertSee('Possible outbreak signal');

    $this->travel(1)->seconds();
    $warning->call('$refresh')->assertViewHas('alert', null)->assertDontSee('Possible outbreak signal');
    $warning->call('review', $alert->id)->assertNoRedirect();
    $warning->call('dismiss', $alert->id);

    expect($alert->fresh()->getAttributes())->toBe($original)
        ->and($alert->reviews()->count())->toBe(0)
        ->and((int) auth()->user()->fresh()->surveillance_notification_cursor)->toBe(0);
});

it('keeps expired alerts out of refresh navigation and new logins while preserving historical access', function () {
    $alert = savedWarningAlert();
    $alert->update(['detected_at' => now('UTC')->subHours(49)]);
    Livewire::test(SurveillanceWarning::class)->call('$refresh')->assertViewHas('alert', null);
    $this->get(route('dashboard'))->assertOk()->assertDontSee('Possible outbreak signal');
    $this->get(route('surveillance.alerts'))->assertOk()->assertSee($alert->reference)->assertDontSee('Possible outbreak signal');
    $this->actingAs(auth()->user()->fresh());
    Livewire::test(SurveillanceWarning::class)->assertViewHas('alert', null);
    $this->get(route('surveillance.investigation', ['alertId' => $alert->id]))
        ->assertOk()->assertSee($alert->reference)->assertSee('Original detected cases');

    expect($alert->fresh()->status)->toBe('New')->and($alert->reviews()->count())->toBe(0);
});

it('does not renew expired notifications when an alert is updated or reviewed', function () {
    $alert = savedWarningAlert();
    $detectedAt = now('UTC')->subHours(49);
    $alert->update(['detected_at' => $detectedAt, 'peak_count' => 12]);
    Livewire::test(SurveillanceWarning::class)->assertViewHas('alert', null);

    app(SurveillanceReview::class)->record($alert->id, $alert->fresh()->version, 'Under Review', 'Reviewing the historical detection.', null, auth()->id());
    Livewire::test(SurveillanceWarning::class)->call('$refresh')->assertViewHas('alert', null);
    expect($alert->fresh()->detected_at->equalTo($detectedAt))->toBeTrue()
        ->and($alert->fresh()->status)->toBe('Under Review')
        ->and($alert->reviews()->count())->toBe(1);
});

it('skips expired backlog entries and still delivers recent alerts independently', function () {
    $old = savedWarningAlert();
    $old->update(['detected_at' => now('UTC')->subHours(49)]);
    $recent = savedWarningAlert();
    $recent->update(['detected_at' => now('UTC')->subHours(24)]);
    Livewire::test(SurveillanceWarning::class)->call('dismiss', $recent->id)->assertViewHas('alert', null);

    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    Livewire::test(SurveillanceWarning::class)->assertViewHas('alert', fn ($row): bool => $row->id === $recent->id);
    expect($old->fresh()->status)->toBe('New');
});

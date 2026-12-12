<?php

use App\Jobs\GenerateAlertExplanation;
use App\Livewire\SyndromicSurveillance;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceRun;
use App\Models\User;
use App\Services\AlertExplanation;
use App\Services\SyndromicAlertExplainer;
use Database\Factories\SyndromeCategoryFactory;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Livewire\Livewire;

beforeEach(function () {
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        Vite::useHotFile(storage_path('framework/form-fixtures.hot'));
    }
    Queue::fake();
    Http::preventStrayRequests();
    config(['ai.providers.gemini.key' => 'synthetic-test-key']);
});

function explanationAlert(): SurveillanceAlert
{
    $category = SyndromeCategoryFactory::new()->create();
    $run = SurveillanceRun::create([
        'source' => 'console', 'status' => 'Completed',
        'window_start' => now()->subHours(48), 'window_end' => now(),
        'settings' => ['alpha' => 0.01, 'watch_alpha' => 0.05, 'private_field' => 'PRIVATE_SENTINEL'],
    ]);
    $result = $run->results()->create([
        'syndrome_category_id' => $category->id, 'syndrome_name' => $category->name,
        'observed' => 10, 'expected' => 2, 'probability' => 0.0001,
        'adjusted_probability' => 0.0002, 'model' => 'Poisson', 'outcome' => 'Alert',
        'reason' => 'PRIVATE_SENTINEL',
        'calculation' => [
            'minimum_case_threshold' => 3, 'dispersion' => 1,
            'seasonality' => 'Recent matching weekdays', 'multiplicity' => 'Bonferroni', 'family_size' => 2, 'current_coverage' => 1,
            'baseline_periods' => [['start' => now()->subWeek()->toIso8601String(), 'end' => now()->toIso8601String(), 'count' => 1, 'attendance' => 5, 'coverage' => 1, 'attendance_record_ids' => [987654321]]],
            'scope_verification' => [['patient_id' => 987654321, 'name' => 'PRIVATE_SENTINEL', 'address' => 'PRIVATE_SENTINEL', 'birth_date' => 'PRIVATE_SENTINEL', 'contact_number' => 'PRIVATE_SENTINEL']],
            'current_attendance_record_ids' => [987654321],
        ],
    ]);

    return SurveillanceAlert::create([
        'reference' => 'TEST-'.Str::uuid(), 'syndrome' => $category->name, 'mode' => 'development',
        'surveillance_result_id' => $result->id, 'syndrome_category_id' => $category->id,
        'fingerprint' => hash('sha256', (string) Str::uuid()), 'detected_at' => now(), 'status' => 'New',
        'snapshot' => ['private' => 'PRIVATE_SENTINEL'], 'peak_count' => 10,
        'first_detected_at' => now(), 'last_qualifying_at' => now(),
    ])->refresh();
}

function explanationResponse(): array
{
    return [
        'headline' => 'Unusual Increase in Reported Cases',
        'overview' => 'The engine detected an unusual increase.',

        'why_generated' => 'The engine identified an unusual increase compared with historical records.',
        'public_health_implications' => 'This pattern may warrant further review.',
        'suggested_actions' => ['Review related records locally.', 'Verify the reported symptoms.', 'Monitor additional cases.'],
        'disclaimer' => SyndromicAlertExplainer::DISCLAIMER,
    ];
}
function explanationJob(SurveillanceAlert $alert): GenerateAlertExplanation
{
    return new GenerateAlertExplanation($alert->id, $alert->refresh()->ai_generation_token);
}

it('opens a dedicated investigation page for the selected alert', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $alert = explanationAlert();
    $other = explanationAlert();
    $alert->update(['ai_status' => 'completed', 'ai_explanation' => explanationResponse() + ['format_version' => 3]]);
    $url = route('surveillance.investigation', ['alertId' => $alert->id]);
    $this->get(route('surveillance.alerts'))->assertOk()->assertSeeHtml('href="'.$url.'"');
    $this->get($url)->assertOk()->assertSee('Alert investigation')->assertSee($alert->reference)
        ->assertSee(explanationResponse()['overview'])->assertSee('Record investigation action')
        ->assertSee('Counted illness episodes')->assertSee('Close investigation')
        ->assertDontSee($other->reference)->assertDontSee('Internal surveillance alerts')
        ->assertDontSee('Monitoring scope')->assertDontSee('Check for case increases');
    $this->get($url)->assertOk()->assertSee($alert->reference);
})->with(['Admin', 'Doctor']);

it('protects investigation pages and rejects unknown or legacy alerts', function () {
    $alert = explanationAlert();
    $url = route('surveillance.investigation', ['alertId' => $alert->id]);
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create(['role' => 'Local Health Unit Staff']))->get($url)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'Admin']))
        ->get(route('surveillance.investigation', ['alertId' => 999999]))->assertNotFound();
    $alert->update(['surveillance_result_id' => null]);
    $this->get($url)->assertNotFound();
});

it('queues one asynchronous explanation after alert creation and ignores repeated enqueue requests', function () {
    $alert = explanationAlert();
    expect($alert->ai_status)->toBe('pending');
    app(AlertExplanation::class)->enqueue($alert->id);
    Queue::assertPushed(GenerateAlertExplanation::class, 1);
    Queue::assertPushed(GenerateAlertExplanation::class, fn ($job): bool => $job->connection === 'database' && $job->queue === 'ai-explanations');
});

it('does not enqueue an explanation when alert creation rolls back', function () {
    DB::beginTransaction();
    explanationAlert();
    Queue::assertNothingPushed();
    DB::rollBack();
    Queue::assertNothingPushed();
    expect(SurveillanceAlert::count())->toBe(0);
});

it('saves structured explanations once and sends only allowlisted aggregate data', function () {
    $alert = explanationAlert();
    $alert->result->update(['calculation' => $alert->result->calculation + ['alert_trigger' => 'case_threshold']]);
    $otherAlert = explanationAlert();
    $original = $alert->result->getAttributes();
    SyndromicAlertExplainer::fake([explanationResponse()])->preventStrayPrompts();
    $job = explanationJob($alert);
    $job->handle(app(AlertExplanation::class));
    $job->handle(app(AlertExplanation::class));
    $alert->refresh();
    expect($alert->ai_status)->toBe('completed')
        ->and($alert->ai_explanation['overview'])->toBe(explanationResponse()['overview'])
        ->and($alert->ai_explanation['disclaimer'])->toBe(SyndromicAlertExplainer::DISCLAIMER)
        ->and($alert->ai_model)->toBe('gemini-3-flash-preview')
        ->and($alert->ai_generated_at)->not->toBeNull()
        ->and($alert->result->getAttributes())->toBe($original)
        ->and($alert->status)->toBe('New')
        ->and($otherAlert->refresh()->ai_status)->toBe('pending')
        ->and($otherAlert->ai_explanation)->toBeNull();
    SyndromicAlertExplainer::assertPromptedTimes(1);
    SyndromicAlertExplainer::assertPrompted(function (AgentPrompt $prompt): bool {
        $data = json_decode($prompt->prompt, true, flags: JSON_THROW_ON_ERROR);
        expect($prompt->provider->name())->toBe('gemini')
            ->and($prompt->model)->toBe('gemini-3-flash-preview')
            ->and($prompt->prompt)->not->toContain('PRIVATE_SENTINEL', '987654321', 'patient_id', 'record_ids', 'scope_verification')
            ->and($prompt->attachments)->toBeEmpty()
            ->and($data['current_cases'])->toBe(10)
            ->and($data['alert_trigger'])->toBe('case_threshold')
            ->and($data['baseline_periods'])->toBe([['cases' => 1, 'attendance' => 5]])
            ->and($data)->not->toHaveKey('percentage_increase');

        return true;
    });
    Http::assertNothingSent();
});

it('records provider and malformed response failures without changing the statistical alert', function (string $failure) {
    $alert = explanationAlert();
    $before = $alert->getAttributes();
    $result = $alert->result->getAttributes();
    SyndromicAlertExplainer::fake(function () use ($failure): array {
        return match ($failure) {
            'incomplete' => ['overview' => 'Incomplete'],
            'rate-limit' => throw RateLimitedException::forProvider('gemini'),
            'connection' => throw ProviderConnectionException::forProvider('gemini'),
            default => throw new RuntimeException('PRIVATE_SECRET_MUST_NOT_BE_STORED'),
        };
    });
    explanationJob($alert)->handle(app(AlertExplanation::class));
    expect($alert->refresh()->ai_status)->toBe('failed')
        ->and($alert->ai_error)->not->toContain('PRIVATE_SECRET')
        ->and($alert->ai_explanation)->toBeNull()
        ->and($alert->status)->toBe($before['status'])
        ->and($alert->snapshot)->toBe(json_decode($before['snapshot'], true))
        ->and($alert->result->getAttributes())->toBe($result);
})->with(['incomplete', 'rate-limit', 'connection', 'unavailable']);

it('records rejected credentials and unavailable models through the SDK transport', function (int $status, string $message) {
    $alert = explanationAlert();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Simulated rejection']], $status)]);
    explanationJob($alert)->handle(app(AlertExplanation::class));
    expect($alert->refresh()->ai_status)->toBe('failed')
        ->and($alert->ai_error)->toContain($message)
        ->and($alert->ai_error)->not->toContain('synthetic-test-key');
    Http::assertSentCount(1);
})->with([[401, 'authentication'], [404, 'model is unavailable']]);

it('allows healthcare reviewers to retry failures once and ignores stale jobs', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $alert = explanationAlert();
    $stale = explanationJob($alert);
    $stale->failed(new RuntimeException('Simulated worker failure'));
    Queue::fake();
    app(AlertExplanation::class)->retry($alert->id);
    app(AlertExplanation::class)->retry($alert->id);
    Queue::assertPushed(GenerateAlertExplanation::class, 1);
    expect($alert->refresh()->ai_status)->toBe('pending')->and($alert->ai_generation_token)->not->toBe($stale->generationToken);
    SyndromicAlertExplainer::fake([explanationResponse()]);
    $stale->handle(app(AlertExplanation::class));
    $stale->failed(new RuntimeException('Late failure'));
    SyndromicAlertExplainer::assertNeverPrompted();
    expect($alert->refresh()->ai_status)->toBe('pending');
    explanationJob($alert)->handle(app(AlertExplanation::class));
    app(AlertExplanation::class)->retry($alert->id);
    Queue::assertPushed(GenerateAlertExplanation::class, 1);
    expect($alert->refresh()->ai_status)->toBe('completed');
})->with(['Admin', 'Doctor']);

it('shows saved explanations on refresh and allows reviewers to retry failures', function () {
    $alert = explanationAlert();
    explanationJob($alert)->failed(new RuntimeException('Simulated failure'));
    Queue::fake();
    SyndromicAlertExplainer::fake([explanationResponse()]);

    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $page = Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)->assertSee('Retry Generation');
    $page->call('$refresh')->assertSee('Generated Explanation');
    Queue::assertNothingPushed();
    SyndromicAlertExplainer::assertNeverPrompted();
    $page->call('retryExplanation', $alert->id)->assertSee('Pending');
    Queue::assertPushed(GenerateAlertExplanation::class, 1);
    explanationJob($alert)->handle(app(AlertExplanation::class));
    $page->call('$refresh')->assertSee(explanationResponse()['overview'])->assertDontSee('Retry Generation');
    $page->call('$refresh');
    SyndromicAlertExplainer::assertPromptedTimes(1);
});

it('blocks restricted explanation actions for staff', function (string $action) {
    $alert = explanationAlert();
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $page = Livewire::test(SyndromicSurveillance::class);
    $this->actingAs(User::factory()->create(['role' => 'Local Health Unit Staff']));
    $parameters = $action === 'regenerateExplanation' ? [$alert->id, $alert->ai_generation_token] : [$alert->id];
    $page->call($action, ...$parameters)->assertForbidden();
    $this->get(route('surveillance.alerts'))->assertForbidden();
})->with(['retryExplanation', 'openAlert', 'regenerateExplanation']);

it('records dispatch failures and preserves the original saved alert', function () {
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('PRIVATE_QUEUE_SECRET'));
    $alert = explanationAlert();
    expect($alert->ai_status)->toBe('failed')->and($alert->ai_error)->toContain('Queue dispatch failed')
        ->and($alert->ai_error)->not->toContain('PRIVATE_QUEUE_SECRET')
        ->and($alert->status)->toBe('New')->and($alert->result->observed)->toBe(10);
});

it('keeps earlier explanations and exact engine values available without automatic regeneration', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $alert = explanationAlert();
    $legacy = [
        'overview' => 'Previously saved overview.',
        'statistical_interpretation' => 'Previously saved detailed statistical text.',
        'public_health_implications' => 'The pattern may warrant review.',
        'suggested_actions' => ['Review local records.'],
        'disclaimer' => 'Previously saved reminder.',
    ];
    $alert->update([
        'ai_status' => 'completed', 'ai_explanation' => $legacy,
        'ai_model' => 'original-model', 'ai_generated_at' => now()->subDay(),
    ]);
    $alert->result->update(['adjusted_probability' => 0.0000000002813429876]);
    $original = $alert->result->fresh()->getAttributes();
    Queue::fake();
    $page = Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->assertSee('Previously saved overview.')
        ->assertSee('Previously saved detailed statistical text.')
        ->assertSee('Technical Details')
        ->assertSee('2.813e-10')
        ->assertSee('Regenerate Explanation')
        ->assertSee(SyndromicAlertExplainer::DISCLAIMER);
    $page->call('$refresh');
    expect($alert->refresh()->ai_explanation)->toBe($legacy)
        ->and($alert->result->fresh()->getAttributes())->toBe($original);
    Queue::assertNothingPushed();
});

it('regenerates only on an intentional authorized request and preserves saved content on failure', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]));
    $alert = explanationAlert();
    SyndromicAlertExplainer::fake([explanationResponse()]);
    explanationJob($alert)->handle(app(AlertExplanation::class));
    $alert->refresh();
    $saved = $alert->ai_explanation;
    $generatedAt = $alert->ai_generated_at->toIso8601String();
    $token = $alert->ai_generation_token;
    $statistics = $alert->result->getAttributes();
    Queue::fake();
    $page = Livewire::test(SyndromicSurveillance::class)->call('openAlert', $alert->id)
        ->assertDontSee('What Happened?')->assertSee('Why Was This Alert Generated?')
        ->assertSee('What Does This Mean?')->assertSee('Recommended Actions')->assertSee('Important Reminder');
    $page->call('regenerateExplanation', $alert->id, $token)->assertSee('Pending')->assertSee($saved['headline']);
    $page->call('regenerateExplanation', $alert->id, $token);
    Queue::assertPushed(GenerateAlertExplanation::class, 1);
    expect($alert->refresh()->ai_explanation)->toBe($saved);
    config(['ai.providers.gemini.models.text.default' => 'synthetic-retry-model']);
    SyndromicAlertExplainer::fake(fn () => throw new RuntimeException('Simulated provider outage'));
    explanationJob($alert)->handle(app(AlertExplanation::class));
    expect($alert->refresh()->ai_status)->toBe('failed')
        ->and($alert->ai_explanation)->toBe($saved)
        ->and($alert->ai_model)->toBe('gemini-3-flash-preview')
        ->and($alert->ai_generated_at->toIso8601String())->toBe($generatedAt);
    $page->call('$refresh')->assertSee('Retry Generation')->assertSee($saved['headline']);
    $page->call('retryExplanation', $alert->id);
    config(['ai.providers.gemini.models.text.default' => 'gemini-3-flash-preview']);
    $replacement = array_replace(explanationResponse(), ['headline' => 'Updated Plain Language Headline']);
    SyndromicAlertExplainer::fake([$replacement]);
    explanationJob($alert)->handle(app(AlertExplanation::class));
    $page->call('$refresh')->assertSee($replacement['headline']);
    app(AlertExplanation::class)->regenerate($alert->id, $token);
    Queue::assertPushed(GenerateAlertExplanation::class, 2);
    expect($alert->refresh()->ai_status)->toBe('completed')
        ->and($alert->ai_explanation['format_version'])->toBe(3)
        ->and($alert->result->fresh()->getAttributes())->toBe($statistics);
})->with(['Admin', 'Doctor']);

it('rejects responses with too few or too many recommended actions', function (int $actionCount) {
    $alert = explanationAlert();
    $response = array_replace(explanationResponse(), ['suggested_actions' => array_fill(0, $actionCount, 'Review local records.')]);
    SyndromicAlertExplainer::fake([$response]);
    explanationJob($alert)->handle(app(AlertExplanation::class));
    expect($alert->refresh()->ai_status)->toBe('failed')
        ->and($alert->ai_explanation)->toBeNull()
        ->and($alert->ai_error)->toContain('incomplete or invalid');
})->with([2, 5]);

it('rejects lengthy narrative sections rather than saving an unreadable response', function () {
    $alert = explanationAlert();
    SyndromicAlertExplainer::fake([array_replace(explanationResponse(), ['overview' => str_repeat('Long ', 150)])]);
    explanationJob($alert)->handle(app(AlertExplanation::class));
    expect($alert->refresh()->ai_status)->toBe('failed')->and($alert->ai_explanation)->toBeNull();
});

it('shows engine counts and local monitoring dates without a test badge or renaming saved classifications', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $alert = explanationAlert();
    $alert->result->run->update([
        'window_start' => '2026-11-20 20:30:00',
        'window_end' => '2026-11-22 20:30:00',
    ]);
    $alert->result->update(['syndrome_name' => 'SIMULATED Febrile', 'observed' => 12, 'expected' => 1.05]);
    $response = array_replace(explanationResponse(), ['headline' => 'More SIMULATED Febrile Cases Than Usual']);
    $alert->update(['ai_status' => 'completed', 'ai_explanation' => $response + ['format_version' => 3]]);
    $originalResult = $alert->result->fresh()->getAttributes();
    $html = Blade::render('<x-alert-explanation :alert="$alert" />', ['alert' => $alert->fresh('result.run')]);
    $summary = Str::before($html, 'Technical Details');

    expect($summary)->toContain('Generated Explanation', 'More Febrile Cases Than Usual', 'SIMULATED Febrile', '12 reported cases', '1.05 expected')
        ->not->toContain('AI-Generated Explanation', 'TEST DATA', 'More SIMULATED Febrile Cases Than Usual', '04:30:00', 'Asia/Manila')
        ->and($html)->toContain('21 Nov 2026 04:30:00', '23 Nov 2026 04:30:00')
        ->and($alert->fresh()->ai_explanation['headline'])->toBe($response['headline'])
        ->and($alert->result->fresh()->getAttributes())->toBe($originalResult);
    if (filter_var(getenv('AHC_FORM_BROWSER_FIXTURE'), FILTER_VALIDATE_BOOLEAN)) {
        Vite::useHotFile(storage_path('framework/form-fixtures.hot'));
        File::put(storage_path('app/private/form-interaction-alert-investigation.json'), json_encode([
            'html' => $this->get(route('surveillance.investigation', ['alertId' => $alert->id]))->assertOk()->getContent(),
            'responses' => [],
        ], JSON_THROW_ON_ERROR));
    }
});

it('does not label ordinary syndromes as test data or invent an unavailable expected count', function () {
    config(['surveillance.demo' => false]);
    $alert = explanationAlert();
    $alert->result->update(['syndrome_name' => 'Febrile', 'expected' => null]);
    $alert->update(['ai_status' => 'completed', 'ai_explanation' => explanationResponse() + ['format_version' => 3]]);
    $html = Blade::render('<x-alert-explanation :alert="$alert" />', ['alert' => $alert->fresh('result.run')]);
    $summary = Str::before($html, 'Technical Details');

    expect($summary)->toContain('Febrile', 'Not recorded expected')
        ->not->toContain('TEST DATA', '>0.00</dd>');
});

it('preserves the previous response format and its extra context without requesting another generation', function () {
    $alert = explanationAlert();
    $previous = explanationResponse() + [
        'format_version' => 2, 'what_happened' => 'Saved original context for this alert.',
    ];
    $previous['suggested_actions'] = ['Original action one.', 'Original action two.', 'Original action three.', 'Original action four.', 'Original action five.'];
    $alert->update(['ai_status' => 'completed', 'ai_explanation' => $previous]);
    Queue::fake();
    $html = Blade::render('<x-alert-explanation :alert="$alert" />', ['alert' => $alert->fresh('result.run')]);

    expect($html)->toContain('Previously Saved Context', 'Saved original context for this alert.', 'Original action five.')
        ->and($alert->fresh()->ai_explanation)->toBe($previous);
    Queue::assertNothingPushed();
});

it('accepts four distinct relevant actions', function () {
    $alert = explanationAlert();
    $response = explanationResponse();
    $response['suggested_actions'][] = 'Follow local health center investigation and prevention protocols.';
    SyndromicAlertExplainer::fake([$response]);
    explanationJob($alert)->handle(app(AlertExplanation::class));
    expect($alert->fresh()->ai_status)->toBe('completed')
        ->and($alert->fresh()->ai_explanation['suggested_actions'])->toHaveCount(4);
});

it('rejects repeated actions rather than saving repetitive recommendations', function () {
    $alert = explanationAlert();
    $response = array_replace(explanationResponse(), ['suggested_actions' => array_fill(0, 3, 'Review the reported symptoms.')]);
    SyndromicAlertExplainer::fake([$response]);
    explanationJob($alert)->handle(app(AlertExplanation::class));
    expect($alert->fresh()->ai_status)->toBe('failed')->and($alert->fresh()->ai_explanation)->toBeNull();
});

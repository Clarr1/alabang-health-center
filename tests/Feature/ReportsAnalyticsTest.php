<?php

use App\Livewire\ReportsAnalytics;
use App\Models\PatientInformation;
use App\Models\Queue;
use App\Models\SurveillanceAlert;
use App\Models\SurveillanceClassification;
use App\Models\SurveillanceRun;
use App\Models\Symptom;
use App\Models\User;
use App\Services\HealthCenterReport;
use App\Services\SurveillanceAdministration;
use Carbon\CarbonImmutable;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use Livewire\Drawer\Utils;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00:00', 'Asia/Manila'));
    Vite::useHotFile(storage_path('framework/report-tests.hot'));
});

/** @return array{0: User, 1: PatientInformation} */
function reportingRecords(): array
{
    $admin = User::factory()->create(['role' => 'Admin']);
    test()->actingAs($admin);
    $child = PatientInformation::factory()->create(['registration_date' => '2026-11-28', 'birthdate' => '2018-06-01', 'sex' => 'Male']);
    $adult = PatientInformation::factory()->create(['registration_date' => '2026-11-29', 'birthdate' => '1980-06-01', 'sex' => 'Female']);
    $older = PatientInformation::factory()->create(['registration_date' => '2026-10-01']);
    foreach (['2026-11-28', '2026-11-29', '2026-10-01'] as $date) {
        DB::table('queue_days')->insertOrIgnore(['queue_date' => $date, 'last_number' => 0]);
    }
    $fever = Symptom::where('name', 'Fever')->firstOrFail();
    $rule = app(SurveillanceAdministration::class)->saveDefinition([
        'name' => 'Test Febrile', 'description' => 'Automated test definition', 'is_active' => true,
        'symptom_ids' => [$fever->id], 'minimum_matches' => 1, 'applies_from' => '2026-10-01',
        'rationale' => 'Test definition for report calculations.',
    ]);
    foreach (['2026-11-28', '2026-11-29', '2026-10-01'] as $index => $date) {
        $patient = $index === 2 ? $older : $child;
        $queue = Queue::factory()->create(['patient_id' => $patient->patient_id, 'queue_date' => $date, 'status' => 'Completed']);
        $vital = VitalSignFactory::new()->create(['patient_id' => $patient->patient_id, 'queue_id' => $queue->queue_id, 'recorded_by' => $admin->user_id]);
        $record = MedicalRecordFactory::new()->create([
            'queue_id' => $queue->queue_id, 'patient_id' => $patient->patient_id, 'vital_signs_id' => $vital->vital_id, 'handled_by' => $admin->user_id,
            'consultation_date' => $date, 'diagnosis' => 'Viral illness', 'chief_complaint' => 'Fever since yesterday', 'custom_symptoms' => ['Fever'],
        ]);
        $record->symptoms()->attach($fever->id, ['symptom_name' => 'Fever']);
        if ($index === 1) {
            $record->addendums()->create(['patient_id' => $patient->patient_id, 'user_id' => $admin->user_id, 'addendum_type' => 'correction', 'reason' => 'Correction', 'content' => 'Assessment correction', 'corrected_field' => 'diagnosis', 'corrected_value' => 'Corrected assessment', 'status' => 'approved', 'created_at' => now()]);
        }
        SurveillanceClassification::create([
            'medical_record_id' => $record->medical_record_id, 'syndrome_category_id' => $rule->syndrome_category_id,
            'syndrome_rule_version_id' => $rule->id, 'occurred_at' => $index === 0 ? '2026-11-27 16:00:00' : $date.' 12:00:00', 'matches' => true, 'evidence' => [],
        ]);
    }
    Queue::factory()->create(['patient_id' => $adult->patient_id, 'status' => 'In Consultation', 'consultation_draft' => ['diagnosis' => 'Unsaved draft diagnosis']]);
    SurveillanceAlert::create(['reference' => 'REPORT-TEST', 'syndrome' => 'Test Febrile', 'mode' => 'development', 'status' => 'New', 'snapshot' => [], 'peak_count' => 2, 'first_detected_at' => '2026-11-27 16:00:00', 'detected_at' => '2026-11-27 16:00:00', 'last_qualifying_at' => '2026-11-29 12:00:00']);
    SurveillanceRun::create(['source' => 'Manual', 'status' => 'Completed', 'window_start' => '2026-11-27 12:00:00', 'window_end' => '2026-11-29 12:00:00', 'settings' => [], 'eligible_cases' => 2]);

    return [$admin, $child];
}

it('enforces report page print and PDF permissions using stored account roles', function (string $role, bool $active, int $status) {
    $user = User::factory()->create(['role' => $role, 'is_active' => $active]);
    foreach (['reports.index', 'reports.print', 'reports.pdf'] as $name) {
        $this->actingAs($user)->get(route($name, ['from' => '2026-11-30', 'to' => '2026-11-30']))->assertStatus($status);
    }
    Livewire::actingAs($user)->test(ReportsAnalytics::class)->assertStatus($status);
    $response = $this->actingAs($user)->get(route('dashboard'));
    if ($status === 200) {
        $response->assertSee('aria-label="Reports &amp; Analytics"', false);
    } else {
        $response->assertDontSee('aria-label="Reports &amp; Analytics"', false);
    }
})->with([['Admin', true, 200], ['Doctor', true, 200], ['Local Health Unit Staff', true, 200], ['Local Health Unit Staff', false, 403], ['Doctor', false, 403], ['Admin', false, 403]]);

it('requires authentication for every reporting endpoint', function () {
    foreach (['reports.index', 'reports.print', 'reports.pdf'] as $name) {
        $this->get(route($name))->assertRedirect(route('login'));
    }
});

it('calculates actual cohorts clinical corrections visits and surveillance without adding overlapping snapshots', function () {
    reportingRecords();
    $report = app(HealthCenterReport::class)->build('2026-11-28', '2026-11-30');
    expect($report['allPatients'])->toBe(3)->and($report['summary'])->toBe([
        'Registered patients' => 2, 'Saved general check-ups' => 2, 'Completed visits' => 2, 'Unique visiting patients' => 2,
        'Total visits' => 3, 'Service days' => 2, 'Detected alerts' => 1, 'Matching syndrome encounters' => 2,
    ])->and($report['charts']['activity']['datasets'][0]['data'])->toBe([1, 1, 1])
        ->and($report['charts']['activity']['datasets'][1]['data'])->toBe([1, 1, 0])
        ->and($report['charts']['age']['datasets'][0]['data'])->toBe([1, 0, 1, 0])
        ->and($report['charts']['sex']['datasets'][0]['data'])->toBe([1, 1, 0])
        ->and($report['charts']['symptoms']['datasets'][0]['data'])->toBe([2])
        ->and($report['charts']['diagnoses']['labels'])->toContain('Viral illness', 'Corrected assessment')
        ->and($report['charts']['diagnoses']['labels'])->not->toContain('Unsaved draft diagnosis')
        ->and($report['charts']['cases']['datasets'][0]['data'])->toBe([1, 1, 0])
        ->and($report['complaints'])->toBe(['Fever since yesterday' => 2])->and($report['history'])->toHaveCount(1);
    $boundary = app(HealthCenterReport::class)->build('2026-11-27', '2026-11-27');
    expect($boundary['summary']['Detected alerts'])->toBe(0)->and($boundary['summary']['Matching syndrome encounters'])->toBe(0);
});

it('applies presets and validated custom ranges consistently and keeps exports on the applied range', function (string $role) {
    reportingRecords();
    $user = User::factory()->create(['role' => $role]);
    $form = Livewire::actingAs($user)->test(ReportsAnalytics::class)->assertSet('appliedFrom', '2026-11-01')
        ->set('period', 'today')->assertSet('appliedFrom', '2026-11-30')
        ->set('period', 'week')->assertSet('appliedFrom', '2026-11-30')
        ->set('period', 'year')->assertSet('appliedFrom', '2026-01-01')
        ->set('period', 'custom')->set('from', '2026-11-28')->set('to', '2026-11-29')->call('generate')->assertHasNoErrors()
        ->assertSet('appliedFrom', '2026-11-28')->assertSet('appliedTo', '2026-11-29');
    expect($form->get('report')['summary']['Total visits'])->toBe(2);
    $form->set('from', '2026-11-30')->call('generate')->assertHasErrors('from')->assertSet('appliedFrom', '2026-11-28');
})->with(['Admin', 'Local Health Unit Staff']);

it('rejects invalid report dates in both the UI and exports', function (string $from, string $to) {
    $admin = User::factory()->create(['role' => 'Admin']);
    Livewire::actingAs($admin)->test(ReportsAnalytics::class)->set('period', 'custom')->set('from', $from)->set('to', $to)->call('generate')->assertHasErrors();
    foreach (['reports.pdf', 'reports.print'] as $name) {
        $this->actingAs($admin)->getJson(route($name, compact('from', 'to')))->assertUnprocessable();
    }
})->with([['2026-11-31', '2026-11-30'], ['2026-11-30', '2026-11-29'], ['2026-11-30', '2026-12-01'], ['2010-01-01', '2026-11-30']]);

it('renders a truthful empty report and monthly zero-filled series for long ranges', function () {
    $this->actingAs(User::factory()->create(['role' => 'Admin']));
    $report = app(HealthCenterReport::class)->build('2026-01-01', '2026-11-30');
    expect(array_sum($report['summary']))->toBe(0)->and($report['charts']['activity']['labels'])->toHaveCount(11)
        ->and(array_sum($report['charts']['activity']['datasets'][0]['data']))->toBe(0);
    $this->get(route('reports.index'))->assertOk()->assertSee('No records in this date range.');
});

it('exports the selected database statistics to printable HTML and a valid private PDF', function () {
    [$admin] = reportingRecords();
    $parameters = ['from' => '2026-11-28', 'to' => '2026-11-30'];
    $response = $this->actingAs($admin)->get(route('reports.print', $parameters))->assertOk()
        ->assertSee('28 Nov 2026')->assertSee('30 Nov 2026')->assertSee('Corrected assessment')
        ->assertSee('window.print()', false)->assertSee('Counting rules and scope');
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    expect(substr_count($response->getContent(), 'data:image/svg+xml;base64,'))->toBe(count(HealthCenterReport::CHART_KEYS));
    $pdf = $this->get(route('reports.pdf', $parameters))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-')->and($pdf->headers->get('Content-Disposition'))->toContain('attachment');
    if (getenv('AHC_FORM_BROWSER_FIXTURE') === '1') {
        File::put(storage_path('app/private/report-preview.pdf'), $pdf->getContent());
        File::put(storage_path('app/private/report-print.html'), $response->getContent());
        $form = Livewire::test(ReportsAnalytics::class);
        $html = preg_replace('/ wire:(snapshot|effects)="[^"]*"/', '', $form->html());
        $html = Utils::insertAttributesIntoHtmlRoot($html, ['wire:snapshot' => json_encode($form->snapshot, JSON_THROW_ON_ERROR), 'wire:effects' => '{}']);
        $fixture = ['html' => view('layouts.app', ['slot' => new HtmlString($html)])->render(), 'responses' => []];
        foreach (['today', 'month'] as $period) {
            $form->set('period', $period);
            $fixture['responses'][$period] = ['snapshot' => json_encode($form->snapshot, JSON_THROW_ON_ERROR), 'effects' => $form->effects];
        }
        $form->set('chartFilters.diagnoses.from', '2026-11-29')->set('chartFilters.diagnoses.to', '2026-11-29')->call('applyChartFilter', 'diagnoses');
        $fixture['responses']['diagnoses'] = ['snapshot' => json_encode($form->snapshot, JSON_THROW_ON_ERROR), 'effects' => $form->effects];
        $form->call('resetChartFilter', 'diagnoses');
        $fixture['responses']['resetChart'] = ['snapshot' => json_encode($form->snapshot, JSON_THROW_ON_ERROR), 'effects' => $form->effects];
        File::put(storage_path('app/private/form-interaction-reports.json'), json_encode($fixture, JSON_THROW_ON_ERROR));
    }
});

it('filters a single chart independently and resets it to the page dates', function () {
    [$admin] = reportingRecords();
    $form = Livewire::actingAs($admin)->test(ReportsAnalytics::class);
    $baseline = $form->get('report');
    $form->set('chartFilters.diagnoses.from', '2026-11-29')->set('chartFilters.diagnoses.to', '2026-11-29')
        ->call('applyChartFilter', 'diagnoses')->assertHasNoErrors()->assertSet('appliedFrom', '2026-11-01');
    $charts = $form->get('chartReports');
    expect($charts['diagnoses']['chart']['labels'])->toBe(['Corrected assessment'])
        ->and($charts['diagnoses']['from'])->toBe('2026-11-29')
        ->and($charts['activity']['from'])->toBe('2026-11-01')
        ->and($charts['activity']['chart'])->toBe($baseline['charts']['activity'])
        ->and($form->get('report')['summary'])->toBe($baseline['summary']);
    $form->set('chartFilters.diagnoses.from', '2026-11-30')->call('applyChartFilter', 'diagnoses')
        ->assertHasErrors('chartFilters.diagnoses.from')->assertSet('chartRanges.diagnoses.from', '2026-11-29')
        ->call('resetChartFilter', 'diagnoses')->assertHasNoErrors()->assertSet('chartRanges.diagnoses.from', '2026-11-01')
        ->set('period', 'today')->assertSet('chartRanges', [])->assertSet('chartFilters.diagnoses.from', '2026-11-30');
});

it('downloads only the selected chart with its own reporting dates', function (string $chart) {
    [$admin] = reportingRecords();
    $parameters = ['from' => '2026-11-29', 'to' => '2026-11-29', 'chart' => $chart];
    $response = $this->actingAs($admin)->get(route('reports.print', $parameters))->assertOk()
        ->assertDontSee('Health center summary')->assertDontSee('Historical surveillance checks');
    $data = $response->viewData('report');
    expect(array_keys($data['charts']))->toBe([$chart])->and($data['from'])->toBe('2026-11-29')->and($data['to'])->toBe('2026-11-29');
    expect(substr_count($response->getContent(), 'data:image/svg+xml;base64,'))->toBe(1);
    $pdf = $this->get(route('reports.pdf', $parameters))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-')->and($pdf->headers->get('Content-Disposition'))->toContain('health-center-'.$chart.'-2026-11-29');
    if ($chart === 'diagnoses' && getenv('AHC_FORM_BROWSER_FIXTURE') === '1') {
        File::put(storage_path('app/private/individual-chart-report.pdf'), $pdf->getContent());
    }
})->with(HealthCenterReport::CHART_KEYS);

it('validates chart identifiers and protects individual report exports', function () {
    $admin = User::factory()->create(['role' => 'Admin']);
    Livewire::actingAs($admin)->test(ReportsAnalytics::class)->call('applyChartFilter', 'unknown')->assertHasErrors('chart');
    $this->actingAs($admin)->getJson(route('reports.pdf', ['from' => '2026-11-29', 'to' => '2026-11-29', 'chart' => 'unknown']))->assertUnprocessable();
    $staff = User::factory()->create(['role' => 'Local Health Unit Staff', 'is_active' => false]);
    $this->actingAs($staff)->get(route('reports.pdf', ['from' => '2026-11-29', 'to' => '2026-11-29', 'chart' => 'diagnoses']))->assertForbidden();
});

it('reauthorizes generation after report access is revoked', function () {
    $user = User::factory()->create(['role' => 'Doctor']);
    $form = Livewire::actingAs($user)->test(ReportsAnalytics::class);
    $user->forceFill(['is_active' => false])->save();
    Livewire::actingAs($user);
    $form->call('generate')->assertForbidden();
});

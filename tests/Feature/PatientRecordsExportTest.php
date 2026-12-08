<?php

use App\Livewire\PatientTable;
use App\Models\AuditLog;
use App\Models\Household;
use App\Models\ImmunizationDose;
use App\Models\PatientCondition;
use App\Models\PatientInformation;
use App\Models\PatientProfile;
use App\Models\User;
use App\Models\VitalSign;
use App\Services\PatientRecordsExport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

/** @return array<string, SimpleXMLElement> */
function patientExportWorkbook(string $content): array
{
    $file = tmpfile();
    fwrite($file, $content);
    $zip = new ZipArchive;
    expect($zip->open(stream_get_meta_data($file)['uri'], ZipArchive::CHECKCONS))->toBeTrue();
    $parts = [];
    try {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $xml = simplexml_load_string($zip->getFromIndex($index));
            expect($xml)->not->toBeFalse();
            $parts[$name] = $xml;
        }
    } finally {
        $zip->close();
        fclose($file);
    }

    return $parts;
}

/** @return array<int, array<string, string>> */
function patientExportRows(SimpleXMLElement $sheet): array
{
    $rows = [];
    $headers = [];
    foreach ($sheet->sheetData->row as $index => $row) {
        $values = [];
        foreach ($row->c as $cell) {
            $values[] = (string) $cell->is->t;
        }
        if ($headers === []) {
            $headers = $values;
        } else {
            $rows[] = array_combine($headers, $values);
        }
    }

    return $rows;
}

it('downloads all pages once with registration and related values in a valid formatted workbook', function (string $role) {
    $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 7));
    $user = User::factory()->create(['role' => $role]);
    $family = Household::factory()->create(['family_number' => '00000123']);
    $patient = PatientInformation::factory()->create([
        'first_name' => '=HYPERLINK("https://example.test")', 'household_id' => $family->id,
        'birthdate' => '2000-01-15', 'contact_number' => '09170000001',
        'registration_date' => '2026-12-01', 'household_relationship' => 'Child',
    ]);
    PatientInformation::factory()->count(12)->create();
    PatientProfile::factory()->create([
        'patient_id' => $patient->patient_id, 'philhealth_number' => '00009876',
        'civil_status' => 'Single', 'pregnant' => 'Yes', 'headss_home' => 'Confidential home assessment',
    ]);
    PatientCondition::factory()->count(2)->create(['patient_id' => $patient->patient_id, 'recorded_by' => $user->getKey()]);
    ImmunizationDose::factory()->create(['patient_id' => $patient->patient_id, 'recorded_by' => $user->getKey(), 'administered_at' => '2026-12-02']);

    $component = Livewire::actingAs($user)->test(PatientTable::class)->call('gotoPage', 2)
        ->call('exportToExcel')->assertHasNoErrors()
        ->assertFileDownloaded('Alabang_Health_Center_Patient_Records_2026-12-07.xlsx', contentType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $parts = patientExportWorkbook(base64_decode($component->effects['download']['content']));
    $sheet = $parts['xl/worksheets/sheet1.xml'];
    foreach ($sheet->sheetData->row[1]->c as $cell) {
        expect((string) $cell['t'])->toBe('inlineStr');
    }
    expect($sheet->xpath('//*[local-name()="f"]'))->toBe([]);
    $rows = patientExportRows($sheet);
    expect($rows)->toHaveCount(13)
        ->and(array_unique(array_column($rows, 'Patient ID')))->toHaveCount(13);
    $exported = collect($rows)->firstWhere('Patient ID', (string) $patient->patient_id);
    expect($exported['First Name'])->toBe($patient->first_name)
        ->and($exported['Family Number'])->toBe('00000123')
        ->and($exported['Contact Number'])->toBe('09170000001')
        ->and($exported['Date of Birth'])->toBe('2000-01-15')
        ->and($exported['Current Age'])->toBe('26')
        ->and($exported['Registration Date'])->toBe('2026-12-01')
        ->and($exported['Family and Membership Information: PhilHealth number'])->toBe('00009876')
        ->and($exported['Personal Information: Civil status'])->toBe('Single')
        ->and($exported['Household: Family name / household label'])->toBe($family->label)
        ->and(array_key_exists('Women of Reproductive Age: Pregnant', $exported))->toBe($role === 'Admin')
        ->and(array_key_exists('Adolescent HEADSS Assessment: H – Home', $exported))->toBe($role === 'Admin');
    expect(patientExportRows($parts['xl/worksheets/sheet2.xml']))->toHaveCount(2)
        ->and(patientExportRows($parts['xl/worksheets/sheet3.xml'])[0])->toMatchArray([
            'Patient ID' => (string) $patient->patient_id, 'Date administered' => '2026-12-02',
        ])
        ->and((string) $sheet->sheetViews->sheetView->pane['state'])->toBe('frozen')
        ->and((string) $sheet->autoFilter['ref'])->toEndWith('14')
        ->and((string) $sheet->sheetData->row[0]->c[0]['s'])->toBe('1')
        ->and(count($sheet->cols->col))->toBe(count($exported))
        ->and(isset($parts['xl/styles.xml']->fonts->font[1]->b))->toBeTrue()
        ->and(count($parts['xl/workbook.xml']->sheets->sheet))->toBe(3);
    $audit = AuditLog::where('action', 'EXPORT')->sole();
    expect($audit->new_values)->toBe(['patient_count' => 13])
        ->and($audit->user_id)->toBe($user->getKey())
        ->and(PatientInformation::count())->toBe(13);
})->with(['Admin', 'Local Health Unit Staff']);

it('handles empty and unmatched exports without a download or audit', function (bool $hasPatients) {
    if ($hasPatients) {
        PatientInformation::factory()->create();
    }
    Livewire::actingAs(User::factory()->create())->test(PatientTable::class)
        ->set('search', $hasPatients ? 'NoMatchingPatient' : '')
        ->call('exportToExcel')->assertHasErrors('export')->assertNoFileDownloaded()
        ->assertSee('No patient records match');
    expect(AuditLog::where('action', 'EXPORT')->count())->toBe(0);
})->with([true, false]);

it('exports the same search status sex and last visit filters as the directory', function (string $lastVisit) {
    $user = User::factory()->create();
    $match = PatientInformation::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'sex' => 'Female']);
    $excluded = PatientInformation::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'sex' => 'Male']);
    PatientInformation::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos', 'sex' => 'Female', 'status' => 'Inactive']);
    PatientInformation::factory()->create(['first_name' => 'Ana', 'last_name' => 'Santos', 'sex' => 'Female']);
    PatientCondition::factory()->create(['patient_id' => $excluded->patient_id, 'recorded_by' => $user->getKey()]);
    if ($lastVisit !== 'never') {
        VitalSign::create(['patient_id' => $match->patient_id, 'recorded_at' => now('Asia/Manila'), 'recorded_by' => $user->getKey()]);
    }
    $component = Livewire::actingAs($user)->test(PatientTable::class)
        ->set('search', 'Santos Maria')->set('sex', 'Female')->set('recordStatus', 'Active')->set('lastVisit', $lastVisit);
    expect($component->instance()->patients->total())->toBe(1);
    $component->call('exportToExcel')->assertHasNoErrors()->assertFileDownloaded();
    $parts = patientExportWorkbook(base64_decode($component->effects['download']['content']));
    expect(array_column(patientExportRows($parts['xl/worksheets/sheet1.xml']), 'Patient ID'))->toBe([(string) $match->patient_id])
        ->and(patientExportRows($parts['xl/worksheets/sheet2.xml']))->toBe([]);
})->with(['never', 'today', 'week', 'month']);

it('denies direct export calls after permissions are revoked', function (string $role, bool $active) {
    $user = User::factory()->create(['role' => 'Admin']);
    $component = Livewire::actingAs($user)->test(PatientTable::class);
    $user->forceFill(['role' => $role, 'is_active' => $active])->saveQuietly();
    $component->call('exportToExcel')->assertForbidden()->assertNoFileDownloaded();
    expect(AuditLog::where('action', 'EXPORT')->count())->toBe(0);
})->with([['Doctor', true], ['Admin', false], ['Local Health Unit Staff', false]]);

it('requires authentication at the export service boundary', function () {
    app(PatientRecordsExport::class)->generate(PatientInformation::query());
})->throws(AuthorizationException::class);

it('shows safe feedback if workbook generation fails', function () {
    PatientInformation::factory()->create();
    $this->mock(PatientRecordsExport::class)->shouldReceive('generate')->once()->andThrow(new RuntimeException('Private database detail'));
    Livewire::actingAs(User::factory()->create())->test(PatientTable::class)
        ->call('exportToExcel')->assertHasErrors('export')->assertNoFileDownloaded()
        ->assertSee('The patient export could not be generated')->assertDontSee('Private database detail');
});

it('exports a multi chunk dataset with bounded query sizes and no per patient queries', function () {
    $this->actingAs(User::factory()->create());
    $family = Household::factory()->create();
    $records = PatientInformation::factory()->count(1001)->raw(['household_id' => $family->id]);
    foreach (array_chunk($records, 100) as $chunk) {
        PatientInformation::insert($chunk);
    }
    DB::enableQueryLog();
    $file = app(PatientRecordsExport::class)->generate(PatientInformation::query()->orderBy('patient_id'));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    try {
        $parts = patientExportWorkbook(stream_get_contents($file));
        expect(patientExportRows($parts['xl/worksheets/sheet1.xml']))->toHaveCount(1001)
            ->and(count($queries))->toBeLessThan(30)
            ->and(collect($queries)->filter(fn (array $query): bool => str_contains($query['query'], 'limit 250'))->count())->toBeGreaterThan(0);
    } finally {
        fclose($file);
    }
});

it('opens the workbook in Microsoft Excel with the expected values and formatting', function () {
    $this->actingAs(User::factory()->create());
    $patient = PatientInformation::factory()->create(['contact_number' => '09170000001']);
    $file = app(PatientRecordsExport::class)->generate(PatientInformation::query()->orderBy('patient_id'));
    $path = stream_get_meta_data($file)['uri'].'.xlsx';
    file_put_contents($path, stream_get_contents($file));
    $quotedPath = str_replace("'", "''", $path);
    $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$excel = New-Object -ComObject Excel.Application
$excel.Visible = $false
$excel.DisplayAlerts = $false
$excel.AutomationSecurity = 3
$book = $null
try {
    $book = $excel.Workbooks.Open('WORKBOOK_PATH', 0, $true)
    $sheet = $book.Worksheets.Item('Patients')
    [ordered]@{
        sheets = $book.Worksheets.Count
        rows = $sheet.UsedRange.Rows.Count
        patientId = $sheet.Cells.Item(2, 1).Text
        contact = $sheet.Cells.Item(2, 9).Text
        boldHeader = $sheet.Cells.Item(1, 1).Font.Bold
        frozen = $excel.ActiveWindow.FreezePanes
        filters = $sheet.AutoFilterMode
    } | ConvertTo-Json -Compress
} finally {
    if ($null -ne $book) { $book.Close($false) }
    $excel.Quit()
    [void][System.Runtime.InteropServices.Marshal]::FinalReleaseComObject($excel)
}
POWERSHELL;
    try {
        $process = new Process(['powershell', '-NoProfile', '-NonInteractive', '-Command', str_replace('WORKBOOK_PATH', $quotedPath, $script)]);
        $process->setTimeout(60)->mustRun();
        expect(json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'sheets' => 3, 'rows' => 2, 'patientId' => (string) $patient->patient_id,
            'contact' => '09170000001', 'boldHeader' => true, 'frozen' => true, 'filters' => true,
        ]);
    } finally {
        fclose($file);
        unlink($path);
    }
})->skip(PHP_OS_FAMILY !== 'Windows' || getenv('AHC_VALIDATE_EXCEL') !== '1', 'Opt in with AHC_VALIDATE_EXCEL=1 on a Windows machine with Excel installed.');

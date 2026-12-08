<?php

use App\Livewire\MedicalRecordsTable;
use App\Models\AuditLog;
use App\Models\Household;
use App\Models\ImmunizationDose;
use App\Models\MedicalRecord;
use App\Models\MedicalRecordAddendum;
use App\Models\PatientInformation;
use App\Models\PrenatalRecord;
use App\Models\Prescription;
use App\Models\PrescriptionMedication;
use App\Models\Queue;
use App\Models\User;
use App\Models\VaccineRecord;
use App\Services\MedicalRecordsExport;
use Database\Factories\MedicalRecordFactory;
use Database\Factories\VitalSignFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

/** @return array<string, SimpleXMLElement> */
function medicalExportParts(string $content): array
{
    $file = tmpfile();
    fwrite($file, $content);
    $zip = new ZipArchive;
    expect($zip->open(stream_get_meta_data($file)['uri'], ZipArchive::CHECKCONS))->toBeTrue();
    try {
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $xml = simplexml_load_string($zip->getFromIndex($index));
            expect($xml)->not->toBeFalse();
            $parts[$zip->getNameIndex($index)] = $xml;
        }

        return $parts;
    } finally {
        $zip->close();
        fclose($file);
    }
}

/** @return array<int, array<string, string>> */
function medicalExportRows(SimpleXMLElement $sheet): array
{
    $headers = [];
    $rows = [];
    foreach ($sheet->sheetData->row as $row) {
        $values = [];
        foreach ($row->c as $cell) {
            $values[] = isset($cell->v) ? (string) $cell->v : (string) $cell->is->t;
        }
        if ($headers === []) {
            $headers = $values;
        } else {
            $rows[] = array_combine($headers, $values);
        }
    }

    return $rows;
}

function medicalExportVisit(string $service, ?PatientInformation $patient = null, string $date = '2026-10-10'): MedicalRecord|PrenatalRecord|VaccineRecord
{
    $patient ??= PatientInformation::factory()->create();
    $queue = Queue::factory()->create(['patient_id' => $patient->patient_id, 'service' => $service, 'status' => 'Completed']);
    $vital = VitalSignFactory::new()->create(['patient_id' => $patient->patient_id, 'queue_id' => $queue->queue_id, 'blood_pressure' => '111/71', 'temperature' => 36.5]);
    if ($service === Queue::CONSULTATION_SERVICE) {
        return MedicalRecordFactory::new()->create(['patient_id' => $patient->patient_id, 'queue_id' => $queue->queue_id,
            'vital_signs_id' => $vital->vital_id, 'consultation_date' => $date, 'diagnosis' => 'Original diagnosis']);
    }
    $model = $service === 'Pre-Natal' ? PrenatalRecord::class : VaccineRecord::class;

    return $model::factory()->create(['patient_id' => $patient->patient_id, 'queue_id' => $queue->queue_id, 'visit_date' => $date,
        'form_data' => $service === 'Pre-Natal' ? ['aog' => '24 weeks', 'remarks' => 'Prenatal marker', 'pregnancies' => [['year_detected' => '2020', 'outcome' => 'Live birth']]]
            : ['immunizations' => [['antigen' => 'BCG', 'dose' => '1', 'date' => $date]], 'historical_lot' => 'LOT-0001']]);
}

/** @return array<string, SimpleXMLElement> */
function generatedMedicalExport(): array
{
    $file = app(MedicalRecordsExport::class)->generate();
    try {
        return medicalExportParts(stream_get_contents($file));
    } finally {
        fclose($file);
    }
}

it('downloads all historical services with exactly three formatted worksheets ignoring directory filters and pagination', function (string $role) {
    $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 8));
    $user = User::factory()->create(['role' => $role]);
    $family = Household::factory()->create(['family_number' => '0000123']);
    $patient = PatientInformation::factory()->create(['first_name' => '=HYPERLINK("https://example.test")', 'household_id' => $family->id, 'birthdate' => '2000-01-15']);
    $general = medicalExportVisit(Queue::CONSULTATION_SERVICE, $patient);
    medicalExportVisit(Queue::CONSULTATION_SERVICE, $patient, '2025-01-01');
    medicalExportVisit('Pre-Natal');
    medicalExportVisit('Vaccine');
    medicalExportVisit('Pre-Natal', $patient);
    medicalExportVisit('Vaccine', $patient);
    MedicalRecordFactory::new()->count(11)->create();
    $original = $general->fresh()->getAttributes();

    $component = Livewire::actingAs($user)->test(MedicalRecordsTable::class)
        ->set('service', 'Pre-Natal')->set('search', 'no-matching-patient')->set('fromDate', '2099-01-01')
        ->call('setPage', 2)->assertSee('Export Medical Records')->call('exportToExcel')->assertHasNoErrors()
        ->assertFileDownloaded('Alabang_Health_Center_Medical_Records_2026-12-08.xlsx', contentType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $parts = medicalExportParts(base64_decode($component->effects['download']['content'], true));
    expect(array_map(fn ($sheet): string => (string) $sheet['name'], iterator_to_array($parts['xl/workbook.xml']->sheets->sheet, false)))
        ->toBe(['General Check-up', 'Pre-Natal', 'Vaccine']);
    expect(medicalExportRows($parts['xl/worksheets/sheet1.xml']))->toHaveCount(13)
        ->and(medicalExportRows($parts['xl/worksheets/sheet2.xml']))->toHaveCount(2)
        ->and(medicalExportRows($parts['xl/worksheets/sheet3.xml']))->toHaveCount(2);
    $row = collect(medicalExportRows($parts['xl/worksheets/sheet1.xml']))->firstWhere('Record ID', (string) $general->getKey());
    expect($row['Family Number'])->toBe('0000123')->and($row['Patient Name'])->toStartWith('=HYPERLINK')
        ->and($row['Age at Encounter'])->toBe('26')->and($row['Blood Pressure (mmHg)'])->toBe('111/71')
        ->and($row['Temperature (C)'])->toBe('36.5')->and($row['Encounter Date'])->toBe('2026-10-10');
    foreach ([1, 2, 3] as $index) {
        $sheet = $parts['xl/worksheets/sheet'.$index.'.xml'];
        expect((string) $sheet->sheetViews->sheetView->pane['state'])->toBe('frozen')
            ->and((string) $sheet->sheetViews->sheetView->pane['topLeftCell'])->toBe('A2')
            ->and((string) $sheet->autoFilter['ref'])->toStartWith('A1:')
            ->and((string) $sheet->sheetData->row[0]->c[0]['s'])->toBe('1');
        foreach ($sheet->sheetData->row as $xmlRow) {
            foreach ($xmlRow->c as $cell) {
                expect(isset($cell->f))->toBeFalse();
            }
        }
    }
    $audit = AuditLog::where('action', 'EXPORT')->sole();
    expect($audit->user_id)->toBe($user->getKey())->and($audit->module)->toBe('Medical Records')
        ->and($audit->new_values)->toBe(['record_counts' => ['General Check-up' => 13, 'Pre-Natal' => 2, 'Vaccine' => 2]])
        ->and($general->fresh()->getAttributes())->toBe($original);
})->with(['Admin', 'Doctor']);

it('retains original values and approved corrections with correctly linked prescriptions vitals and vaccine doses', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $this->actingAs($doctor);
    $general = medicalExportVisit(Queue::CONSULTATION_SERVICE);
    $prenatal = medicalExportVisit('Pre-Natal');
    $vaccine = medicalExportVisit('Vaccine');
    VitalSignFactory::new()->create(['patient_id' => $general->patient_id, 'blood_pressure' => '199/99']);
    foreach ([$general, $prenatal, $vaccine] as $index => $record) {
        $foreignKey = ['medical_record_id', 'prenatal_record_id', 'vaccine_record_id'][$index];
        $prescription = Prescription::factory()->create(['medical_record_id' => null, $foreignKey => $record->getKey(), 'doctor_id' => $doctor->user_id]);
        PrescriptionMedication::factory()->create(['prescription_id' => $prescription->id, 'name' => 'Medicine '.$index]);
        MedicalRecordAddendum::create(['prescription_id' => $prescription->id, 'patient_id' => $record->patient_id, 'user_id' => $doctor->user_id,
            'addendum_type' => 'correction', 'corrected_field' => 'prescription', 'corrected_value' => 'Approved directions '.$index,
            'original_value' => 'Original directions', 'reason' => 'Correction', 'content' => 'Clarification', 'status' => 'approved', 'created_at' => now()]);
    }
    foreach ([['diagnosis', 'Approved diagnosis', 'approved'], ['diagnosis', 'Pending diagnosis', 'pending'], ['vital_signs.blood_pressure', '120/80', 'approved']] as [$field, $value, $status]) {
        MedicalRecordAddendum::create(['medical_record_id' => $general->getKey(), 'patient_id' => $general->patient_id, 'user_id' => $doctor->user_id,
            'addendum_type' => 'correction', 'corrected_field' => $field, 'corrected_value' => $value, 'original_value' => 'Original',
            'reason' => 'Correction', 'content' => 'Clinical clarification', 'status' => $status, 'created_at' => now()]);
    }
    foreach (['BCG', 'OPV'] as $name) {
        ImmunizationDose::factory()->create(['patient_id' => $vaccine->patient_id, 'vaccine_record_id' => $vaccine->getKey(), 'vaccine_name' => $name, 'administered_at' => '2026-10-10']);
    }
    ImmunizationDose::factory()->create(['patient_id' => PatientInformation::factory(), 'vaccine_record_id' => $vaccine->getKey(), 'vaccine_name' => 'Unrelated secret']);
    $parts = generatedMedicalExport();
    $generalRow = medicalExportRows($parts['xl/worksheets/sheet1.xml'])[0];
    expect($generalRow['Diagnosis'])->toBe('Approved diagnosis')->and($generalRow['Original Diagnosis'])->toBe('Original diagnosis')
        ->and($generalRow['Blood Pressure (mmHg)'])->toBe('120/80')->and($generalRow['Original Blood Pressure (mmHg)'])->toBe('111/71')
        ->and($generalRow['Clinical Addendums and Corrections (JSON)'])->toContain('Pending diagnosis', 'approved', 'pending')
        ->and($generalRow['Effective Digital Prescription'])->toBe('Approved directions 0')
        ->and($generalRow['Original Digital Prescription'])->toContain('Medicine 0')->not->toContain('Medicine 1', '199/99');
    $prenatalRow = medicalExportRows($parts['xl/worksheets/sheet2.xml'])[0];
    expect($prenatalRow['Pregnancy and examination: AOG'])->toBe('24 weeks')
        ->and($prenatalRow['Previous pregnancies (JSON)'])->toContain('2020', 'Live birth')
        ->and($prenatalRow['Effective Digital Prescription'])->toBe('Approved directions 1');
    $vaccineRows = medicalExportRows($parts['xl/worksheets/sheet3.xml']);
    expect($vaccineRows)->toHaveCount(1)->and($vaccineRows[0]['Associated Immunization Doses (JSON)'])->toContain('BCG', 'OPV')->not->toContain('Unrelated secret')
        ->and($vaccineRows[0]['Original Complete Form (JSON)'])->toContain('LOT-0001')
        ->and($vaccineRows[0]['Effective Digital Prescription'])->toBe('Approved directions 2');
});

it('excludes mismatched and unfinished encounters and never substitutes unrelated vital signs', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $general = medicalExportVisit(Queue::CONSULTATION_SERVICE);
    $other = medicalExportVisit(Queue::CONSULTATION_SERVICE);
    $general->update(['vital_signs_id' => $other->vital_signs_id]);
    medicalExportVisit('Pre-Natal')->queue->update(['status' => 'In Consultation']);
    medicalExportVisit('Vaccine')->queue->update(['patient_id' => PatientInformation::factory()->create()->patient_id]);
    $parts = generatedMedicalExport();
    $row = collect(medicalExportRows($parts['xl/worksheets/sheet1.xml']))->firstWhere('Record ID', (string) $general->getKey());
    expect($row['Blood Pressure (mmHg)'])->toBe('')->and($row['Vital Signs ID'])->toBe('')
        ->and(medicalExportRows($parts['xl/worksheets/sheet2.xml']))->toBe([])
        ->and(medicalExportRows($parts['xl/worksheets/sheet3.xml']))->toBe([]);
});

it('handles no records and generation failures without downloading or exposing private details', function () {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $page = Livewire::actingAs($doctor)->test(MedicalRecordsTable::class)
        ->call('exportToExcel')->assertHasErrors('export')->assertNoFileDownloaded()->assertSee('There are no completed medical records to export.');
    expect(AuditLog::where('action', 'EXPORT')->count())->toBe(0);
    $this->mock(MedicalRecordsExport::class)->shouldReceive('generate')->once()->andThrow(new RuntimeException('Private database detail'));
    $page->call('exportToExcel')->assertHasErrors('export')->assertNoFileDownloaded()
        ->assertSee('The medical records export could not be generated')->assertDontSee('Private database detail');
});

it('rejects direct export requests when authorization is absent or revoked', function (string $role, bool $active) {
    $doctor = User::factory()->create(['role' => 'Doctor']);
    $page = Livewire::actingAs($doctor)->test(MedicalRecordsTable::class);
    $doctor->forceFill(['role' => $role, 'is_active' => $active])->saveQuietly();
    $page->call('exportToExcel')->assertForbidden()->assertNoFileDownloaded();
    expect(fn () => app(MedicalRecordsExport::class)->generate())->toThrow(AuthorizationException::class);
})->with([['Local Health Unit Staff', true], ['Doctor', false], ['Admin', false]]);

it('requires authentication at the service boundary', function () {
    expect(fn () => app(MedicalRecordsExport::class)->generate())->toThrow(AuthorizationException::class);
});

it('exports multiple chunks without per record queries or lost long clinical content', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $patient = PatientInformation::factory()->create();
    $vital = VitalSignFactory::new()->create(['patient_id' => $patient->patient_id]);
    foreach (range(1, 3) as $batch) {
        MedicalRecord::insert(array_map(fn (int $number): array => [
            'patient_id' => $patient->patient_id, 'vital_signs_id' => $vital->vital_id, 'consultation_date' => '2026-10-10',
            'diagnosis' => 'Historical '.$batch.'-'.$number, 'created_at' => now(), 'handled_by' => auth()->id(),
        ], range(1, 100)));
    }
    $long = str_repeat('Long clinical narrative. ', 3000).'END OF ORIGINAL';
    MedicalRecord::query()->first()->update(['consultation_notes' => $long]);
    DB::enableQueryLog();
    $file = app(MedicalRecordsExport::class)->generate();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    try {
        $parts = medicalExportParts(stream_get_contents($file));
        $rows = medicalExportRows($parts['xl/worksheets/sheet1.xml']);
        expect($rows)->toHaveCount(300)->and(count($queries))->toBeLessThan(50);
        $reconstructed = implode('', array_values(array_filter($rows[0], fn (string $key): bool => str_starts_with($key, 'Original General Check-up Notes'), ARRAY_FILTER_USE_KEY)));
        expect($reconstructed)->toBe($long);
    } finally {
        fclose($file);
    }
});

it('opens the medical workbook in Microsoft Excel with literal identifiers formatted measurements and all three sheets', function () {
    $this->actingAs(User::factory()->create(['role' => 'Doctor']));
    $family = Household::factory()->create(['family_number' => '0000123']);
    $patient = PatientInformation::factory()->create(['household_id' => $family->id]);
    medicalExportVisit(Queue::CONSULTATION_SERVICE, $patient);
    $file = app(MedicalRecordsExport::class)->generate();
    $path = stream_get_meta_data($file)['uri'].'.xlsx';
    file_put_contents($path, stream_get_contents($file));
    $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$excel = New-Object -ComObject Excel.Application
$excel.Visible = $false
$excel.DisplayAlerts = $false
$excel.AutomationSecurity = 3
$book = $null
try {
    $book = $excel.Workbooks.Open('WORKBOOK_PATH', 0, $true)
    $sheet = $book.Worksheets.Item('General Check-up')
    [ordered]@{
        sheets = @($book.Worksheets.Item(1).Name, $book.Worksheets.Item(2).Name, $book.Worksheets.Item(3).Name)
        rows = $sheet.UsedRange.Rows.Count
        familyNumber = $sheet.Cells.Item(2, 2).Text
        boldHeader = $sheet.Cells.Item(1, 1).Font.Bold
        frozen = $excel.ActiveWindow.FreezePanes
        filters = $sheet.AutoFilterMode
        temperature = $sheet.Cells.Item(2, 17).Value2
        numberFormat = $sheet.Cells.Item(2, 17).NumberFormat
    } | ConvertTo-Json -Compress
} finally {
    if ($null -ne $book) { $book.Close($false) }
    $excel.Quit()
    [void][System.Runtime.InteropServices.Marshal]::FinalReleaseComObject($excel)
}
POWERSHELL;
    try {
        $process = new Process(['powershell', '-NoProfile', '-NonInteractive', '-Command', str_replace('WORKBOOK_PATH', str_replace("'", "''", $path), $script)]);
        $process->setTimeout(60)->mustRun();
        expect(json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'sheets' => ['General Check-up', 'Pre-Natal', 'Vaccine'], 'rows' => 2, 'familyNumber' => '0000123',
            'boldHeader' => true, 'frozen' => true, 'filters' => true, 'temperature' => 36.5, 'numberFormat' => '0.00',
        ]);
    } finally {
        fclose($file);
        unlink($path);
    }
})->skip(PHP_OS_FAMILY !== 'Windows' || getenv('AHC_VALIDATE_EXCEL') !== '1', 'Opt in with AHC_VALIDATE_EXCEL=1 on Windows with Excel installed.');

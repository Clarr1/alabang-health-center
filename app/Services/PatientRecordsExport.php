<?php

namespace App\Services;

use App\Models\ImmunizationDose;
use App\Models\PatientCondition;
use App\Models\PatientInformation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use XMLWriter;
use ZipArchive;

class PatientRecordsExport
{
    private const XMLNS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /** @param Builder<PatientInformation> $query @return resource */
    public function generate(Builder $query): mixed
    {
        Gate::authorize('patient-records-view');
        $files = [];
        $archive = new ZipArchive;
        $output = $this->temporaryFile();
        $archivePath = tempnam(sys_get_temp_dir(), 'ahc-export-');
        if ($archivePath === false) {
            fclose($output);
            throw new RuntimeException('Unable to create private workbook.');
        }

        try {
            if ($archive->open($archivePath, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to create workbook.');
            }

            $fields = $this->patientFields();
            $ids = (clone $query)->reorder()->select('patient_information.patient_id');
            $sheets = [
                ['Patients', $fields, (clone $query)->with(['household', 'registrationProfile'])->lazy(250)],
                ['Conditions', ['patient_id' => 'Patient ID', 'name' => 'Condition', 'status' => 'Status', 'notes' => 'Notes', 'ended_at' => 'Ended at'],
                    PatientCondition::query()->whereIn('patient_id', clone $ids)->orderBy('id')->lazy(250)],
                ['Immunization Doses', ['patient_id' => 'Patient ID', 'vaccine_name' => 'Vaccine', 'schedule' => 'Schedule', 'dose' => 'Dose', 'status' => 'Status', 'administered_at' => 'Date administered', 'administered_by' => 'Administered by', 'remarks' => 'Remarks'],
                    ImmunizationDose::query()->whereIn('patient_id', clone $ids)->orderBy('id')->lazy(250)],
            ];
            $patientCount = 0;
            foreach ($sheets as $index => [$name, $columns, $rows]) {
                $file = $this->temporaryFile();
                $files[] = $file;
                $count = $this->writeSheet(stream_get_meta_data($file)['uri'], $columns, $rows);
                if ($index === 0) {
                    $patientCount = $count;
                }
                if (! $archive->addFile(stream_get_meta_data($file)['uri'], 'xl/worksheets/sheet'.($index + 1).'.xml')) {
                    throw new RuntimeException('Unable to add worksheet.');
                }
            }

            $archive->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.implode('', array_map(fn (int $id): string => '<Override PartName="/xl/worksheets/sheet'.$id.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>', [1, 2, 3])).'</Types>');
            $archive->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $workbook = new XMLWriter;
            $workbook->openMemory();
            $workbook->startDocument('1.0', 'UTF-8');
            $workbook->startElementNS(null, 'workbook', self::XMLNS);
            $workbook->writeAttribute('xmlns:r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $workbook->startElement('sheets');
            foreach ($sheets as $index => [$name]) {
                $workbook->startElement('sheet');
                $workbook->writeAttribute('name', $name);
                $workbook->writeAttribute('sheetId', (string) ($index + 1));
                $workbook->writeAttribute('r:id', 'rId'.($index + 1));
                $workbook->endElement();
            }
            $workbook->endElement();
            $workbook->endElement();
            $archive->addFromString('xl/workbook.xml', $workbook->outputMemory());
            $archive->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.implode('', array_map(fn (int $id): string => '<Relationship Id="rId'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$id.'.xml"/>', [1, 2, 3])).'<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
            $archive->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="'.self::XMLNS.'"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="49" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
            if (! $archive->close()) {
                throw new RuntimeException('Unable to finish workbook.');
            }
            $source = fopen($archivePath, 'rb');
            if ($source === false) {
                throw new RuntimeException('Unable to read workbook.');
            }
            try {
                if (stream_copy_to_stream($source, $output) === false) {
                    throw new RuntimeException('Unable to read workbook.');
                }
            } finally {
                fclose($source);
            }
            app(AuditLogger::class)->recordPatientExport($patientCount);
            rewind($output);

            return $output;
        } catch (\Throwable $exception) {
            try {
                $archive->close();
            } catch (\Throwable) {
            }
            fclose($output);
            throw $exception;
        } finally {
            unlink($archivePath);
            foreach ($files as $file) {
                fclose($file);
            }
        }
    }

    /** @return array<string, string> */
    private function patientFields(): array
    {
        $fields = [
            'patient_id' => 'Patient ID', 'household.family_number' => 'Family Number',
            'first_name' => 'First Name', 'middle_name' => 'Middle Name', 'last_name' => 'Last Name',
            'sex' => 'Sex', 'birthdate' => 'Date of Birth', 'age' => 'Current Age',
            'contact_number' => 'Contact Number', 'address' => 'Complete Address',
            'surveillance_residence' => 'Surveillance Residence', 'registration_date' => 'Registration Date',
            'status' => 'Record Status', 'household_relationship' => 'Household Relationship',
            'patient_category' => 'Registered Patient Category', 'current_category' => 'Current Patient Category',
            'category_override_reason' => 'Category Override Reason', 'sms_consent' => 'SMS Consent',
            'emergency_contact' => 'Emergency Contact Details', 'emergency_contact_first_name' => 'Emergency Contact First Name',
            'emergency_contact_middle_initial' => 'Emergency Contact Middle Initial', 'emergency_contact_last_name' => 'Emergency Contact Last Name',
        ];
        foreach (PatientRegistrationSchema::householdFields() as $key => $field) {
            $fields['household.'.$key] = 'Household: '.$field['label'];
        }
        foreach (PatientRegistrationSchema::sections() as $section => $columns) {
            if (PatientRegistrationSchema::sensitive($section) && Gate::denies('patient-sensitive')) {
                continue;
            }
            foreach ($columns as $key => $field) {
                $fields['registrationProfile.'.$key] = $section.': '.$field['label'];
            }
        }

        return $fields;
    }

    /** @param array<string, string> $columns @param iterable<int, \Illuminate\Database\Eloquent\Model> $rows */
    private function writeSheet(string $path, array $columns, iterable $rows): int
    {
        $xml = new XMLWriter;
        if (! $xml->openUri($path)) {
            throw new RuntimeException('Unable to write worksheet.');
        }
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, 'worksheet', self::XMLNS);
        $xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
        $xml->startElement('cols');
        foreach (array_values($columns) as $index => $label) {
            $xml->startElement('col');
            $xml->writeAttribute('min', (string) ($index + 1));
            $xml->writeAttribute('max', (string) ($index + 1));
            $xml->writeAttribute('width', (string) min(48, max(18, mb_strlen($label) + 2)));
            $xml->writeAttribute('customWidth', '1');
            $xml->endElement();
        }
        $xml->endElement();
        $xml->startElement('sheetData');
        $this->writeRow($xml, 1, array_values($columns), true);
        $number = 1;
        foreach ($rows as $row) {
            if (++$number > 1048576) {
                throw new RuntimeException('Worksheet row limit exceeded.');
            }
            $values = [];
            foreach ($columns as $key => $label) {
                $values[] = data_get($row, $key);
            }
            $this->writeRow($xml, $number, $values);
            $xml->flush();
        }
        $xml->endElement();
        $xml->startElement('autoFilter');
        $xml->writeAttribute('ref', 'A1:'.$this->columnName(count($columns)).$number);
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();
        $xml->flush();

        return $number - 1;
    }

    /** @param array<int, mixed> $values */
    private function writeRow(XMLWriter $xml, int $number, array $values, bool $header = false): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $number);
        foreach ($values as $index => $value) {
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            } elseif (is_bool($value)) {
                $value = $value ? 'Yes' : 'No';
            }
            $xml->startElement('c');
            $xml->writeAttribute('r', $this->columnName($index + 1).$number);
            $xml->writeAttribute('t', 'inlineStr');
            $xml->writeAttribute('s', $header ? '1' : '0');
            $xml->startElement('is');
            $xml->startElement('t');
            $xml->writeAttribute('xml:space', 'preserve');
            $xml->text(mb_substr(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value) ?? '', 0, 32767));
            $xml->endElement();
            $xml->endElement();
            $xml->endElement();
        }
        $xml->endElement();
    }

    private function columnName(int $number): string
    {
        $name = '';
        while ($number > 0) {
            $number--;
            $name = chr(65 + $number % 26).$name;
            $number = intdiv($number, 26);
        }

        return $name;
    }

    /** @return resource */
    private function temporaryFile(): mixed
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Unable to create private temporary file.');
        }

        return $file;
    }
}

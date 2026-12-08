<?php

namespace App\Services;

use RuntimeException;
use XMLWriter;
use ZipArchive;

class ExcelWorkbook
{
    private const XMLNS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /** @param array<int, array{0: string, 1: array<string, string>, 2: iterable, 3?: array<int, string>}> $sheets
     * @return array{file: resource, counts: array<string, int>}
     */
    public function generate(array $sheets): array
    {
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

            $counts = [];
            foreach ($sheets as $index => [$name, $columns, $rows]) {
                $file = $this->temporaryFile();
                $files[] = $file;
                $counts[$name] = $this->writeSheet(stream_get_meta_data($file)['uri'], $columns, $rows, $sheets[$index][3] ?? []);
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
            $archive->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="'.self::XMLNS.'"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="49" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"><alignment vertical="top" wrapText="1"/></xf><xf numFmtId="2" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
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
            rewind($output);

            return ['file' => $output, 'counts' => $counts];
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

    /** @param array<string, string> $columns
     * @param  iterable<int, mixed>  $rows
     * @param  array<int, string>  $numericColumns
     */
    private function writeSheet(string $path, array $columns, iterable $rows, array $numericColumns = []): int
    {
        $spool = $this->temporaryFile();
        try {
            $parts = array_fill_keys(array_keys($columns), 1);
            $count = 0;
            foreach ($rows as $row) {
                if (++$count > 1048575) {
                    throw new RuntimeException('Worksheet row limit exceeded.');
                }
                $values = [];
                foreach ($columns as $key => $label) {
                    $value = data_get($row, $key);
                    if ($value instanceof \DateTimeInterface) {
                        $value = $value->format('Y-m-d');
                    } elseif (is_bool($value)) {
                        $value = $value ? 'Yes' : 'No';
                    }
                    $values[$key] = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value) ?? '';
                    $parts[$key] = max($parts[$key], (int) ceil(mb_strlen($values[$key]) / 32767));
                }
                $line = json_encode($values, JSON_THROW_ON_ERROR)."\n";
                if (fwrite($spool, $line) !== strlen($line)) {
                    throw new RuntimeException('Unable to buffer worksheet.');
                }
            }
            $headers = [];
            $numericIndexes = [];
            foreach ($columns as $key => $label) {
                for ($part = 0; $part < $parts[$key]; $part++) {
                    if ($part === 0 && in_array($key, $numericColumns, true)) {
                        $numericIndexes[] = count($headers);
                    }
                    $headers[] = $label.($part === 0 ? '' : ' (continued '.($part + 1).')');
                }
            }
            if (count($headers) > 16384) {
                throw new RuntimeException('Worksheet column limit exceeded.');
            }
            $xml = new XMLWriter;
            if (! $xml->openUri($path)) {
                throw new RuntimeException('Unable to write worksheet.');
            }
            $xml->startDocument('1.0', 'UTF-8');
            $xml->startElementNS(null, 'worksheet', self::XMLNS);
            $xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
            $xml->startElement('cols');
            foreach ($headers as $index => $label) {
                $xml->startElement('col');
                $xml->writeAttribute('min', (string) ($index + 1));
                $xml->writeAttribute('max', (string) ($index + 1));
                $xml->writeAttribute('width', (string) min(48, max(18, mb_strlen($label) + 2)));
                $xml->writeAttribute('customWidth', '1');
                $xml->endElement();
            }
            $xml->endElement();
            $xml->startElement('sheetData');
            $this->writeRow($xml, 1, $headers, true);
            rewind($spool);
            $number = 1;
            while (($line = fgets($spool)) !== false) {
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $values = [];
                foreach ($columns as $key => $label) {
                    for ($part = 0; $part < $parts[$key]; $part++) {
                        $values[] = mb_substr($row[$key], $part * 32767, 32767);
                    }
                }
                $this->writeRow($xml, ++$number, $values, numericColumns: $numericIndexes);
                if ($xml->flush() === false) {
                    throw new RuntimeException('Unable to finish worksheet row.');
                }
            }
            if ($number - 1 !== $count) {
                throw new RuntimeException('Unable to read complete worksheet.');
            }
            $xml->endElement();
            $xml->startElement('autoFilter');
            $xml->writeAttribute('ref', 'A1:'.$this->columnName(count($headers)).$number);
            $xml->endElement();
            $xml->endElement();
            $xml->endDocument();
            if ($xml->flush() === false) {
                throw new RuntimeException('Unable to finish worksheet.');
            }

            return $count;
        } finally {
            fclose($spool);
        }
    }

    /** @param array<int, mixed> $values */
    private function writeRow(XMLWriter $xml, int $number, array $values, bool $header = false, array $numericColumns = []): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $number);
        if ($header) {
            $xml->writeAttribute('ht', '42');
            $xml->writeAttribute('customHeight', '1');
        }
        foreach ($values as $index => $value) {
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            } elseif (is_bool($value)) {
                $value = $value ? 'Yes' : 'No';
            }
            $xml->startElement('c');
            $xml->writeAttribute('r', $this->columnName($index + 1).$number);
            if (! $header && in_array($index, $numericColumns, true) && is_numeric($value)) {
                $xml->writeAttribute('s', '2');
                $xml->writeElement('v', (string) $value);
                $xml->endElement();

                continue;
            }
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

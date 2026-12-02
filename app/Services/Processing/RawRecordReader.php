<?php

namespace App\Services\Processing;

use Generator;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use RuntimeException;

class RawRecordReader
{
    public const STRICT_CSV_VERSION = '1.1.0';

    /**
     * @param  resource  $stream
     * @param  array<string, int>  $limits
     * @return Generator<int, array{values: list<string>, record: int, offset: int, line: int}>
     */
    public function strictCsv(mixed $stream, array $limits, callable $checkpoint, string $delimiter = ',', string $encoding = 'UTF-8'): Generator
    {
        if (! in_array($delimiter, [',', ';', "\t", '|'], true) || ! in_array($encoding, ['UTF-8', 'UTF-16LE', 'UTF-16BE', 'Windows-1252', 'ISO-8859-1'], true)) {
            throw new RuntimeException('dialect: Select a supported explicit CSV delimiter and encoding.');
        }
        $prefix = fread($stream, 4);
        rewind($stream);
        foreach (["\x00\x00\xFE\xFF" => 'UTF-32BE', "\xFF\xFE\x00\x00" => 'UTF-32LE', "\xEF\xBB\xBF" => 'UTF-8', "\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'] as $bom => $bomEncoding) {
            if (str_starts_with($prefix, $bom)) {
                if ($encoding !== $bomEncoding) {
                    throw new RuntimeException("bom: The {$bomEncoding} BOM conflicts with declared {$encoding}. Select the matching encoding in a new revision.");
                }
                fseek($stream, strlen($bom));
                break;
            }
        }
        $record = 1;
        $offset = ftell($stream);
        $recordBytes = 0;
        $line = 1;
        $recordLine = 1;
        $previousCr = false;
        $sinceCheckpoint = 0;
        $cell = '';
        $values = [];
        $state = 'start';
        $skipLf = false;
        if ($limits['records'] < 1) {
            $this->assertCsvEnd($stream, $encoding, false);

            return;
        }
        try {
            foreach ($this->csvCharacters($stream, $encoding) as $character) {
                $position = ftell($stream);
                if ($character === "\r" || ($character === "\n" && ! $previousCr)) {
                    $line++;
                }
                $previousCr = $character === "\r";
                if ($skipLf) {
                    $skipLf = false;
                    if ($character === "\n") {
                        $offset = $position;
                        $recordLine = $line;

                        continue;
                    }
                }
                $recordBytes += strlen($character);
                $sinceCheckpoint += strlen($character);
                if ($recordBytes === strlen($character) || $sinceCheckpoint >= 4096) {
                    $checkpoint();
                    $sinceCheckpoint = 0;
                }
                if ($recordBytes > $limits['record_bytes']) {
                    throw new RuntimeException("record_limit: CSV record {$record} exceeds the logical-record byte limit.");
                }
                if ($state === 'quoted') {
                    if ($character === '"') {
                        $state = 'closed';
                    } else {
                        $cell .= $character;
                    }
                } elseif ($state === 'closed' && $character === '"') {
                    $cell .= '"';
                    $state = 'quoted';
                } elseif ($character === $delimiter || $character === "\r" || $character === "\n") {
                    if (! mb_check_encoding($cell, 'UTF-8')) {
                        throw new RuntimeException("encoding: CSV record {$record} contains invalid UTF-8.");
                    }
                    $values[] = $cell;
                    if (count($values) > $limits['columns']) {
                        throw new RuntimeException("column_limit: CSV record {$record} exceeds the source-column limit.");
                    }
                    $cell = '';
                    $state = 'start';
                    if ($character !== $delimiter) {
                        yield ['values' => $values, 'record' => $record++, 'offset' => $offset, 'line' => $recordLine];
                        $offset = $position;
                        $recordLine = $line;
                        $recordBytes = 0;
                        $values = [];
                        $skipLf = $character === "\r";
                        if ($record > $limits['records']) {
                            $this->assertCsvEnd($stream, $encoding, $skipLf);
                            break;
                        }
                    }
                } elseif ($state === 'closed' || ($character === '"' && $state !== 'start')) {
                    throw new RuntimeException("quoting: CSV record {$record} has malformed quoting.");
                } elseif ($character === '"') {
                    $state = 'quoted';
                } else {
                    $cell .= $character;
                    $state = 'unquoted';
                }
                if (strlen($cell) > $limits['cell_bytes']) {
                    throw new RuntimeException("cell_limit: CSV record {$record} exceeds the decoded cell byte limit.");
                }
            }
            if (! feof($stream)) {
                throw new RuntimeException('read_failed: The original could not be read completely.');
            }
            if ($state === 'quoted') {
                throw new RuntimeException("quoting: CSV record {$record} has an unterminated quoted field.");
            }
            if ($recordBytes > 0) {
                if (! mb_check_encoding($cell, 'UTF-8')) {
                    throw new RuntimeException("encoding: CSV record {$record} contains invalid UTF-8.");
                }
                $values[] = $cell;
                if (count($values) > $limits['columns']) {
                    throw new RuntimeException("column_limit: CSV record {$record} exceeds the source-column limit.");
                }
                yield ['values' => $values, 'record' => $record, 'offset' => $offset, 'line' => $recordLine];
            }
        } catch (RuntimeException $exception) {
            throw new RawRecordException($exception, ['record' => $record, 'line' => $recordLine, 'offset' => $offset]);
        }
    }

    /** @param resource $stream */
    private function assertCsvEnd(mixed $stream, string $encoding, bool $skipLf): void
    {
        $unitSize = in_array($encoding, ['UTF-16LE', 'UTF-16BE'], true) ? 2 : 1;
        $bytes = fread($stream, $unitSize);
        if ($skipLf && $bytes === mb_convert_encoding("\n", $encoding, 'UTF-8')) {
            $bytes = fread($stream, $unitSize);
        }
        if ($bytes === false || ($bytes === '' && ! feof($stream))) {
            throw new RuntimeException('read_failed: The original could not be read completely.');
        }
        if ($bytes !== '') {
            throw new RuntimeException('record_limit: The source exceeds the scanned-record limit. Reduce the input or request a higher supported limit.');
        }
    }

    /** @param resource $stream @return Generator<int, string> */
    private function csvCharacters(mixed $stream, string $encoding): Generator
    {
        $utf16 = in_array($encoding, ['UTF-16LE', 'UTF-16BE'], true);
        while (! feof($stream)) {
            $bytes = fread($stream, $utf16 ? 2 : 1);
            if ($bytes === false || ($bytes === '' && ! feof($stream))) {
                throw new RuntimeException('read_failed: The original could not be read completely.');
            }
            if ($bytes === '') {
                break;
            }
            if ($utf16 && strlen($bytes) === 2) {
                $unit = $encoding === 'UTF-16LE' ? ord($bytes[0]) + ord($bytes[1]) * 256 : ord($bytes[0]) * 256 + ord($bytes[1]);
                if ($unit >= 0xD800 && $unit <= 0xDBFF) {
                    $bytes .= fread($stream, 2);
                }
            }
            if ($encoding !== 'UTF-8' && (! mb_check_encoding($bytes, $encoding)
                || ($encoding === 'Windows-1252' && in_array(ord($bytes), [0x81, 0x8D, 0x8F, 0x90, 0x9D], true)))) {
                throw new RuntimeException("encoding: Invalid {$encoding} at original byte ".(ftell($stream) - strlen($bytes)).'. Correct the source or declared encoding; no fallback is applied.');
            }
            yield $encoding === 'UTF-8' ? $bytes : mb_convert_encoding($bytes, 'UTF-8', $encoding);
        }
    }

    /** @return Generator<int, array{values: array<int, string|null>, record: int, offset: int}> */
    public function csv(string $payload, string $escape = ''): Generator
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Unable to read CSV.');
        }
        try {
            if (fwrite($stream, $payload) !== strlen($payload)) {
                throw new RuntimeException('Unable to read CSV.');
            }
            rewind($stream);
            $record = 0;
            while (true) {
                $offset = ftell($stream);
                $values = fgetcsv($stream, escape: $escape);
                if ($values === false) {
                    break;
                }
                yield ['values' => $values, 'record' => ++$record, 'offset' => $offset];
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * Decode using the historical PHP JSON representation. Exact numeric-token
     * conversion belongs to the separately versioned tabular preparation path.
     */
    public function json(string $payload): mixed
    {
        return json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    public function sheetNames(string $payload, string $format): array
    {
        $path = tempnam(sys_get_temp_dir(), 'processing-sheets-');
        if ($path === false) {
            throw new RuntimeException('Unable to prepare spreadsheet.');
        }

        $reader = null;
        try {
            if (file_put_contents($path, $payload) !== strlen($payload)) {
                throw new RuntimeException('Unable to prepare spreadsheet.');
            }
            if ($format === 'XLS') {
                return array_column((new Xls)->listWorksheetInfo($path), 'worksheetName');
            }
            if ($format !== 'XLSX') {
                throw new InvalidArgumentException('Select a spreadsheet.');
            }

            $reader = new Reader(new Options);
            $reader->open($path);
            $names = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                $names[] = $sheet->getName();
            }

            return $names;
        } finally {
            $reader?->close();
            @unlink($path);
        }
    }

    /**
     * Read positional cells, including blank rows and unmodified formula text.
     * Cached formula results are exposed separately for legacy callers.
     *
     * @return Generator<int, array{values: array<int, mixed>, formula_results: array<int, mixed>, empty: bool, sheet: string, row: int}>
     */
    public function xlsx(string $payload, ?string $sheetName = null): Generator
    {
        $path = tempnam(sys_get_temp_dir(), 'processing-');
        if ($path === false) {
            throw new RuntimeException('Unable to prepare spreadsheet.');
        }
        $options = new Options;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new Reader($options);
        try {
            if (file_put_contents($path, $payload) !== strlen($payload)) {
                throw new RuntimeException('Unable to prepare spreadsheet.');
            }
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                if ($sheetName !== null && $sheet->getName() !== $sheetName) {
                    continue;
                }
                foreach ($sheet->getRowIterator() as $number => $row) {
                    $results = [];
                    foreach ($row->getCells() as $position => $cell) {
                        if ($cell instanceof FormulaCell) {
                            $results[$position] = $cell->getComputedValue();
                        }
                    }
                    yield ['values' => $row->toArray(), 'formula_results' => $results,
                        'empty' => $row->isEmpty(), 'sheet' => $sheet->getName(), 'row' => $number];
                }

                return;
            }
            throw new InvalidArgumentException('The selected spreadsheet sheet does not exist.');
        } finally {
            $reader->close();
            @unlink($path);
        }
    }

    /**
     * Read legacy binary Excel cells without evaluating workbook formulas.
     *
     * @return Generator<int, array{values: array<int, mixed>, formula_results: array<int, mixed>, empty: bool, sheet: string, row: int}>
     */
    public function xls(string $payload, ?string $sheetName = null, ?int $maxRows = null, bool $rejectExcessRows = true): Generator
    {
        $path = tempnam(sys_get_temp_dir(), 'processing-xls-');
        if ($path === false) {
            throw new RuntimeException('Unable to prepare legacy spreadsheet.');
        }

        $spreadsheet = null;
        try {
            if (file_put_contents($path, $payload) !== strlen($payload)) {
                throw new RuntimeException('Unable to prepare legacy spreadsheet.');
            }
            $maxRows ??= (int) config('tabular.limits.records');
            $reader = new Xls;
            $sheets = $reader->listWorksheetInfo($path);
            $selected = collect($sheets)->first(fn (array $sheet): bool => $sheetName === null || $sheet['worksheetName'] === $sheetName);
            if ($selected === null) {
                throw new InvalidArgumentException('The selected spreadsheet sheet does not exist.');
            }
            if ($rejectExcessRows && $selected['totalRows'] > $maxRows) {
                throw new RuntimeException('The spreadsheet exceeds the supported row limit.');
            }
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly($selected['worksheetName']);
            $reader->setReadFilter(new class($maxRows) implements IReadFilter
            {
                public function __construct(private readonly int $maxRows) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= $this->maxRows;
                }
            });
            $spreadsheet = $reader->load($path);
            $sheet = $spreadsheet->getSheet(0);
            $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            foreach ($sheet->getRowIterator(1, min($maxRows, $sheet->getHighestDataRow())) as $row) {
                $values = [];
                $formulaResults = [];
                for ($column = 1; $column <= $lastColumn; $column++) {
                    $address = Coordinate::stringFromColumnIndex($column).$row->getRowIndex();
                    $cell = $sheet->cellExists($address) ? $sheet->getCell($address) : null;
                    $values[] = $cell?->getValue();
                    if ($cell?->getDataType() === DataType::TYPE_FORMULA) {
                        $formulaResults[$column - 1] = null;
                    }
                }
                yield ['values' => $values, 'formula_results' => $formulaResults,
                    'empty' => ! array_filter($values, fn (mixed $value): bool => $value !== null && $value !== ''),
                    'sheet' => $sheet->getTitle(), 'row' => $row->getRowIndex()];
            }
        } finally {
            $spreadsheet?->disconnectWorksheets();
            @unlink($path);
        }
    }
}

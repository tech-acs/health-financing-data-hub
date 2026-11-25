<?php

namespace App\Services\Processing;

use Generator;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

class RawRecordReader
{
    public const STRICT_CSV_VERSION = '1.0.0';

    /**
     * @param  resource  $stream
     * @param  array<string, int>  $limits
     * @return Generator<int, array{values: list<string>, record: int, offset: int}>
     */
    public function strictCsv(mixed $stream, array $limits, callable $checkpoint): Generator
    {
        $record = 1;
        $offset = ftell($stream);
        $recordBytes = 0;
        $cell = '';
        $values = [];
        $state = 'start';
        $skipLf = false;
        while (($character = fgetc($stream)) !== false) {
            if ($skipLf) {
                $skipLf = false;
                if ($character === "\n") {
                    $offset++;

                    continue;
                }
            }
            $recordBytes++;
            if ($recordBytes === 1 || $recordBytes % 4096 === 0) {
                $checkpoint();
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
            } elseif ($character === ',' || $character === "\r" || $character === "\n") {
                if (! mb_check_encoding($cell, 'UTF-8')) {
                    throw new RuntimeException("encoding: CSV record {$record} contains invalid UTF-8.");
                }
                $values[] = $cell;
                if (count($values) > $limits['columns']) {
                    throw new RuntimeException("column_limit: CSV record {$record} exceeds the source-column limit.");
                }
                $cell = '';
                $state = 'start';
                if ($character !== ',') {
                    yield ['values' => $values, 'record' => $record++, 'offset' => $offset];
                    $offset += $recordBytes;
                    $recordBytes = 0;
                    $values = [];
                    $skipLf = $character === "\r";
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
            yield ['values' => $values, 'record' => $record, 'offset' => $offset];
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
}

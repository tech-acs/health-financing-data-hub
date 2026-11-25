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

<?php

namespace App\Services;

use App\Enums\GeographyImportStatus;
use App\Enums\GeographyLevel;
use App\Models\Geography;
use App\Models\GeographyImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\SimpleExcel\SimpleExcelReader;
use Throwable;

class GeographyImportService
{
    private const MAX_RECORDED_ERRORS = 100;

    /** @return list<string> */
    public function headers(string $path, string $extension): array
    {
        $headers = SimpleExcelReader::create($path, $this->readerType($extension))
            ->trimHeaderRow()
            ->getHeaders();

        if (! is_array($headers) || $headers === []) {
            throw ValidationException::withMessages(['importFile' => 'The spreadsheet must contain a header row.']);
        }

        $headers = array_map(static fn (mixed $header): string => trim((string) $header), $headers);
        if (in_array('', $headers, true)) {
            throw ValidationException::withMessages(['importFile' => 'Every spreadsheet column must have a header.']);
        }
        if (count(array_unique($headers)) !== count($headers)) {
            throw ValidationException::withMessages(['importFile' => 'Spreadsheet column headers must be unique.']);
        }

        return array_values($headers);
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, array{code: string, name: string}>
     */
    public function suggestedMapping(array $headers): array
    {
        $normalizedHeaders = collect($headers)->mapWithKeys(fn (string $header): array => [$this->normalizeHeader($header) => $header]);

        return collect($this->importableLevels())->mapWithKeys(function (GeographyLevel $level) use ($normalizedHeaders): array {
            $levelName = $this->normalizeHeader($level->value);

            return [$level->value => [
                'code' => (string) ($normalizedHeaders->get($levelName.'code') ?? $normalizedHeaders->get($levelName.'id') ?? ''),
                'name' => (string) ($normalizedHeaders->get($levelName.'name') ?? $normalizedHeaders->get($levelName) ?? ''),
            ]];
        })->all();
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, array{code?: string, name?: string}>  $mapping
     * @return array<string, array{code: string, name: string}>
     */
    public function validateMapping(array $headers, array $mapping): array
    {
        $validated = [];
        $gapFound = false;
        $selectedColumns = [];

        foreach ($this->importableLevels() as $level) {
            $codeColumn = trim((string) ($mapping[$level->value]['code'] ?? ''));
            $nameColumn = trim((string) ($mapping[$level->value]['name'] ?? ''));
            $hasCode = $codeColumn !== '';
            $hasName = $nameColumn !== '';

            if ($hasCode !== $hasName) {
                throw ValidationException::withMessages(["importMapping.{$level->value}" => "Select both code and name columns for {$level->value}."]);
            }
            if (! $hasCode) {
                $gapFound = true;

                continue;
            }
            if ($gapFound) {
                throw ValidationException::withMessages(["importMapping.{$level->value}" => 'Mapped geography levels must be contiguous from Region downward.']);
            }
            foreach ([$codeColumn, $nameColumn] as $column) {
                if (! in_array($column, $headers, true)) {
                    throw ValidationException::withMessages(["importMapping.{$level->value}" => "The selected column [{$column}] is not in the spreadsheet."]);
                }
                if (in_array($column, $selectedColumns, true)) {
                    throw ValidationException::withMessages(["importMapping.{$level->value}" => "The column [{$column}] is already mapped to another field."]);
                }
                $selectedColumns[] = $column;
            }
            $validated[$level->value] = ['code' => $codeColumn, 'name' => $nameColumn];
        }

        if (! isset($validated[GeographyLevel::Region->value])) {
            throw ValidationException::withMessages(['importMapping.region' => 'Map at least the Region code and name columns.']);
        }

        return $validated;
    }

    public function process(GeographyImport $import): void
    {
        $localFile = $this->localFile($import);
        $counts = [
            'rows_processed' => 0,
            'rows_imported' => 0,
            'rows_rejected' => 0,
            'geographies_inserted' => 0,
            'geographies_updated' => 0,
            'geographies_unchanged' => 0,
        ];
        $errors = [];

        try {
            $extension = pathinfo($import->file_path, PATHINFO_EXTENSION);
            $headers = $this->headers($localFile['path'], $extension);
            /** @var array<string, array{code?: string, name?: string}> $mapping */
            $mapping = $import->column_mapping;
            $mapping = $this->validateMapping($headers, $mapping);
            $national = Geography::query()->withoutInstanceScope()
                ->where('country_code', $import->country_code)
                ->where('level', GeographyLevel::National->value)
                ->where('is_active', true)
                ->first();

            if ($national === null) {
                throw new RuntimeException('An active national geography is required before importing geographies.');
            }

            $seen = [];

            $rows = SimpleExcelReader::create($localFile['path'], $this->readerType($extension))
                ->trimHeaderRow()
                ->trimValues()
                ->getRows();

            foreach ($rows as $offset => $row) {
                $rowNumber = $offset + 2;
                if ($this->rowIsBlank($row, $mapping)) {
                    continue;
                }
                $counts['rows_processed']++;

                try {
                    $definitions = $this->rowDefinitions($row, $mapping, $national->code, $seen);
                    $pendingDefinitions = array_diff_key($definitions, $seen);
                    $changes = DB::transaction(function () use ($pendingDefinitions, $import, $counts): array {
                        /** Acquire SQLite's writer lock before reading geography parents. */
                        if (DB::connection()->getDriverName() === 'sqlite') {
                            GeographyImport::query()->withoutInstanceScope()->whereKey($import->id)->update([
                                'rows_processed' => $counts['rows_processed'],
                            ]);
                        }

                        $changes = $this->upsertDefinitions($pendingDefinitions, $import->country_code);
                        GeographyImport::query()->withoutInstanceScope()->whereKey($import->id)->update([
                            'rows_processed' => $counts['rows_processed'],
                            'rows_imported' => $counts['rows_imported'] + 1,
                            'rows_rejected' => $counts['rows_rejected'],
                            'geographies_inserted' => $counts['geographies_inserted'] + $changes['geographies_inserted'],
                            'geographies_updated' => $counts['geographies_updated'] + $changes['geographies_updated'],
                            'geographies_unchanged' => $counts['geographies_unchanged'] + $changes['geographies_unchanged'],
                        ]);

                        return $changes;
                    }, 3);
                    $counts['rows_imported']++;
                    foreach ($changes as $key => $value) {
                        $counts[$key] += $value;
                    }
                    foreach ($definitions as $code => $definition) {
                        $seen[$code] = $definition;
                    }
                } catch (ValidationException $exception) {
                    $counts['rows_rejected']++;
                    if (count($errors) < self::MAX_RECORDED_ERRORS) {
                        $errors[] = ['row' => $rowNumber, 'messages' => collect($exception->errors())->flatten()->values()->all()];
                    }
                    $import->update([...$counts, 'row_errors' => $errors]);
                }
            }

            $import->update([
                ...$counts,
                'status' => $counts['rows_rejected'] > 0 ? GeographyImportStatus::CompletedWithErrors : GeographyImportStatus::Completed,
                'row_errors' => $errors,
                'completed_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $import->update([...$counts, 'row_errors' => $errors]);

            throw $exception;
        } finally {
            if ($localFile['temporary']) {
                @unlink($localFile['path']);
            }
        }
    }

    /** @return list<GeographyLevel> */
    public function importableLevels(): array
    {
        return array_values(array_filter(GeographyLevel::cases(), static fn (GeographyLevel $level): bool => $level !== GeographyLevel::National));
    }

    /** @param array<string, array{code: string, name: string}> $mapping */
    private function rowIsBlank(array $row, array $mapping): bool
    {
        foreach ($mapping as $columns) {
            if (trim((string) ($row[$columns['code']] ?? '')) !== '' || trim((string) ($row[$columns['name']] ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array{code: string, name: string}>  $mapping
     * @param  array<string, array{level: string, name: string, parent_code: string}>  $seen
     * @return array<string, array{level: string, name: string, parent_code: string}>
     */
    private function rowDefinitions(array $row, array $mapping, string $nationalCode, array $seen): array
    {
        $definitions = [];
        $parentCode = $nationalCode;
        $gapFound = false;

        foreach ($mapping as $level => $columns) {
            $rawCode = trim((string) ($row[$columns['code']] ?? ''));
            $name = Str::squish((string) ($row[$columns['name']] ?? ''));

            if ($rawCode === '' && $name === '') {
                $gapFound = true;

                continue;
            }
            if ($rawCode === '' || $name === '') {
                throw ValidationException::withMessages(['row' => "{$level} requires both a code and a name."]);
            }
            if ($gapFound) {
                throw ValidationException::withMessages(['row' => "{$level} cannot be populated after an empty parent level."]);
            }

            $code = Str::of($rawCode)
                ->lower()
                ->replaceMatches('/[^a-z0-9]+/', '_')
                ->trim('_')
                ->toString();
            if (! preg_match('/^[a-z0-9]+(?:_[a-z0-9]+)*$/', $code)) {
                throw ValidationException::withMessages(['row' => "The {$level} code [{$rawCode}] cannot be converted to a stable code."]);
            }
            if (Str::length($code) > 255 || Str::length($name) > 255) {
                throw ValidationException::withMessages(['row' => "The {$level} code and name must not exceed 255 characters."]);
            }

            $definition = ['level' => $level, 'name' => $name, 'parent_code' => $parentCode];
            $known = $definitions[$code] ?? $seen[$code] ?? null;
            if ($known !== null && $known !== $definition) {
                throw ValidationException::withMessages(['row' => "Geography code [{$code}] has conflicting names, levels, or parents in this spreadsheet."]);
            }
            $definitions[$code] = $definition;
            $parentCode = $code;
        }

        return $definitions;
    }

    /**
     * @param  array<string, array{level: string, name: string, parent_code: string}>  $definitions
     * @return array{geographies_inserted: int, geographies_updated: int, geographies_unchanged: int}
     */
    private function upsertDefinitions(array $definitions, string $countryCode): array
    {
        $counts = ['geographies_inserted' => 0, 'geographies_updated' => 0, 'geographies_unchanged' => 0];

        foreach ($definitions as $code => $definition) {
            $parent = Geography::query()->withoutInstanceScope()
                ->where('country_code', $countryCode)
                ->where('code', $definition['parent_code'])
                ->first();
            if ($parent === null) {
                throw ValidationException::withMessages(['row' => "Parent geography [{$definition['parent_code']}] does not exist."]);
            }
            $parentLevel = GeographyLevel::from((string) $parent->getRawOriginal('level'));
            if ($parentLevel->rank() >= GeographyLevel::from($definition['level'])->rank()) {
                throw ValidationException::withMessages(['row' => "Parent geography [{$parent->code}] is not above [{$code}] in the hierarchy."]);
            }

            $geography = Geography::query()->withoutInstanceScope()
                ->where('country_code', $countryCode)
                ->where('code', $code)
                ->lockForUpdate()
                ->first();

            if ($geography === null) {
                Geography::query()->withoutInstanceScope()->create([
                    'country_code' => $countryCode,
                    'code' => $code,
                    'name' => $definition['name'],
                    'level' => $definition['level'],
                    'parent_id' => $parent->id,
                    'is_active' => true,
                ]);
                $counts['geographies_inserted']++;

                continue;
            }
            $geographyLevel = GeographyLevel::from((string) $geography->getRawOriginal('level'));
            if ($geographyLevel->value !== $definition['level']) {
                throw ValidationException::withMessages(['row' => "Existing geography [{$code}] belongs to level [{$geographyLevel->value}], not [{$definition['level']}]."]);
            }

            $geography->fill(['name' => $definition['name'], 'parent_id' => $parent->id]);
            if ($geography->isDirty()) {
                $geography->save();
                $counts['geographies_updated']++;
            } else {
                $counts['geographies_unchanged']++;
            }
        }

        return $counts;
    }

    /** @return array{path: string, temporary: bool} */
    private function localFile(GeographyImport $import): array
    {
        $disk = Storage::disk($import->storage_disk);
        $path = $disk->path($import->file_path);
        if (is_file($path)) {
            return ['path' => $path, 'temporary' => false];
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'geography-import-');
        $stream = $disk->readStream($import->file_path);
        if ($temporaryPath === false || $stream === null) {
            throw new RuntimeException('The stored geography spreadsheet is unavailable.');
        }
        $target = fopen($temporaryPath, 'wb');
        if ($target === false) {
            fclose($stream);
            throw new RuntimeException('A local spreadsheet copy could not be created.');
        }
        stream_copy_to_stream($stream, $target);
        fclose($stream);
        fclose($target);

        return ['path' => $temporaryPath, 'temporary' => true];
    }

    private function normalizeHeader(string $header): string
    {
        return Str::of($header)->lower()->replaceMatches('/[^a-z0-9]+/', '')->toString();
    }

    private function readerType(string $extension): string
    {
        $type = strtolower($extension);
        if (! in_array($type, ['csv', 'xlsx'], true)) {
            throw ValidationException::withMessages(['importFile' => 'Only CSV and XLSX geography spreadsheets are supported.']);
        }

        return $type;
    }
}

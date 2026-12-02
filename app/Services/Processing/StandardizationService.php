<?php

namespace App\Services\Processing;

use App\Jobs\StandardizeDataset;
use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeAdmissionReview;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class StandardizationService
{
    public function __construct(
        private readonly WarehouseCollectionService $lake,
        private readonly RawRecordReader $reader,
        private readonly TabularStandardizer $standardizer,
    ) {}

    /** @return Collection<int, WarehouseDatasetVersion> */
    public function inputs(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);

        return WarehouseDatasetVersion::query()->with('edition.series', 'grant')
            ->where('country_code', $actor->country_code)->whereIn('format', ['CSV', 'XLS', 'XLSX'])
            ->whereNotNull('source_authorization_grant_id')
            ->whereHas('grant.authorizedUsers', fn ($users) => $users->whereKey($actor->id))
            ->latest('id')->get()->filter(function (WarehouseDatasetVersion $input) use ($actor): bool {
                try {
                    $this->authorizeInput($actor, $input);

                    return true;
                } catch (AuthorizationException|HttpException|ValidationException) {
                    return false;
                }
            })->values();
    }

    /** @return Collection<int, array{version: WarehouseDatasetVersion, reason: string}> */
    public function unavailableInputs(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);
        $availableIds = $this->inputs($actor)->pluck('id');

        return WarehouseDatasetVersion::query()->with('edition.series', 'grant')
            ->where('country_code', $actor->country_code)->whereIn('format', ['CSV', 'XLS', 'XLSX'])
            ->where(fn ($query) => $query->where('collected_by_user_id', $actor->id)
                ->orWhereHas('grant.authorizedUsers', fn ($users) => $users->whereKey($actor->id)))
            ->latest('id')->get()->filter(function (WarehouseDatasetVersion $version) use ($actor, $availableIds): bool {
                if ($availableIds->contains($version->id)) {
                    return false;
                }
                try {
                    $this->lake->view($actor, $version);

                    return $version->getAttribute('audit_redacted') !== true;
                } catch (AuthorizationException|HttpException|ValidationException) {
                    return false;
                }
            })->map(fn (WarehouseDatasetVersion $version): array => [
                'version' => $version, 'reason' => $this->unavailableReason($version),
            ])->values();
    }

    private function unavailableReason(WarehouseDatasetVersion $version): string
    {
        return match (true) {
            $version->source_authorization_grant_id === null => 'Owner-private versions need a governed source authorization grant before independent review.',
            ! in_array($version->status, ['READY', 'PRESERVED'], true) => 'This version is not ready or preserved for processing.',
            default => 'The current source authorization does not permit transformation and warehouse reuse. Ask a grant manager about an eligible source and grant.',
        };
    }

    public function authorizeInput(User $actor, WarehouseDatasetVersion $input): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $input->country_code === $actor->country_code, 403);
        if ($input->source_authorization_grant_id === null) {
            $this->lake->view($actor, $input);
        } else {
            $this->lake->authorizeProcessing($actor, $input);
            $this->lake->authorizeResultDisclosure($actor, $input);
        }
        if (! in_array($input->format, ['CSV', 'XLS', 'XLSX'], true) || ! in_array($input->status, ['READY', 'PRESERVED'], true)) {
            throw ValidationException::withMessages(['input' => 'Select a preserved CSV, XLS, or XLSX lake dataset.']);
        }
    }

    /** @return Collection<int, BuiltInPipelineRun> */
    public function runs(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);
        $this->expire();

        return BuiltInPipelineRun::query()->where('pipeline', 'standardize')->where('country_code', $actor->country_code)
            ->where('executed_by_user_id', $actor->id)->latest('id')->limit(50)->get();
    }

    public function view(User $actor, BuiltInPipelineRun $run): BuiltInPipelineRun
    {
        abort_unless($run->pipeline === 'standardize' && $run->country_code === $actor->country_code && $run->executed_by_user_id === $actor->id, 403);
        $this->authorizeInput($actor, $run->input);
        $this->expire();

        return $run->refresh();
    }

    /** @param array<string, mixed> $options */
    public function inspect(User $actor, int $inputId, array $options = []): array
    {
        Gate::forUser($actor)->authorize('execute:tabular-preparation');
        $input = WarehouseDatasetVersion::findOrFail($inputId);
        $this->authorizeInput($actor, $input);
        if ($input->source_authorization_grant_id === null) {
            throw ValidationException::withMessages(['input' => 'This owner-private dataset cannot enter independent review. Collect it under a source authorization grant first.']);
        }

        return $this->read($input, $options, true);
    }

    /** @return list<string> */
    public function worksheets(User $actor, int $inputId): array
    {
        Gate::forUser($actor)->authorize('execute:tabular-preparation');
        $input = WarehouseDatasetVersion::findOrFail($inputId);
        $this->authorizeInput($actor, $input);
        if ($input->source_authorization_grant_id === null) {
            throw ValidationException::withMessages(['input' => 'This owner-private dataset cannot enter independent review. Collect it under a source authorization grant first.']);
        }
        if (! in_array($input->format, ['XLS', 'XLSX'], true)) {
            throw ValidationException::withMessages(['input' => 'Select a spreadsheet to list worksheets.']);
        }
        $bytes = $this->preservedBytes($input, config('tabular.limits'));
        if ($input->format === 'XLSX') {
            $this->guardSpreadsheetArchive($bytes);
        }
        try {
            $names = $this->reader->sheetNames($bytes, $input->format);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['input' => 'The spreadsheet worksheets could not be listed.']);
        }
        if ($names === []) {
            throw ValidationException::withMessages(['input' => 'The spreadsheet has no worksheets.']);
        }

        return $names;
    }

    /** @param array<string, mixed> $options */
    public function start(User $actor, int $inputId, array $options): BuiltInPipelineRun
    {
        Gate::forUser($actor)->authorize('execute:tabular-preparation');
        $input = WarehouseDatasetVersion::findOrFail($inputId);
        $this->authorizeInput($actor, $input);
        if ($input->source_authorization_grant_id === null) {
            throw ValidationException::withMessages(['input' => 'This owner-private dataset cannot enter independent review. Collect it under a source authorization grant first.']);
        }
        if (! Schema::hasColumn('exchange_admission_reviews', 'built_in_pipeline_run_id')) {
            throw ValidationException::withMessages(['run' => 'The warehouse review database update is pending. Ask an administrator to run the pending migrations before starting a run.']);
        }
        $options['header_row'] ??= 1;
        $options['first_row'] ??= (int) $options['header_row'] + 1;
        $options = Validator::make($options, [
            'target_series' => ['required', 'alpha_dash:ascii', 'lowercase', 'max:100'],
            'description' => ['required', 'string', 'max:2000'],
            'delimiter' => ['required', Rule::in([',', ';', "\t", '|'])],
            'sheet' => ['nullable', 'string', 'max:255'],
            'header_row' => ['required', 'integer', 'min:1', 'max:9999'],
            'first_row' => ['required', 'integer', 'gt:header_row', 'max:10000'],
            'last_row' => ['nullable', 'integer', 'min:1', 'max:10000', 'gte:first_row'],
            'excluded_rows' => ['nullable', 'string', 'max:500', 'regex:/^\s*\d+(?:\s*,\s*\d+)*\s*$/'],
            'columns' => ['required', 'array', 'min:1', 'max:100'],
            'columns.*' => ['required', 'array:position,name,meaning,type,required,trim,scale,precision,unit'],
            'columns.*.position' => ['required', 'integer', 'min:1', 'max:1000', 'distinct:strict'],
            'columns.*.name' => ['required', 'string', 'max:100', 'distinct:strict', 'regex:'.TabularStandardizer::OUTPUT_NAME_PATTERN],
            'columns.*.meaning' => ['required', 'string', 'max:1000'],
            'columns.*.type' => ['required', 'in:text,integer,decimal,boolean,date'],
            'columns.*.required' => ['sometimes', 'boolean'],
            'columns.*.trim' => ['sometimes', 'boolean'],
            'columns.*.scale' => ['sometimes', 'integer', 'min:0', 'max:10'],
            'columns.*.precision' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'columns.*.unit' => ['nullable', 'string', 'max:100'],
        ], [
            'target_series.required' => 'Enter a target warehouse series name.',
            'target_series.alpha_dash' => 'The warehouse series key may contain only letters, numbers, hyphens, and underscores.',
            'target_series.lowercase' => 'The warehouse series key must be lowercase.',
            'columns.*.name.required' => 'Enter a name for each selected output column.',
            'columns.*.name.regex' => 'Output names must start with a letter, number, or underscore and contain only readable text, spaces, and common punctuation.',
            'columns.*.name.distinct' => 'Each selected output column needs a different name.',
        ])->validate();
        $options['decimal_rounding'] = 'half_up';
        $options['format'] = $input->format;
        $options['coverage'] = $input->edition->coverage;
        $options['name'] = $input->edition->series->name;
        $options['expected_headers'] = $this->read($input, $options, true)['headers'];
        foreach ($options['columns'] as $column) {
            if ($column['position'] > count($options['expected_headers'])) {
                throw ValidationException::withMessages(['columns' => 'A selected column is outside the source header row.']);
            }
        }
        $limits = config('tabular.limits');
        $run = Cache::lock('standardize-admission', 15)->block(5, function () use ($actor, $input, $options, $limits): BuiltInPipelineRun {
            $this->expire();
            $active = BuiltInPipelineRun::query()->where('pipeline', 'standardize')->whereIn('status', ['QUEUED', 'RUNNING']);
            if ((clone $active)->where('executed_by_user_id', $actor->id)->count() >= $limits['per_user'] || $active->count() >= $limits['per_instance']) {
                throw ValidationException::withMessages(['run' => 'The active preparation limit has been reached.']);
            }

            return BuiltInPipelineRun::create([
                'country_code' => $actor->country_code, 'executed_by_user_id' => $actor->id,
                'warehouse_dataset_version_id' => $input->id, 'pipeline' => 'standardize', 'pipeline_version' => '1.1.0',
                'configuration_version' => hash('sha256', json_encode($options, JSON_THROW_ON_ERROR)),
                'configuration' => $options, 'input_checksum' => $input->checksum, 'status' => 'QUEUED',
                'output' => [], 'findings' => [], 'statistics' => ['scan_complete' => false],
                'deadline_at' => now()->addSeconds(min(300, $limits['seconds'])),
                'runtime' => ['limits' => $limits, 'php' => PHP_VERSION, 'input' => [
                    'disk' => $input->storageDisk(), 'path' => $input->file_path, 'checksum' => $input->checksum,
                    'version_id' => $input->id,
                ]],
            ]);
        });
        StandardizeDataset::dispatch($run->id)->afterCommit();

        return $run;
    }

    public function process(int $runId): void
    {
        $claimed = BuiltInPipelineRun::query()->whereKey($runId)->where('pipeline', 'standardize')
            ->where('status', 'QUEUED')->where('deadline_at', '>', now())
            ->update(['status' => 'RUNNING', 'started_at' => now()]);
        if ($claimed === 0) {
            return;
        }
        $run = BuiltInPipelineRun::findOrFail($runId);
        try {
            $actor = User::findOrFail($run->executed_by_user_id);
            Gate::forUser($actor)->authorize('execute:tabular-preparation');
            $this->authorizeInput($actor, $run->input);
            if ($run->input->source_authorization_grant_id === null) {
                throw ValidationException::withMessages(['input' => 'The source no longer has an authorization grant.']);
            }
            $settings = $run->getAttribute('configuration');
            if (! is_array($settings)) {
                throw ValidationException::withMessages(['run' => 'The pinned run options are unavailable.']);
            }
            $result = $this->read($run->input, $settings, false, function () use ($run): void {
                if (! BuiltInPipelineRun::query()->whereKey($run->id)->where('status', 'RUNNING')->where('deadline_at', '>', now())->exists()) {
                    throw new \RuntimeException('Run cancelled or timed out.');
                }
            });
            if ($result['headers'] !== $settings['expected_headers']) {
                throw ValidationException::withMessages(['headers' => 'Source headers changed since this run was queued. Start a new run.']);
            }
            $conversion = $this->standardizer->preview($result['records'], $settings['columns'], $run->input->format, $settings['decimal_rounding'] ?? null);
            if ($conversion['errors'] !== []) {
                throw ValidationException::withMessages(['records' => $conversion['errors']]);
            }
            $output = $conversion['rows'];
            $this->authorizeInput($actor->fresh(), $run->input->fresh());
            DB::transaction(function () use ($run, $actor, $output, $result, $conversion): void {
                $updated = BuiltInPipelineRun::query()->whereKey($run->id)->where('status', 'RUNNING')->where('deadline_at', '>', now())
                    ->update(['status' => 'SUCCEEDED', 'completed_at' => now(), 'output' => json_encode($output, JSON_THROW_ON_ERROR),
                        'statistics' => json_encode(['scan_complete' => true, 'scanned' => $result['scanned'], 'included' => count($output),
                            'rounded_cells' => count($conversion['warnings'])], JSON_THROW_ON_ERROR)]);
                if ($updated !== 1) {
                    return;
                }
                $conditions = [$this->lake->exchangeConditions($actor, $run->input->id)];
                ExchangeAdmissionReview::create([
                    'country_code' => $run->country_code, 'built_in_pipeline_run_id' => $run->id,
                    'output_name' => 'table', 'status' => 'PENDING', 'access_conditions' => $conditions, 'findings' => [],
                ]);
            });
        } catch (\Throwable $exception) {
            $messages = $exception instanceof ValidationException ? $exception->errors() : [
                'run' => [$exception instanceof AuthorizationException || $exception instanceof HttpException
                    ? 'The source authorization no longer permits this run. Ask a grant manager to review its scope.'
                    : 'The run could not complete because of a system error. Ask an administrator to check the processing service before starting a new run.'],
            ];
            BuiltInPipelineRun::query()->whereKey($runId)->where('status', 'RUNNING')->update([
                'status' => 'FAILED', 'completed_at' => now(), 'output' => '[]',
                'findings' => json_encode([['code' => $exception instanceof ValidationException ? 'validation_failed' : 'processing_error', 'severity' => 'blocking',
                    'message' => mb_substr(implode(' ', array_merge(...array_values($messages))), 0, 1000)]], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    public function cancel(User $actor, BuiltInPipelineRun $run): void
    {
        $this->view($actor, $run);
        BuiltInPipelineRun::query()->whereKey($run->id)->whereIn('status', ['QUEUED', 'RUNNING'])
            ->update(['status' => 'CANCELLED', 'completed_at' => now(), 'output' => '[]']);
    }

    private function expire(): void
    {
        BuiltInPipelineRun::query()->where('pipeline', 'standardize')->whereIn('status', ['QUEUED', 'RUNNING'])
            ->where('deadline_at', '<=', now())->update(['status' => 'TIMED_OUT', 'completed_at' => now(), 'output' => '[]',
                'findings' => json_encode([['code' => 'deadline', 'message' => 'The execution deadline expired. Start a new run.']], JSON_THROW_ON_ERROR)]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{headers: list<string>, records: list<array{values: list<mixed>, locator: string}>, scanned: int}
     */
    private function read(WarehouseDatasetVersion $input, array $options, bool $sample, ?callable $checkpoint = null): array
    {
        $limits = config('tabular.limits');
        $bytes = $this->preservedBytes($input, $limits, $checkpoint);
        $records = [];
        $headers = [];
        $scanned = 0;
        try {
            if ($input->format === 'CSV') {
                $csv = fopen('php://temp/maxmemory:1048576', 'w+b');
                if ($csv === false || fwrite($csv, $bytes) !== strlen($bytes)) {
                    throw ValidationException::withMessages(['input' => 'The original could not be buffered for validation.']);
                }
                rewind($csv);
                try {
                    $source = $this->reader->strictCsv($csv, $limits, static function () use ($checkpoint): void {
                        if ($checkpoint !== null) {
                            $checkpoint();
                        }
                    }, $options['delimiter'] ?? ',', 'UTF-8');
                    foreach ($source as $row) {
                        if ($checkpoint !== null) {
                            $checkpoint();
                        }
                        if (++$scanned > ($sample ? 1001 : $limits['records'])) {
                            if ($sample) {
                                break;
                            }
                            throw ValidationException::withMessages(['input' => 'The source exceeds the supported record limit.']);
                        }
                        $values = $row['values'];
                        $this->guardRecord($values, $limits);
                        if ($scanned === 1) {
                            $headers = array_map(fn ($value): string => (string) $value, $values);
                        } else {
                            $records[] = ['values' => $values, 'locator' => 'csv:record:'.$row['record'].':byte:'.$row['offset']];
                        }
                    }
                } finally {
                    fclose($csv);
                }
            } else {
                if ($input->format === 'XLSX') {
                    $this->guardSpreadsheetArchive($bytes);
                }
                $range = Validator::make([
                    'header_row' => $options['header_row'] ?? 1,
                    'first_row' => $options['first_row'] ?? ((int) ($options['header_row'] ?? 1) + 1),
                    'last_row' => $options['last_row'] ?? null,
                    'excluded_rows' => $options['excluded_rows'] ?? null,
                ], [
                    'header_row' => ['required', 'integer', 'min:1', 'max:9999'],
                    'first_row' => ['required', 'integer', 'gt:header_row', 'max:10000'],
                    'last_row' => ['nullable', 'integer', 'min:1', 'max:10000', 'gte:first_row'],
                    'excluded_rows' => ['nullable', 'string', 'max:500', 'regex:/^\s*\d+(?:\s*,\s*\d+)*\s*$/'],
                ])->validate();
                $headerRow = (int) $range['header_row'];
                $firstRow = (int) $range['first_row'];
                $lastRow = isset($range['last_row']) ? (int) $range['last_row'] : null;
                $excludedRows = filled($range['excluded_rows'] ?? null)
                    ? array_fill_keys(array_map('intval', explode(',', $range['excluded_rows'])), true) : [];
                if (collect(array_keys($excludedRows))->contains(fn (int $row): bool => $row < $firstRow || ($lastRow !== null && $row > $lastRow))) {
                    throw ValidationException::withMessages(['excluded_rows' => 'Exclude only data rows within the selected range.']);
                }
                $sheet = filled($options['sheet'] ?? null) ? $options['sheet'] : null;
                $source = $input->format === 'XLS'
                    ? $this->reader->xls(
                        $bytes, $sheet,
                        $sample ? min($lastRow ?? 10000, $firstRow + 1000) : ($lastRow ?? $limits['records']),
                        ! $sample && $lastRow === null,
                    )
                    : $this->reader->xlsx($bytes, $sheet);
                foreach ($source as $row) {
                    if ($checkpoint !== null) {
                        $checkpoint();
                    }
                    if ($row['row'] < $headerRow) {
                        continue;
                    }
                    if ($lastRow !== null && $row['row'] > $lastRow) {
                        break;
                    }
                    if ($row['row'] !== $headerRow && ($row['row'] < $firstRow || isset($excludedRows[$row['row']]))) {
                        continue;
                    }
                    if (++$scanned > ($sample ? 1001 : $limits['records'])) {
                        if ($sample) {
                            break;
                        }
                        throw ValidationException::withMessages(['input' => 'The spreadsheet exceeds the supported row limit.']);
                    }
                    if ($row['formula_results'] !== []) {
                        throw ValidationException::withMessages(['input' => 'Formula cells cannot be standardized. Upload values instead.']);
                    }
                    if ($row['row'] !== $headerRow && $row['empty']) {
                        continue;
                    }
                    $values = $row['values'];
                    $this->guardRecord($values, $limits);
                    if ($row['row'] === $headerRow) {
                        $headers = array_map(fn ($value): string => (string) $value, $values);
                    } else {
                        $records[] = ['values' => $values,
                            'locator' => strtolower($input->format).':'.$row['sheet'].':row:'.$row['row']];
                    }
                }
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw ValidationException::withMessages(['input' => 'The original could not be decoded: '.$exception->getMessage()]);
        }
        if ($headers === [] || count($headers) > $limits['columns']) {
            throw ValidationException::withMessages(['input' => 'No usable header row was found, or there are too many columns.']);
        }
        if (! $sample && count($records) > $limits['records'] - 1) {
            throw ValidationException::withMessages(['input' => 'The source exceeds the supported record limit.']);
        }
        foreach ($records as $row) {
            if (count($row['values']) !== count($headers)) {
                throw ValidationException::withMessages(['input' => $row['locator'].': column count differs from the header row.']);
            }
        }

        return ['headers' => $headers, 'records' => $sample ? array_slice($records, 0, 100) : $records, 'scanned' => $scanned];
    }

    /** @param array<string, int> $limits */
    private function preservedBytes(WarehouseDatasetVersion $input, array $limits, ?callable $checkpoint = null): string
    {
        $disk = Storage::disk($input->storageDisk());
        $stream = $disk->readStream($input->file_path);
        if (! is_resource($stream)) {
            throw ValidationException::withMessages(['input' => 'The preserved original is unavailable.']);
        }
        $bytes = '';
        try {
            while (! feof($stream)) {
                if ($checkpoint !== null) {
                    $checkpoint();
                }
                $chunk = fread($stream, 8192);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw ValidationException::withMessages(['input' => 'The original could not be read completely.']);
                }
                $bytes .= $chunk;
                if (strlen($bytes) > $limits['bytes']) {
                    throw ValidationException::withMessages(['input' => 'The original exceeds the supported file size.']);
                }
            }
        } finally {
            fclose($stream);
        }
        if (! hash_equals($input->checksum, hash('sha256', $bytes))) {
            throw ValidationException::withMessages(['input' => 'The preserved original checksum changed.']);
        }

        return $bytes;
    }

    private function guardSpreadsheetArchive(string $bytes): void
    {
        $path = tempnam(sys_get_temp_dir(), 'standardization-');
        if ($path === false) {
            throw ValidationException::withMessages(['input' => 'Unable to inspect the spreadsheet archive.']);
        }
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw ValidationException::withMessages(['input' => 'Unable to inspect the spreadsheet archive.']);
            }
            $zip = new \ZipArchive;
            if ($zip->open($path) !== true) {
                throw ValidationException::withMessages(['input' => 'The spreadsheet archive is unreadable.']);
            }
            try {
                if ($zip->numFiles > 1000) {
                    throw ValidationException::withMessages(['input' => 'The spreadsheet has too many archive entries.']);
                }
                $uncompressed = 0;
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $stat = $zip->statIndex($index);
                    $uncompressed += $stat['size'] ?? 0;
                    if ($uncompressed > 100 * 1024 * 1024) {
                        throw ValidationException::withMessages(['input' => 'The spreadsheet exceeds the uncompressed content limit.']);
                    }
                }
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
    }

    /** @param array<int, mixed> $values @param array<string, int> $limits */
    private function guardRecord(array $values, array $limits): void
    {
        if (count($values) > $limits['columns']) {
            throw ValidationException::withMessages(['input' => 'The source has too many columns.']);
        }
        $bytes = 0;
        foreach ($values as $value) {
            if (! is_scalar($value) && $value !== null) {
                throw ValidationException::withMessages(['input' => 'The source contains a cell that is not a scalar value.']);
            }
            $cellBytes = strlen((string) $value);
            $bytes += $cellBytes;
            if ($cellBytes > $limits['cell_bytes'] || $bytes > $limits['record_bytes']) {
                throw ValidationException::withMessages(['input' => 'The source exceeds the supported cell or record size.']);
            }
        }
    }
}

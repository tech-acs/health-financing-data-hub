<?php

use App\Services\Processing\StandardizationService;
use App\Services\Processing\TabularStandardizer;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public ?int $versionId = null;

    public string $targetSeries = '';

    public string $description = '';

    public string $delimiter = ',';

    public string $sheet = '';

    #[Locked]
    public array $worksheets = [];

    public int $headerRow = 1;

    public int $firstRow = 2;

    public ?int $lastRow = null;

    public string $excludedRows = '';

    /** @var list<array<string, mixed>> */
    public array $columns = [];

    #[Locked]
    public array $sample = [];

    #[Locked]
    public array $headers = [];

    public function mount(): void
    {
        $this->authorize('execute:tabular-preparation');
        if (request()->integer('version') > 0) {
            $this->versionId = request()->integer('version');
            $this->updatedVersionId();
        }
    }

    #[Computed]
    public function inputs(): \Illuminate\Support\Collection
    {
        return app(StandardizationService::class)->inputs(auth()->user());
    }

    #[Computed]
    public function unavailableInputs(): \Illuminate\Support\Collection
    {
        return app(StandardizationService::class)->unavailableInputs(auth()->user());
    }

    /** @return array{rows: array, errors: array, warnings: array} */
    #[Computed]
    public function outputPreview(): array
    {
        $selected = array_values(array_map(static function (array $column): array {
            unset($column['selected']);

            return $column;
        }, array_filter($this->columns, static fn (array $column): bool => (bool) ($column['selected'] ?? false))));
        if ($selected === [] || $this->sample === []) {
            return ['rows' => [], 'errors' => [], 'warnings' => []];
        }

        try {
            $format = $this->inputs->firstWhere('id', (int) $this->versionId)?->format;

            return app(TabularStandardizer::class)->preview(array_slice($this->sample['records'], 0, 10), $selected, $format);
        } catch (ValidationException $exception) {
            return ['rows' => [], 'errors' => array_merge(...array_values($exception->errors())), 'warnings' => []];
        }
    }

    public function updatedVersionId(): void
    {
        $this->sheet = '';
        $this->worksheets = [];
        if ($this->versionId) {
            $input = $this->inputs->firstWhere('id', (int) $this->versionId);
            abort_unless($input !== null, 403);
            if ($input->format !== 'CSV') {
                try {
                    $this->worksheets = app(StandardizationService::class)->worksheets(auth()->user(), $input->id);
                    $this->sheet = $this->worksheets[0];
                } catch (ValidationException) {
                    $this->worksheets = [];
                }
            }
        }
        $this->loadColumns();
    }

    public function updatedDelimiter(): void
    {
        $this->loadColumns();
    }

    public function updatedSheet(): void
    {
        $this->loadColumns();
    }

    public function updatedFirstRow(): void
    {
        $this->loadColumns();
    }

    public function updatedHeaderRow(): void
    {
        $this->loadColumns();
    }

    public function updatedLastRow(): void
    {
        $this->loadColumns();
    }

    public function updatedExcludedRows(): void
    {
        $this->loadColumns();
    }

    public function loadColumns(): void
    {
        $this->columns = [];
        $this->sample = [];
        $this->headers = [];
        $this->resetValidation();
        $this->validate([
            'headerRow' => ['required', 'integer', 'min:1', 'max:9999'],
            'firstRow' => ['required', 'integer', 'gt:headerRow', 'max:10000'],
            'lastRow' => ['nullable', 'integer', 'min:1', 'max:10000', 'gte:firstRow'],
            'excludedRows' => ['nullable', 'string', 'max:500', 'regex:/^\s*\d+(?:\s*,\s*\d+)*\s*$/'],
        ]);
        if (! $this->versionId) {
            return;
        }
        $input = $this->inputs->firstWhere('id', (int) $this->versionId);
        abort_unless($input !== null, 403);
        $this->delimiter = $input->format === 'CSV' ? $this->delimiter : ',';
        try {
            $this->sample = app(StandardizationService::class)->inspect(auth()->user(), $input->id, [
                'delimiter' => $this->delimiter, 'sheet' => $this->sheet,
                'header_row' => $this->headerRow, 'first_row' => $this->firstRow,
                'last_row' => $this->lastRow, 'excluded_rows' => $this->excludedRows ?: null,
            ]);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                foreach ($messages as $message) {
                    $this->addError($key === 'excluded_rows' ? 'excludedRows' : 'versionId', $message);
                }
            }

            return;
        }
        $this->headers = $this->sample['headers'];
        $this->targetSeries = Str::slug($input->edition->series->name, '-');
        $this->description = $input->edition->series->name;
        $usedNames = [];
        foreach ($this->headers as $position => $header) {
            $baseName = $this->normalizeColumnName($header) ?: 'column_'.($position + 1);
            $name = $baseName;
            for ($suffix = 2; isset($usedNames[$name]); $suffix++) {
                $name = mb_substr($baseName, 0, 100 - strlen('_'.$suffix)).'_'.$suffix;
            }
            $usedNames[$name] = true;
            $type = $this->suggestNumericType($position, $input->format);
            $this->columns[] = ['position' => $position + 1, 'name' => $name,
                'meaning' => trim($header) ?: 'Column '.($position + 1), 'type' => $type,
                'required' => false, 'trim' => false, 'scale' => 2, 'selected' => true];
        }
    }

    private function suggestNumericType(int $position, string $format): string
    {
        $seen = false;
        $decimal = false;
        foreach ($this->sample['records'] as $record) {
            $value = $record['values'][$position] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (in_array($format, ['XLS', 'XLSX'], true) && (is_int($value) || (is_float($value) && is_finite($value)))) {
                $value = json_encode($value, JSON_THROW_ON_ERROR);
            }
            if (! is_string($value) || ! preg_match('/^[+-]?(?:0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $value, $matches)) {
                return 'text';
            }
            $seen = true;
            if (isset($matches[1])) {
                $decimal = true;
            }
        }

        return $seen ? ($decimal ? 'decimal' : 'integer') : 'text';
    }

    public function execute(StandardizationService $service): void
    {
        $this->authorize('execute:tabular-preparation');
        $this->targetSeries = Str::slug($this->targetSeries, '-');
        $selectedColumns = array_filter($this->columns, fn (array $column): bool => (bool) ($column['selected'] ?? false));
        $selectedIndexes = array_keys($selectedColumns);
        $selected = array_values(array_map(function (array $column): array {
            unset($column['selected']);

            return $column;
        }, $selectedColumns));
        $this->resetValidation();
        try {
            $run = $service->start(auth()->user(), (int) $this->versionId, [
                'target_series' => $this->targetSeries, 'description' => $this->description,
                'delimiter' => $this->delimiter, 'sheet' => $this->sheet ?: null,
                'header_row' => $this->headerRow, 'first_row' => $this->firstRow,
                'last_row' => $this->lastRow, 'excluded_rows' => $this->excludedRows ?: null,
                'columns' => $selected,
            ]);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                if (preg_match('/^columns\.(\d+)\.(.+)$/D', $key, $matches) && isset($selectedIndexes[(int) $matches[1]])) {
                    $key = 'columns.'.$selectedIndexes[(int) $matches[1]].'.'.$matches[2];
                }
                foreach ($messages as $message) {
                    $this->addError($key, $message);
                }
            }

            return;
        }
        $this->redirectRoute('processing.tabular.show', ['run' => $run->id]);
    }

    private function normalizeColumnName(string $value): string
    {
        $name = preg_replace('/[^\pL\pN _().,%+\/-]+/u', ' ', $value) ?? '';
        $name = preg_replace('/^[^\pL\pN_]+/u', '', Str::squish($name)) ?? '';

        return mb_substr(Str::title($name), 0, 100);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'Start a run']]" />
    <x-layout.page-header eyebrow="Data processing" title="Prepare a lake dataset" description="Select an exact lake version, adjust its columns and types, then run. Successful results enter the warehouse approval queue; originals remain unchanged." />
    @if ($errors->any())<x-ui.alert variant="danger" title="Preparation needs attention"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    <x-ui.panel title="Select a dataset">
        @if ($this->inputs->isEmpty() && $this->unavailableInputs->isEmpty())<x-ui.empty-state title="No readable CSV, XLS, or XLSX datasets" description="Collect a supported file in the Data lake or request source access." icon="sources" />@endif
        <x-ui.select id="lake-version" label="Data lake version" wire:model.live="versionId">
            <option value="">Select an exact version</option>
            @foreach ($this->inputs as $input)<option value="{{ $input->id }}">{{ $input->edition->series->name }} · {{ $input->edition->coverage }} · {{ $input->format }} v{{ $input->version_number }} (#{{ $input->id }})</option>@endforeach
        </x-ui.select>
        @if ($versionId && ($selectedInput = $this->inputs->firstWhere('id', (int) $versionId)))
            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                @if ($selectedInput->format === 'CSV')
                    <x-ui.select id="csv-delimiter" label="CSV delimiter" wire:model.live="delimiter"><option value=",">Comma</option><option value=";">Semicolon</option><option value="&#9;">Tab</option><option value="|">Pipe</option></x-ui.select>
                @else
                    <x-ui.select id="spreadsheet-sheet" label="Worksheet" wire:model.live="sheet" hint="Select a worksheet from the preserved file.">
                        @forelse ($worksheets as $worksheet)<option value="{{ $worksheet }}">{{ $worksheet }}</option>@empty<option value="">No worksheets available</option>@endforelse
                    </x-ui.select>
                    <x-ui.input id="spreadsheet-header-row" type="number" min="1" max="9999" label="Header row" wire:model.blur="headerRow" hint="The row containing the column names." />
                    <x-ui.input id="spreadsheet-first-row" type="number" min="2" max="10000" label="First data row" wire:model.blur="firstRow" hint="Skip titles or notes between the column names and the data." />
                    <x-ui.input id="spreadsheet-last-row" type="number" min="1" max="10000" label="Last data row (optional)" wire:model.blur="lastRow" hint="Stop before footnotes or notes below the table. Leave blank to scan the full sheet." />
                    <x-ui.input id="spreadsheet-excluded-rows" label="Exclude rows (optional)" wire:model.blur="excludedRows" hint="Comma-separated worksheet row numbers within the data range, e.g. 8 for a note. Exclusions are recorded with the run." />
                @endif
            </div>
            <div class="mt-4"><x-ui.button type="button" variant="secondary" wire:click="loadColumns">Load source sample</x-ui.button></div>
        @endif
        @if ($this->unavailableInputs->isNotEmpty())
            <div class="mt-5 space-y-3" aria-label="Lake versions unavailable for standardization">
                <h3 class="text-sm font-semibold text-foreground">Lake versions that need attention</h3>
                @foreach ($this->unavailableInputs as $item)
                    <div wire:key="unavailable-version-{{ $item['version']->id }}" class="rounded-md border border-border bg-surface-muted p-4">
                        <p class="text-sm font-semibold text-foreground">{{ $item['version']->edition->series->name }} · {{ $item['version']->edition->coverage }} · {{ $item['version']->format }} v{{ $item['version']->version_number }} (#{{ $item['version']->id }})</p>
                        <p class="mt-1 text-sm text-muted">{{ $item['reason'] }}</p>
                    </div>
                @endforeach
            </div>
        @endif
    </x-ui.panel>
    @if ($versionId && $headers !== [])
        <form wire:submit="execute" class="space-y-6">
            <x-ui.panel title="Standardize and preview" description="Include columns, edit output names in the table headers, and open column options for types and other settings. Preview values use your selected conversions.">
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ui.input id="target-series" label="Target warehouse series key" wire:model="targetSeries" hint="A title like Budget Tables 2024 becomes budget-tables-2024 when you run it." required />
                    <x-ui.input id="target-description" label="Dataset description" wire:model="description" required />
                </div>
                <p class="mt-5 text-sm text-muted">Use readable output names such as Funding Source. Capitalization and spaces are kept; names must be unique. Data types are suggested from the sample and can be changed under column options.</p>
                @if ($this->outputPreview['errors'] !== [])
                    <x-ui.alert variant="warning" title="Preview has validation findings" class="mt-4">
                        <ul class="list-disc space-y-1 pl-5">@foreach (array_slice($this->outputPreview['errors'], 0, 10) as $error)<li>{{ $error }}</li>@endforeach</ul>
                    </x-ui.alert>
                @endif
                @if ($this->outputPreview['warnings'] !== [])
                    <x-ui.alert variant="info" title="Rounded sample values" class="mt-4">
                        <p>These sample values have more decimal places than selected and are rounded half up. The run applies the same rule to the complete file.</p>
                        <ul class="mt-2 list-disc space-y-1 pl-5">@foreach (array_slice($this->outputPreview['warnings'], 0, 10) as $warning)<li>{{ $warning }}</li>@endforeach</ul>
                    </x-ui.alert>
                @endif
                <div class="mt-4 overflow-x-auto" role="region" aria-label="Proposed standardization output" tabindex="0">
                    <table class="min-w-full text-left text-sm">
                        <thead class="bg-surface-muted">
                            <tr>
                                <th scope="col" class="min-w-24 border-b border-border px-3 py-3 align-bottom text-muted">Source row</th>
                                @foreach ($columns as $index => $column)
                                    <th scope="col" wire:key="column-header-{{ $index }}" class="min-w-56 border-b border-border px-3 py-3 align-top font-normal {{ $column['selected'] ? '' : 'bg-surface-muted text-muted' }}">
                                        <span class="block text-xs text-muted">Column {{ $column['position'] }} · {{ $headers[$index] === '' ? '(blank header)' : $headers[$index] }}</span>
                                        <div class="mt-2 flex items-center gap-0.5">
                                            <label class="inline-flex shrink-0 items-center">
                                                <input type="checkbox" wire:model.live="columns.{{ $index }}.selected" aria-label="Include column {{ $column['position'] }} in output" class="rounded border-border text-primary focus:ring-primary" />
                                            </label>
                                            <x-ui.input :id="'name-'.$index" :aria-label="'Output name for column '.$column['position']" wire:model.blur="columns.{{ $index }}.name" class="min-w-0 flex-1" />
                                            <div x-data="{ open: false }" class="shrink-0">
                                                <x-ui.icon-button :label="'Options for column '.$column['position']" x-ref="trigger" :popovertarget="'column-options-'.$index" x-bind:aria-expanded="open.toString()" :aria-controls="'column-options-'.$index" class="!justify-start !pl-0">
                                                    <x-ui.icon name="more-horizontal" size="4" class="rotate-90" />
                                                </x-ui.icon-button>
                                                <div id="column-options-{{ $index }}" popover="auto" wire:ignore.self x-ref="options"
                                                    x-on:toggle="open = $event.newState === 'open'; if (open) { let box = $refs.trigger.getBoundingClientRect(); $refs.options.style.left = Math.max(16, Math.min(box.right - $refs.options.offsetWidth, window.innerWidth - $refs.options.offsetWidth - 16)) + 'px'; $refs.options.style.top = Math.max(16, Math.min(box.bottom + 8, window.innerHeight - $refs.options.offsetHeight - 16)) + 'px'; }"
                                                    role="dialog"
                                                    aria-label="Options for column {{ $column['position'] }}"
                                                    class="fixed m-0 max-h-[calc(100dvh-2rem)] w-80 max-w-[calc(100vw-2rem)] overflow-y-auto rounded-md border border-border bg-surface p-4 text-left font-normal text-foreground shadow-lg">
                                                    <div class="flex items-center justify-between gap-2">
                                                        <p class="text-sm font-semibold">Column {{ $column['position'] }} options</p>
                                                        <x-ui.icon-button :label="'Close options for column '.$column['position']" :popovertarget="'column-options-'.$index" popovertargetaction="hide"><x-ui.icon name="close" size="4" /></x-ui.icon-button>
                                                    </div>
                                                    <div class="mt-3 space-y-3">
                                                        <x-ui.input :id="'meaning-'.$index" label="Field description" wire:model="columns.{{ $index }}.meaning" />
                                                        <x-ui.select :id="'type-'.$index" label="Data type" wire:model.live="columns.{{ $index }}.type"><option value="text">Text</option><option value="integer">Integer</option><option value="decimal">Decimal</option><option value="boolean">Boolean</option><option value="date">Date (YYYY-MM-DD)</option></x-ui.select>
                                                        @if ($column['type'] === 'decimal')<x-ui.input :id="'scale-'.$index" type="number" label="Decimal places" min="0" max="10" wire:model.blur="columns.{{ $index }}.scale" hint="Values with more places are rounded half up." />@endif
                                                        <x-ui.checkbox label="Required value" wire:model.live="columns.{{ $index }}.required" />
                                                        <x-ui.checkbox label="Trim whitespace" wire:model.live="columns.{{ $index }}.trim" />
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <span class="mt-1 block text-xs text-muted">{{ str($column['type'])->headline() }}@if ($column['type'] === 'decimal') · {{ $column['scale'] }} places @endif</span>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->outputPreview['rows'] as $row)
                                <tr wire:key="preview-{{ $loop->index }}">
                                    <th scope="row" class="border-b border-border px-3 py-2 font-medium text-muted">{{ str($row['lineage']['source'])->contains(':row:') ? str($row['lineage']['source'])->afterLast(':row:') : str($row['lineage']['source'])->after('record:')->before(':byte:') }}</th>
                                    @foreach ($columns as $column)
                                        @php($name = $column['name'])
                                        <td class="border-b border-border px-3 py-2 {{ $column['selected'] ? ($row['source_states'][$name] === 'invalid' ? 'text-danger' : '') : 'bg-surface-muted text-muted' }}">
                                            @if ($column['selected'])
                                                {{ $row['source_states'][$name] === 'invalid' ? 'Invalid' : (($value = $row['data'][$name]) === null ? ucfirst($row['source_states'][$name]) : (is_bool($value) ? ($value ? 'true' : 'false') : $value)) }}
                                            @else
                                                Excluded
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (collect($columns)->doesntContain(fn (array $column): bool => (bool) ($column['selected'] ?? false)))
                    <p class="mt-3 text-sm text-muted">No columns selected. Include at least one column to preview the output.</p>
                @elseif ($this->outputPreview['rows'] === [])
                    <p class="mt-3 text-sm text-muted">No preview rows are available. Review the validation findings above.</p>
                @else
                    <p class="mt-3 text-xs text-muted">Showing the first {{ count($this->outputPreview['rows']) }} source records. The complete file is checked when you run.</p>
                @endif
                <div class="mt-5 space-y-4 border-t border-border pt-5">
                    <x-ui.alert variant="warning" title="Before you run">
                        Review the output preview before running. The run checks the complete file, not just the sample.
                        Decimal values with more places are rounded half up; invalid values block the entire candidate.
                        Successful results await independent review before warehouse admission.
                    </x-ui.alert>
                    <x-ui.button type="submit" wire:loading.attr="disabled">Run standardization</x-ui.button>
                    <p wire:loading role="status" class="text-sm text-muted">Checking options and starting the run…</p>
                </div>
            </x-ui.panel>
        </form>
    @endif
</div>

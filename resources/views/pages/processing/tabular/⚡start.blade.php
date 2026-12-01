<?php

use App\Services\Processing\StandardizationService;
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
            $this->loadColumns();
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

    public function updatedVersionId(): void
    {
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

    public function loadColumns(): void
    {
        $this->columns = [];
        $this->sample = [];
        $this->headers = [];
        if (! $this->versionId) {
            return;
        }
        $input = $this->inputs->firstWhere('id', (int) $this->versionId);
        abort_unless($input !== null, 403);
        $this->delimiter = $input->format === 'CSV' ? $this->delimiter : ',';
        $this->sample = app(StandardizationService::class)->inspect(auth()->user(), $input->id, ['delimiter' => $this->delimiter, 'sheet' => $this->sheet]);
        $this->headers = $this->sample['headers'];
        $this->targetSeries = Str::slug($input->edition->series->name, '-');
        $this->description = $input->edition->series->name;
        $usedNames = [];
        foreach ($this->headers as $position => $header) {
            $baseName = $this->normalizeColumnName($header) ?: 'column_'.($position + 1);
            $name = $baseName;
            for ($suffix = 2; isset($usedNames[$name]); $suffix++) {
                $name = substr($baseName, 0, 100 - strlen('_'.$suffix)).'_'.$suffix;
            }
            $usedNames[$name] = true;
            $this->columns[] = ['position' => $position + 1, 'name' => $name,
                'meaning' => trim($header) ?: 'Column '.($position + 1), 'type' => 'text',
                'required' => false, 'trim' => false, 'scale' => 2, 'selected' => true];
        }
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
                'delimiter' => $this->delimiter, 'sheet' => $this->sheet ?: null, 'columns' => $selected,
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
        $name = Str::slug(trim($value), '_');
        if ($name !== '' && ctype_digit($name[0])) {
            $name = 'column_'.$name;
        }

        return substr($name, 0, 100);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'Start a run']]" />
    <x-layout.page-header eyebrow="Data processing" title="Prepare a lake dataset" description="Select an exact lake version, adjust its columns and types, then run. Successful results enter the warehouse approval queue; originals remain unchanged." />
    @if ($errors->any())<x-ui.alert variant="danger" title="Preparation needs attention"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    <x-ui.panel title="1. Select a dataset">
        @if ($this->inputs->isEmpty() && $this->unavailableInputs->isEmpty())<x-ui.empty-state title="No readable CSV or XLSX datasets" description="Collect a supported file in the Data lake or request source access." icon="sources" />@endif
        <x-ui.select id="lake-version" label="Data lake version" wire:model.live="versionId">
            <option value="">Select an exact version</option>
            @foreach ($this->inputs as $input)<option value="{{ $input->id }}">{{ $input->edition->series->name }} · {{ $input->edition->coverage }} · {{ $input->format }} v{{ $input->version_number }} (#{{ $input->id }})</option>@endforeach
        </x-ui.select>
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
            <x-ui.panel title="2. Standardize the table" description="Choose columns and edit names, descriptions and declared types. No configuration is saved separately.">
                <div class="grid gap-4 sm:grid-cols-2">
                    @if ($this->inputs->firstWhere('id', (int) $versionId)?->format === 'CSV')
                        <x-ui.select id="csv-delimiter" label="CSV delimiter" wire:model.live="delimiter"><option value=",">Comma</option><option value=";">Semicolon</option><option value="&#9;">Tab</option><option value="|">Pipe</option></x-ui.select>
                    @else
                        <x-ui.input id="xlsx-sheet" label="Worksheet name (optional)" wire:model.blur="sheet" hint="Leave blank for the first sheet; enter a sheet name to select another." />
                        <x-ui.button type="button" variant="secondary" wire:click="loadColumns">Load worksheet</x-ui.button>
                    @endif
                    <x-ui.input id="target-series" label="Target warehouse series key" wire:model="targetSeries" hint="A title like Budget Tables 2024 becomes budget-tables-2024 when you run it." required />
                    <x-ui.input id="target-description" label="Dataset description" wire:model="description" required />
                </div>
                <div class="mt-5 space-y-3">
                    @foreach ($columns as $index => $column)
                        <fieldset wire:key="column-{{ $index }}" class="rounded border border-border bg-surface-muted p-4">
                            <legend class="px-1 font-semibold text-foreground">Column {{ $column['position'] }} · {{ $headers[$index] === '' ? '(blank header)' : $headers[$index] }}</legend>
                            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <x-ui.checkbox label="Include column" wire:model="columns.{{ $index }}.selected" />
                                <x-ui.input :id="'name-'.$index" label="Output name" wire:model="columns.{{ $index }}.name" hint="Use a readable name such as Funding Source. Capitalization and spaces are kept; names must be unique." />
                                <x-ui.input :id="'meaning-'.$index" label="Field description" wire:model="columns.{{ $index }}.meaning" />
                                <x-ui.select :id="'type-'.$index" label="Data type" wire:model.live="columns.{{ $index }}.type"><option value="text">Text</option><option value="integer">Integer</option><option value="decimal">Decimal</option><option value="boolean">Boolean</option><option value="date">Date (YYYY-MM-DD)</option></x-ui.select>
                                <x-ui.checkbox label="Required value" wire:model="columns.{{ $index }}.required" />
                                <x-ui.checkbox label="Trim whitespace" wire:model="columns.{{ $index }}.trim" />
                                @if ($column['type'] === 'decimal')<x-ui.input :id="'scale-'.$index" type="number" label="Decimal places" min="0" max="10" wire:model="columns.{{ $index }}.scale" />@endif
                            </div>
                        </fieldset>
                    @endforeach
                </div>
            </x-ui.panel>
            <x-ui.panel title="3. Run and request approval" description="The run checks the complete file. An invalid value blocks the whole candidate. A successful run is queued for independent review; it does not enter the warehouse automatically.">
                <x-ui.button type="submit" wire:loading.attr="disabled">Run standardization</x-ui.button>
                <p wire:loading role="status" class="text-sm text-muted">Checking options and starting the run…</p>
            </x-ui.panel>
        </form>
        <x-ui.panel title="Source sample" description="First 100 source records only. This sample is not a validated candidate. JSON files and private owner-only inputs are not yet supported by this independent approval flow.">
            <div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead><tr>@foreach ($headers as $header)<th scope="col" class="border-b border-border px-3 py-2">{{ $header ?: 'Column '.$loop->iteration }}</th>@endforeach</tr></thead><tbody>@foreach (array_slice($sample['records'], 0, 10) as $row)<tr wire:key="sample-{{ $loop->index }}">@foreach ($row['values'] as $value)<td class="border-b border-border px-3 py-2">{{ is_scalar($value) ? $value : '' }}</td>@endforeach</tr>@endforeach</tbody></table></div>
        </x-ui.panel>
    @endif
</div>

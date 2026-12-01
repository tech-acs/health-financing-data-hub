<?php

use App\Enums\GeographyLevel;
use App\Models\ProcessingWorkflow;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Processing\StandardizationService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $name = '';
    public string $geographyField = 'geography';
    public string $groupBy = '';
    public string $valueField = 'amount';
    public string $outputPrefix = 'totals';
    public array $levels = [];
    public string $exchangeContract = '';
    public ?int $workflowId = null;
    public ?int $versionId = null;
    public ?string $message = null;

    #[Computed]
    public function workflows(): \Illuminate\Support\Collection
    {
        return app(ProcessingWorkflowService::class)->workflows(auth()->user())
            ->filter(fn (ProcessingWorkflow $workflow): bool => count($workflow->inputs) === 1
                && collect($workflow->steps)->isNotEmpty()
                && collect($workflow->steps)->every(fn (array $step): bool => $step['type'] === 'aggregate'
                    && isset($step['geography_field'], $step['target_level'])))->values();
    }

    #[Computed]
    public function inputs(): \Illuminate\Support\Collection
    {
        return app(StandardizationService::class)->inputs(auth()->user())
            ->filter(fn ($version): bool => $version->source_authorization_grant_id !== null)->values();
    }

    #[Computed]
    public function readyInput(): ?array
    {
        $workflow = $this->workflows->firstWhere('id', $this->workflowId);
        if ($workflow === null || $this->versionId === null) {
            return null;
        }

        return app(ProcessingWorkflowService::class)->resolveInputs(auth()->user(), $workflow, [$workflow->inputs[0]['name'] => $this->versionId])[$workflow->inputs[0]['name']];
    }

    public function configure(): void
    {
        $this->authorize('manage:ingestion-pipelines');
        $data = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'geographyField' => ['required', 'string', 'max:100'],
            'groupBy' => ['string'],
            'valueField' => ['required', 'string', 'max:100'],
            'outputPrefix' => ['required', 'alpha_dash', 'max:41'],
            'levels' => ['required', 'array', 'min:1', 'max:5'],
            'levels.*' => ['required', 'distinct', Rule::enum(GeographyLevel::class)],
            'exchangeContract' => ['string'],
        ]);
        $dimensions = array_values(array_filter(array_map('trim', explode(',', $data['groupBy'])), fn (string $field): bool => $field !== ''));
        $steps = [];
        $outputs = [];
        foreach (GeographyLevel::cases() as $level) {
            if (! in_array($level->value, $data['levels'], true)) {
                continue;
            }
            $output = $data['outputPrefix'].'_'.$level->value;
            $steps[] = ['type' => 'aggregate', 'input' => 'source', 'group_by' => ['geography', ...$dimensions],
                'geography_field' => trim($data['geographyField']), 'target_level' => $level->value,
                'value_field' => trim($data['valueField']), 'output' => $output];
            $outputs[] = $output;
        }
        $contracts = filled($data['exchangeContract']) ? json_decode($data['exchangeContract'], true) : [];
        if (! is_array($contracts) || array_is_list($contracts) && $contracts !== []) {
            throw ValidationException::withMessages(['exchangeContract' => 'Enter an object keyed by selected output name.']);
        }
        $workflow = app(ProcessingWorkflowService::class)->configure(auth()->user(), [
            'name' => $data['name'],
            'inputs' => [['name' => 'source', 'source' => 'warehouse']],
            'steps' => $steps, 'outputs' => $outputs, 'exchange' => $contracts,
        ]);
        $this->workflowId = $workflow->id;
        $this->message = 'Roll-up recipe saved. Select an authorized lake version and start a run below.';
        unset($this->workflows, $this->readyInput);
    }

    public function execute(): void
    {
        $this->validate(['workflowId' => ['required', 'integer'], 'versionId' => ['required', 'integer']]);
        $workflow = $this->workflows->firstWhere('id', $this->workflowId);
        abort_unless($workflow !== null, 404);
        $run = app(ProcessingWorkflowService::class)->execute(auth()->user(), $workflow, [$workflow->inputs[0]['name'] => $this->versionId]);
        $this->redirectRoute('processing.geography.show', ['run' => $run->id]);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Built-in pipelines', 'url' => route('processing.pipelines.index')], ['label' => 'Geographic roll-up', 'url' => route('processing.geography.index')], ['label' => 'Start a run']]" />
    <x-layout.page-header eyebrow="Data processing" title="Start a geographic roll-up" description="Select one authorized lake version and a roll-up recipe. Each selected level reads the original source rows, never an admitted output." />
    @if ($message)<x-ui.alert variant="success" title="Recipe saved">{{ $message }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert variant="danger" title="Action needs attention"><ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif

    @can('manage:ingestion-pipelines')
        <x-ui.panel title="Configure a roll-up recipe" description="Pin the column mapping and output levels in an immutable workflow version. No processing happens until a run is started.">
            <form wire:submit="configure" class="grid gap-4 sm:grid-cols-2">
                <x-ui.input id="rollup-name" label="Recipe name" wire:model="name" required />
                <x-ui.input id="rollup-geography" label="Source geography code column" wire:model="geographyField" required hint="Each source code must exist in the active geography catalogue." />
                <x-ui.input id="rollup-groups" label="Other grouping columns (comma-separated, optional)" wire:model="groupBy" hint="Up to four dimensions, such as period and category. Geography is grouped automatically." />
                <x-ui.input id="rollup-value" label="Numeric value column to sum" wire:model="valueField" required />
                <x-ui.input id="rollup-prefix" label="Output name prefix" wire:model="outputPrefix" required hint="Each level is appended, for example totals_region." />
                <fieldset class="sm:col-span-2">
                    <legend class="text-sm font-semibold text-foreground">Output geography levels</legend>
                    <div class="mt-2 flex flex-wrap gap-4">
                        @foreach (GeographyLevel::cases() as $level)
                            <x-ui.checkbox :label="str($level->value)->headline()" :value="$level->value" wire:model="levels" />
                        @endforeach
                    </div>
                    @error('levels')<p class="mt-1 text-sm text-danger" role="alert">{{ $message }}</p>@enderror
                </fieldset>
                <div class="sm:col-span-2">
                    <x-ui.textarea id="rollup-contracts" label="Warehouse contracts by output (JSON, optional)" wire:model="exchangeContract" hint='For each output you want submitted, provide a distinct dataset_key, name, coverage, requires_review, and fields for geography, grouping dimensions and value. Example: {"totals_region":{"dataset_key":"budget-region","name":"Budget by region","coverage":"2024","requires_review":true,"fields":[{"name":"geography","type":"string","meaning":"Geography code at region level"},{"name":"amount","type":"decimal","meaning":"Budget allocation"}]}}. Uncontracted outputs remain inspectable in the run.' />
                </div>
                <div class="sm:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="configure">Save recipe</x-ui.button></div>
            </form>
        </x-ui.panel>
    @else
        <x-ui.alert variant="info" title="Recipe configuration is manager-only">You can run a configured recipe with a lake version your grant permits you to process.</x-ui.alert>
    @endcan

    <x-ui.panel title="Run a geographic roll-up" description="Choose an authorized CSV or XLSX lake version. A successful contracted output is submitted for warehouse admission independently of the other levels.">
        @if ($this->workflows->isEmpty())
            <x-ui.empty-state title="No geographic roll-up recipes" description="Ask a processing manager to configure a roll-up recipe first." icon="sources" />
        @elseif ($this->inputs->isEmpty())
            <x-ui.empty-state title="No eligible lake versions" description="An authorized, grant-backed CSV or XLSX lake version is needed to start a run." icon="sources" />
        @else
            <form wire:submit="execute" class="space-y-4">
                <x-ui.select id="rollup-workflow" label="Roll-up recipe" wire:model.live="workflowId" required>
                    <option value="">Select a recipe</option>
                    @foreach ($this->workflows as $workflow)
                        <option value="{{ $workflow->id }}">{{ $workflow->name }} · v{{ $workflow->version }} · {{ implode(', ', $workflow->outputs) }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.select id="rollup-version" label="Data lake version" wire:model.live="versionId" required>
                    <option value="">Select a lake version</option>
                    @foreach ($this->inputs as $input)
                        <option value="{{ $input->id }}">#{{ $input->id }} · {{ $input->edition->series->name }} · {{ $input->format }} · {{ $input->edition->coverage }}</option>
                    @endforeach
                </x-ui.select>
                @if ($this->readyInput)
                    <p class="text-sm {{ $this->readyInput['status'] === 'available' ? 'text-success' : 'text-danger' }}" role="status">{{ $this->readyInput['status'] }} · {{ $this->readyInput['message'] }}</p>
                @endif
                <x-ui.button type="submit" :disabled="$this->readyInput === null || $this->readyInput['status'] !== 'available'" wire:loading.attr="disabled" wire:target="execute">Run processing</x-ui.button>
            </form>
        @endif
    </x-ui.panel>
</div>

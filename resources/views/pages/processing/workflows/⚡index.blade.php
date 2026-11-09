<?php

use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Services\Processing\ProcessingWorkflowService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $name = '';
    public string $inputName = 'budget';
    public ?int $defaultVersionId = null;
    public string $secondInputName = '';
    public ?int $secondDefaultVersionId = null;
    public bool $combineInputs = false;
    public string $groupBy = 'department';
    public string $valueField = 'amount';
    public string $targetLevel = '';
    public string $outputName = 'totals';
    public string $secondOutputName = '';
    public string $secondGroupBy = 'department';
    public string $secondValueField = 'amount';
    public string $selectedOutputs = 'totals';
    public string $exchangeContract = '';
    public ?int $workflowId = null;
    public array $bindings = [];
    public ?int $runId = null;
    public ?string $message = null;

    private ProcessingWorkflowService $processing;

    public function boot(ProcessingWorkflowService $processing): void
    {
        $this->processing = $processing;
    }

    public function mount(?int $run = null): void
    {
        $this->runId = $run;
    }

    #[Computed]
    public function workflows()
    {
        return $this->processing->workflows(auth()->user());
    }

    #[Computed]
    public function runs()
    {
        return $this->processing->runs(auth()->user());
    }

    #[Computed]
    public function selectedRun(): ?ProcessingRun
    {
        return $this->runId === null ? null : $this->processing->viewRun(auth()->user(), ProcessingRun::findOrFail($this->runId));
    }

    public function configure(): void
    {
        $inputs = [['name' => $this->inputName, 'default_version_id' => $this->defaultVersionId]];
        if (filled($this->secondInputName)) {
            $inputs[] = ['name' => $this->secondInputName, 'default_version_id' => $this->secondDefaultVersionId];
        }
        $steps = [['type' => 'aggregate', 'input' => $this->inputName, 'group_by' => array_map('trim', explode(',', $this->groupBy)), 'value_field' => $this->valueField, 'output' => $this->outputName,
            'target_level' => $this->targetLevel ?: null]];
        if ($this->combineInputs) {
            $steps = [
                ['type' => 'union', 'input' => $this->inputName, 'with' => $this->secondInputName, 'output' => 'combined_inputs'],
                ['type' => 'aggregate', 'input' => 'combined_inputs', 'group_by' => array_map('trim', explode(',', $this->groupBy)), 'value_field' => $this->valueField, 'output' => $this->outputName,
                    'target_level' => $this->targetLevel ?: null],
            ];
        }
        if (filled($this->secondOutputName)) {
            $steps[] = ['type' => 'aggregate', 'input' => $this->secondInputName ?: $this->outputName,
                'group_by' => array_map('trim', explode(',', $this->secondGroupBy)), 'value_field' => $this->secondValueField, 'output' => $this->secondOutputName];
        }
        $exchange = [];
        if (filled($this->exchangeContract)) {
            $contract = json_decode($this->exchangeContract, true);
            if (! is_array($contract)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['exchangeContract' => 'Enter a valid JSON admission contract.']);
            }
            $exchange = $contract;
        }
        $workflow = $this->processing->configure(auth()->user(), [
            'name' => $this->name,
            'inputs' => $inputs,
            'steps' => $steps,
            'outputs' => array_map('trim', explode(',', $this->selectedOutputs)),
            'exchange' => $exchange,
        ]);
        $this->workflowId = $workflow->id;
        $this->message = 'Workflow version saved. It will not run until a user starts it.';
        unset($this->workflows);
    }

    public function execute(): void
    {
        $workflow = ProcessingWorkflow::findOrFail($this->workflowId);
        $run = $this->processing->execute(auth()->user(), $workflow, $this->bindings);
        $this->runId = $run->id;
        $this->message = $run->status === 'SUCCEEDED' ? 'Processing completed. Eligible contracted outputs are admitted to Data Exchange; review-required outputs remain in this run.' : 'Processing failed. Review the findings below.';
        unset($this->runs, $this->selectedRun);
    }

    public function render(): mixed
    {
        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data Processing', 'url' => route('processing.workflows.index')], ['label' => $this->selectedRun ? 'Run detail' : 'Workflows']]" />
    <x-layout.page-header eyebrow="Data Processing" title="Processing workflows" description="Run a manager-configured transformation on exact Warehouse versions. Collection never starts processing." />
    @if ($message)<x-ui.alert :variant="$this->selectedRun?->status === 'FAILED' ? 'danger' : 'success'" title="Processing status">{{ $message }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert variant="danger" title="Action needs attention"><ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif

    @if (auth()->user()->hasPermissionTo('manage:ingestion-pipelines'))
        <x-ui.panel title="Configure a budget workflow" description="Create a new immutable version. Name a Warehouse input, bind its default version and select the aggregated output.">
            <form wire:submit="configure" class="grid gap-4 sm:grid-cols-2">
                <x-ui.input id="processing-name" label="Workflow name" wire:model="name" required />
                <x-ui.input id="processing-input" label="Input requirement name" wire:model="inputName" required />
                <x-ui.input id="processing-default" label="Default Warehouse version ID (optional)" type="number" min="1" wire:model="defaultVersionId" />
                <x-ui.input id="processing-second-input" label="Second input name (optional)" wire:model="secondInputName" />
                <x-ui.input id="processing-second-default" label="Second default version ID (optional)" type="number" min="1" wire:model="secondDefaultVersionId" />
                <x-ui.checkbox id="processing-combine" label="Combine compatible input rows before aggregating" wire:model="combineInputs" hint="Requires a second named input. Both datasets must have the same fields." />
                <x-ui.input id="processing-group" label="Group by fields (comma-separated)" wire:model="groupBy" required />
                <x-ui.input id="processing-value" label="Numeric value field" wire:model="valueField" required />
                <x-ui.select id="processing-target" label="Geographic rollup (optional)" wire:model="targetLevel" hint="Include geography among the group fields to roll up to an ancestor level."><option value="">None</option>@foreach (\App\Enums\GeographyLevel::cases() as $level)<option value="{{ $level->value }}">{{ str($level->value)->lower()->headline() }}</option>@endforeach</x-ui.select>
                <x-ui.input id="processing-output" label="First step output name" wire:model="outputName" required />
                <x-ui.input id="processing-second-output" label="Second step output name (optional)" wire:model="secondOutputName" hint="If a second input is named, aggregate it; otherwise aggregate the first step's output." />
                <x-ui.input id="processing-second-group" label="Second step group fields" wire:model="secondGroupBy" />
                <x-ui.input id="processing-second-value" label="Second step numeric field" wire:model="secondValueField" />
                <x-ui.input id="processing-selected" label="Selected output names (comma-separated)" wire:model="selectedOutputs" required hint="Intermediate step results remain inspectable but are not selected for future Exchange submission." />
                <div class="sm:col-span-2"><x-ui.textarea id="processing-exchange-contract" label="Exchange admission contracts by selected output (JSON, optional)" wire:model="exchangeContract" hint='Key each contract by its selected output name. Declare name, coverage, requires_review and fields with name, type, meaning and optional unit. Example: {"totals":{"name":"Budget totals","coverage":"2024","requires_review":false,"fields":[{"name":"department","type":"string","meaning":"Department"},{"name":"amount","type":"decimal","meaning":"Budget allocation","unit":"ETB"}]}}' /></div>
                <div class="sm:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="configure"><span wire:loading.remove wire:target="configure">Save workflow version</span><span wire:loading wire:target="configure">Saving...</span></x-ui.button></div>
            </form>
        </x-ui.panel>
    @else
        <x-ui.alert variant="info" title="Configuration is manager-only">You can execute configured workflows, but cannot create or change them.</x-ui.alert>
    @endif

    <x-ui.panel title="Execute a workflow" description="Choose a recipe and explicitly start a new run. Bound versions are pinned and existing runs are never changed.">
        @if ($this->workflows->isEmpty())
            <x-ui.empty-state title="No configured workflows" description="Ask a manager to configure a processing workflow before execution." icon="sources" />
        @else
            <form wire:submit="execute" class="space-y-4">
                <x-ui.select id="processing-workflow" label="Workflow version" wire:model.live="workflowId" required>
                    <option value="">Select a workflow</option>
                    @foreach ($this->workflows as $workflow)<option value="{{ $workflow->id }}">{{ $workflow->name }} · v{{ $workflow->version }}</option>@endforeach
                </x-ui.select>
                @php($selected = $this->workflows->firstWhere('id', $workflowId))
                @foreach ($selected?->inputs ?? [] as $input)
                    <x-ui.input id="binding-{{ $input['name'] }}" label="{{ $input['name'] }} Warehouse version ID" type="number" min="1" wire:model="bindings.{{ $input['name'] }}" :placeholder="isset($input['default_version_id']) ? 'Default: '.$input['default_version_id'] : 'Required'" />
                @endforeach
                @if ($selected)<p class="text-sm text-muted">Selected outputs: {{ implode(', ', $selected->outputs) }}. Contracted passing outputs enter Exchange unless separate review is required.</p>@endif
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="execute"><span wire:loading.remove wire:target="execute">Run processing</span><span wire:loading wire:target="execute">Processing...</span></x-ui.button>
            </form>
        @endif
    </x-ui.panel>

    @if ($this->selectedRun)
        @php($run = $this->selectedRun)
        <x-ui.panel :title="'Run #'.$run->id" description="Pinned inputs, processor versions, findings, intermediate and selected results remain inspectable here.">
            <x-ui.badge :variant="$run->status === 'SUCCEEDED' ? 'success' : 'danger'">{{ str($run->status)->lower()->headline() }}</x-ui.badge>
            <p class="mt-3 text-sm text-muted">Workflow: {{ $run->configuration['name'] }} · v{{ $run->configuration['version'] }} · Started {{ $run->created_at->format('Y-m-d H:i') }}</p>
            @foreach ($run->inputs as $name => $input)
                <p class="mt-2 break-all text-xs text-muted">{{ $name }}: Warehouse version #{{ $input['version_id'] }} · SHA-256 {{ $input['checksum'] }}</p>
            @endforeach
            <p class="mt-2 text-xs text-muted">Processor versions: {{ json_encode($run->processor_versions) }} · Parameters: {{ json_encode($run->parameters) }}</p>
            @if ($run->status === 'SUCCEEDED' && auth()->user()->can('view:exchange-datasets'))<x-ui.button variant="secondary" :href="route('exchange.datasets.index')">Browse Data Exchange</x-ui.button>@endif
            @foreach ($run->findings as $field => $messages)
                <x-ui.alert variant="danger" :title="str($field)->headline()">{{ implode(' ', $messages) }}</x-ui.alert>
            @endforeach
            @foreach ($run->results as $name => $rows)
                <section class="mt-5 space-y-3" aria-label="{{ $name }} results">
                    <h2 class="text-sm font-semibold text-foreground">{{ $name }} @if (in_array($name, $run->configuration['outputs'], true)) · Selected output @else · Intermediate/input @endif</h2>
                    @foreach ($rows as $row)
                        <dl class="grid gap-2 rounded border border-border bg-surface-muted p-3 text-sm sm:grid-cols-2 lg:grid-cols-3" wire:key="result-{{ $run->id }}-{{ $name }}-{{ $loop->index }}">
                            @foreach ($row['data'] as $field => $value)<div class="min-w-0"><dt class="text-xs font-semibold text-muted">{{ $field }}</dt><dd class="break-words text-foreground">{{ is_scalar($value) ? $value : json_encode($value) }}</dd></div>@endforeach
                            <div class="min-w-0"><dt class="text-xs font-semibold text-muted">Source lineage</dt><dd class="break-words text-foreground">{{ json_encode($row['lineage']) }}</dd></div>
                        </dl>
                    @endforeach
                </section>
            @endforeach
        </x-ui.panel>
    @endif
    <x-ui.panel title="Your processing runs">
        @if ($this->runs->isEmpty())<x-ui.empty-state title="No runs yet" description="Start a configured workflow to see its results and findings here." icon="sources" />
        @else <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach ($this->runs as $entry)
            <a href="{{ route('processing.runs.show', $entry->id) }}" wire:key="processing-run-{{ $entry->id }}" class="block rounded border border-border bg-surface p-4 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Run #{{ $entry->id }} · {{ str($entry->status)->lower()->headline() }}</a>
        @endforeach</div>@endif
    </x-ui.panel>
</div>

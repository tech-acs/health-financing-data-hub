<?php

use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Enums\GeographyLevel;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Processing\ProcessingMappingService;
use App\Services\Exchange\ExchangeDatasetService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $name = '';
    public string $inputName = 'budget';
    public ?int $defaultVersionId = null;
    public string $secondInputName = '';
    public ?int $secondDefaultVersionId = null;
    public string $inputSource = 'warehouse';
    public string $secondInputSource = 'warehouse';
    public string $inputRequirements = '';
    public string $secondInputRequirements = '';
    public string $additionalInputs = '';
    public string $workflowSteps = '';
    public bool $joinInputs = false;
    public string $joinLeftField = 'organization_id';
    public string $joinRightField = 'organization_id';
    public string $joinKeyMeaning = '';
    public string $joinSelections = '';
    public bool $combineInputs = false;
    public string $groupBy = 'department';
    public string $valueField = 'amount';
    public string $targetLevel = '';
    public bool $multiLevelRollup = false;
    public array $rollupLevels = [];
    public string $geographyField = 'geography';
    public string $outputName = 'totals';
    public string $secondOutputName = '';
    public string $secondGroupBy = 'department';
    public string $secondValueField = 'amount';
    public string $selectedOutputs = 'totals';
    public string $exchangeContract = '';
    public string $mappingName = '';
    public string $mappingFields = '';
    public ?int $mappingId = null;
    public bool $useMapping = false;
    public ?int $workflowId = null;
    public array $bindings = [];
    public ?int $runId = null;
    public ?string $message = null;

    private ProcessingWorkflowService $processing;
    private ProcessingMappingService $mappings;
    private ExchangeDatasetService $exchange;

    public function boot(ProcessingWorkflowService $processing, ProcessingMappingService $mappings, ExchangeDatasetService $exchange): void
    {
        $this->processing = $processing;
        $this->mappings = $mappings;
        $this->exchange = $exchange;
    }

    public function mount(?int $run = null): void
    {
        $this->runId = $run;
    }

    public function updatedJoinInputs(bool $enabled): void
    {
        if ($enabled) {
            $this->combineInputs = false;
            $this->useMapping = false;
            $this->selectedOutputs = $this->outputName;
        }
    }

    public function updatedOutputName(string $name): void
    {
        if ($this->joinInputs) {
            $this->selectedOutputs = $name;
        }
    }

    public function updatedMultiLevelRollup(bool $enabled): void
    {
        if ($enabled && $this->groupBy === 'department') {
            $this->groupBy = '';
        }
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
    public function mappingVersions()
    {
        return $this->mappings->mappings(auth()->user());
    }

    public function saveMapping(): void
    {
        $fields = json_decode($this->mappingFields, true);
        if (! is_array($fields)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['mappingFields' => 'Enter a JSON list of mapped fields.']);
        }
        $mapping = $this->mappings->configure(auth()->user(), ['name' => $this->mappingName, 'fields' => $fields]);
        $this->mappingId = $mapping->id;
        $this->message = 'Mapping version saved. Existing workflows and runs remain unchanged.';
        unset($this->mappingVersions);
    }

    #[Computed]
    public function selectedRun(): ?ProcessingRun
    {
        return $this->runId === null ? null : $this->processing->viewRun(auth()->user(), ProcessingRun::findOrFail($this->runId));
    }

    public function configure(): void
    {
        if ($this->multiLevelRollup) {
            $this->validate([
                'rollupLevels' => ['required', 'array', 'min:1', 'max:5'],
                'rollupLevels.*' => ['required', 'distinct', Rule::enum(GeographyLevel::class)],
                'geographyField' => ['required', 'string', 'max:100'],
            ]);
            if ($this->joinInputs || $this->combineInputs || $this->useMapping || filled($this->workflowSteps) || filled($this->secondOutputName)
                || filled($this->secondInputName) || filled($this->additionalInputs)) {
                throw ValidationException::withMessages(['rollupLevels' => 'This roll-up uses one lake input. Switch off multi-level roll-up and clear the saved second input, mapping, or advanced steps before trying again.']);
            }
        }
        $requirements = function (string $json): array {
            $fields = $json === '' ? [] : json_decode($json, true);
            if (! is_array($fields) || ! array_is_list($fields)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['inputRequirements' => 'Enter a JSON list of required fields.']);
            }

            return $fields;
        };
        $inputs = [['name' => $this->inputName, 'source' => $this->inputSource, 'required_fields' => $requirements($this->inputRequirements), 'default_version_id' => $this->defaultVersionId]];
        if (filled($this->secondInputName)) {
            $inputs[] = ['name' => $this->secondInputName, 'source' => $this->secondInputSource, 'required_fields' => $requirements($this->secondInputRequirements), 'default_version_id' => $this->secondDefaultVersionId];
        }
        if (filled($this->additionalInputs)) {
            $extra = json_decode($this->additionalInputs, true);
            if (! is_array($extra) || ! array_is_list($extra)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['additionalInputs' => 'Enter a JSON list of additional named inputs.']);
            }
            array_push($inputs, ...$extra);
        }
        $steps = [['type' => 'aggregate', 'input' => $this->inputName, 'group_by' => array_map('trim', explode(',', $this->groupBy)), 'value_field' => $this->valueField, 'output' => $this->outputName,
            'target_level' => $this->targetLevel ?: null]];
        if ($this->useMapping) {
            $steps = [['type' => 'map', 'input' => $this->inputName, 'output' => $this->outputName, 'mapping_id' => $this->mappingId]];
        }
        if ($this->combineInputs && ! $this->useMapping) {
            $steps = [
                ['type' => 'union', 'input' => $this->inputName, 'with' => $this->secondInputName, 'output' => 'combined_inputs'],
                ['type' => 'aggregate', 'input' => 'combined_inputs', 'group_by' => array_map('trim', explode(',', $this->groupBy)), 'value_field' => $this->valueField, 'output' => $this->outputName,
                    'target_level' => $this->targetLevel ?: null],
            ];
        }
        if ($this->joinInputs && ! $this->useMapping) {
            $selections = json_decode($this->joinSelections, true);
            if (! is_array($selections) || ! array_is_list($selections)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['joinSelections' => 'Enter a JSON list of reference fields to select.']);
            }
            $steps = [['type' => 'join', 'input' => $this->inputName, 'with' => $this->secondInputName,
                'left_field' => $this->joinLeftField, 'right_field' => $this->joinRightField, 'key_meaning' => $this->joinKeyMeaning, 'select' => $selections, 'output' => $this->outputName]];
        }
        if (filled($this->secondOutputName) && ! $this->useMapping) {
            $steps[] = ['type' => 'aggregate', 'input' => $this->secondInputName ?: $this->outputName,
                'group_by' => array_map('trim', explode(',', $this->secondGroupBy)), 'value_field' => $this->secondValueField, 'output' => $this->secondOutputName];
        }
        if (filled($this->workflowSteps)) {
            $customSteps = json_decode($this->workflowSteps, true);
            if (! is_array($customSteps) || ! array_is_list($customSteps)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['workflowSteps' => 'Enter a JSON list of ordered processing steps.']);
            }
            $steps = $customSteps;
        }
        $selectedOutputs = array_map('trim', explode(',', $this->selectedOutputs));
        if ($this->multiLevelRollup) {
            $groupFields = array_values(array_filter(array_map('trim', explode(',', $this->groupBy)), fn (string $field): bool => $field !== ''));
            $steps = [];
            $selectedOutputs = [];
            foreach (GeographyLevel::cases() as $level) {
                if (! in_array($level->value, $this->rollupLevels, true)) {
                    continue;
                }
                $output = $this->outputName.'_'.$level->value;
                $steps[] = ['type' => 'aggregate', 'input' => $this->inputName, 'group_by' => ['geography', ...$groupFields],
                    'value_field' => $this->valueField, 'geography_field' => trim($this->geographyField),
                    'target_level' => $level->value, 'output' => $output];
                $selectedOutputs[] = $output;
            }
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
            'outputs' => $selectedOutputs,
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
        $this->message = $run->status === 'SUCCEEDED' ? 'Processing completed. Eligible contracted outputs are admitted to the data warehouse; review-required outputs remain in this run.' : 'Processing failed. Review the findings below.';
        unset($this->runs, $this->selectedRun);
    }

    #[Computed]
    public function resolvedInputs(): array
    {
        $workflow = $this->workflows->firstWhere('id', $this->workflowId);
        if ($workflow === null) {
            return [];
        }
        $bindings = array_filter(array_intersect_key($this->bindings, array_flip(array_column($workflow->inputs, 'name'))), fn ($id) => $id !== '' && $id !== null);

        return $this->processing->resolveInputs(auth()->user(), $workflow, $bindings);
    }

    public function render(): mixed
    {
        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data Processing', 'url' => route('processing.workflows.index')], ['label' => $this->selectedRun ? 'Run detail' : 'Workflows']]" />
    <x-layout.page-header eyebrow="Data processing" title="Processing workflows" description="Run a manager-configured transformation on pinned, grant-backed data lake versions. Collection never starts processing." />
    <x-ui.alert variant="info" title="Private uploads">For privately collected lake versions, use <a class="underline" href="{{ route('processing.pipelines.index') }}" wire:navigate>Built-in pipelines</a>.</x-ui.alert>
    @if ($message)<x-ui.alert :variant="$this->selectedRun?->status === 'FAILED' ? 'danger' : 'success'" title="Processing status">{{ $message }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert variant="danger" title="Action needs attention"><ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif

    @if (auth()->user()->hasPermissionTo('manage:ingestion-pipelines'))
        <x-ui.panel title="Versioned field mappings" description="Map source columns to dataset fields, with optional value replacements. Existing versions and runs remain unchanged.">
            <form wire:submit="saveMapping" class="grid gap-4 sm:grid-cols-2">
                <x-ui.input id="mapping-name" label="Mapping name" wire:model="mappingName" required />
                <div class="sm:col-span-2"><x-ui.textarea id="mapping-fields" label="Field rules (JSON list)" wire:model="mappingFields" required hint='Example: [{"source":"Org ID","target":"organization_id","required":true},{"source":"Kind","target":"category","required":true,"replacements":{"HC":"Health centre"}}]. To change a field meaning, declare source_meaning, target_meaning and a meaning_resolution rationale on its mapping rule.' /></div>
                <div class="sm:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="saveMapping"><span wire:loading.remove wire:target="saveMapping">Save mapping version</span><span wire:loading wire:target="saveMapping">Saving...</span></x-ui.button></div>
            </form>
            @if ($this->mappingVersions->isEmpty())<x-ui.empty-state title="No mappings yet" description="Save a field mapping to use it in a workflow." icon="sources" />
            @else <ul class="mt-4 space-y-2 text-sm text-muted">@foreach ($this->mappingVersions as $mapping)<li wire:key="mapping-{{ $mapping->id }}">{{ $mapping->name }} · v{{ $mapping->version }} · #{{ $mapping->id }}</li>@endforeach</ul>@endif
        </x-ui.panel>
        <x-ui.panel title="Configure a processing workflow" description="Create an immutable version with named data lake requirements. Choose aggregation, mapping, union or an explicit join; only selected outputs enter warehouse admission.">
            <form wire:submit="configure" class="grid gap-4 sm:grid-cols-2">
                <x-ui.input id="processing-name" label="Workflow name" wire:model="name" required />
                <x-ui.input id="processing-input" label="Input requirement name" wire:model="inputName" required />
                <x-ui.select id="processing-input-source" label="First input source" wire:model="inputSource"><option value="warehouse">Data lake</option></x-ui.select>
                <x-ui.input id="processing-default" label="Default first input version ID (optional)" type="number" min="1" wire:model="defaultVersionId" />
                <div class="sm:col-span-2"><x-ui.textarea id="processing-requirements" label="First input required fields (JSON list, optional)" wire:model="inputRequirements" hint='Example: [{"name":"amount","type":"decimal","meaning":"Budget allocation","unit":"thousands","currency":"ETB"}]. Meaning, unit and currency require an exact source description. To resolve a corrected field that no longer has a unit or currency, bind the corrected version and explicitly set that attribute to null.' /></div>
                @if (! $multiLevelRollup)
                    <x-ui.input id="processing-second-input" label="Second input name (optional)" wire:model="secondInputName" />
                    <x-ui.select id="processing-second-source" label="Second input source" wire:model="secondInputSource"><option value="warehouse">Data lake</option></x-ui.select>
                    <x-ui.input id="processing-second-default" label="Second default version ID (optional)" type="number" min="1" wire:model="secondDefaultVersionId" />
                    <div class="sm:col-span-2"><x-ui.textarea id="processing-second-requirements" label="Second input required fields (JSON list, optional)" wire:model="secondInputRequirements" hint='Type, meaning and unit must match the source description when specified.' /></div>
                    <div class="sm:col-span-2"><x-ui.textarea id="processing-additional-inputs" label="Additional named inputs (JSON list, optional; up to five total)" wire:model="additionalInputs" hint='Example: [{"name":"other_reference","source":"warehouse","default_version_id":42,"required_fields":[{"name":"code","type":"string"}]}]. The source value warehouse identifies a Data lake version. Steps and selected outputs remain explicit.' /></div>
                @endif
                <x-ui.checkbox id="processing-multiple-levels" label="Roll up one lake dataset to multiple geography levels" wire:model.live="multiLevelRollup" />
                @if ($multiLevelRollup)
                    <div class="sm:col-span-2">
                        <p class="text-sm font-semibold text-foreground">Output geography levels</p>
                        <div class="mt-2 flex flex-wrap gap-4" role="group" aria-label="Output geography levels">
                            @foreach (GeographyLevel::cases() as $rollupLevel)
                                <x-ui.checkbox :label="str($rollupLevel->value)->headline()" :value="$rollupLevel->value" wire:model="rollupLevels" />
                            @endforeach
                        </div>
                        @error('rollupLevels')<p class="mt-1 text-sm text-danger" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <x-ui.input id="processing-geography-field" label="Source geography code column" wire:model="geographyField" required hint="Codes must exist in the active geography catalogue; the output column is named geography." />
                @endif
                @if (! $multiLevelRollup)
                <x-ui.checkbox id="processing-combine" label="Combine compatible input rows before aggregating" wire:model="combineInputs" hint="Requires a second named input. Both datasets must have the same fields." />
                <x-ui.checkbox id="processing-join" label="Join first input with second input explicitly" wire:model.live="joinInputs" hint="The reference key must be unique and every first-input row must match. No join runs until a user starts processing." />
                @if ($joinInputs)
                    <x-ui.input id="processing-left-key" label="First input join field" wire:model="joinLeftField" required />
                    <x-ui.input id="processing-right-key" label="Second input join field" wire:model="joinRightField" required />
                    <x-ui.input id="processing-key-meaning" label="Shared join key meaning" wire:model="joinKeyMeaning" required hint="Declare what both identifiers mean. Data lake meaning is a manager assertion." />
                    <div class="sm:col-span-2"><x-ui.textarea id="processing-join-select" label="Reference fields to add (JSON list)" wire:model="joinSelections" required hint='Example: [{"field":"organization_name","as":"provider_name"}]' /></div>
                @endif
                <x-ui.checkbox id="processing-use-mapping" label="Use a versioned mapping instead of aggregation" wire:model.live="useMapping" />
                @endif
                @if ($useMapping && ! $multiLevelRollup)
                    <x-ui.select id="processing-mapping" label="Mapping version" wire:model="mappingId" required><option value="">Select a mapping</option>@foreach ($this->mappingVersions as $mapping)<option value="{{ $mapping->id }}">{{ $mapping->name }} · v{{ $mapping->version }}</option>@endforeach</x-ui.select>
                @elseif (! $joinInputs || $multiLevelRollup)
                <x-ui.input id="processing-group" :label="$multiLevelRollup ? 'Other group fields (comma-separated, optional)' : 'Group by fields (comma-separated)'" wire:model="groupBy" :required="! $multiLevelRollup" hint="Keep dimensions such as period or category separate in each output." />
                <x-ui.input id="processing-value" label="Numeric value field" wire:model="valueField" required />
                @if (! $multiLevelRollup)
                <x-ui.select id="processing-target" label="Geographic rollup (optional)" wire:model="targetLevel" hint="Include geography among the group fields to roll up to an ancestor level."><option value="">None</option>@foreach (\App\Enums\GeographyLevel::cases() as $level)<option value="{{ $level->value }}">{{ str($level->value)->lower()->headline() }}</option>@endforeach</x-ui.select>
                @endif
                @endif
                @if (! $useMapping || $multiLevelRollup)
                <x-ui.input id="processing-output" :label="$multiLevelRollup ? 'Output name prefix' : 'First step output name'" wire:model.live="outputName" required :hint="$multiLevelRollup ? 'Each selected level is appended to this prefix, for example totals_region.' : null" />
                @if (! $multiLevelRollup)
                <x-ui.input id="processing-second-output" label="Second step output name (optional)" wire:model="secondOutputName" hint="If a second input is named, aggregate it; otherwise aggregate the first step's output." />
                <x-ui.input id="processing-second-group" label="Second step group fields" wire:model="secondGroupBy" />
                <x-ui.input id="processing-second-value" label="Second step numeric field" wire:model="secondValueField" />
                @endif
                @endif
                @if (! $multiLevelRollup)
                <div class="sm:col-span-2"><x-ui.textarea id="processing-steps" label="Ordered workflow steps (JSON list, optional advanced configuration)" wire:model="workflowSteps" hint='Overrides the controls above to combine three or more named inputs. Each join needs input, with, left_field, right_field, key_meaning, select and output. Select final outputs below.' /></div>
                <x-ui.input id="processing-selected" label="Selected output names (comma-separated)" wire:model="selectedOutputs" required hint="Intermediate step results remain inspectable but are not selected for future warehouse submission." />
                @else
                <p class="sm:col-span-2 text-sm text-muted">Each selected level produces a separately named output. Add a warehouse contract for each output to submit it as a separate candidate; review requirements apply independently.</p>
                @endif
                <div class="sm:col-span-2">
                    @if ($multiLevelRollup)
                        <x-ui.textarea id="processing-exchange-contract" label="Warehouse admission contracts by selected output (JSON, optional)" wire:model="exchangeContract" hint="Key each contract by its output name (such as totals_region), with a distinct dataset_key, name, coverage, requires_review, and fields (geography, selected dimensions, and value). Uncontracted outputs stay in the run and are not submitted." />
                    @else
                        <x-ui.textarea id="processing-exchange-contract" label="Warehouse admission contracts by selected output (JSON, optional)" wire:model="exchangeContract" hint='Set dataset_key to the stable identifier for this dataset across workflows and name changes. Set requires_review true for workflow-specific review; dataset governance may also require it. Neither setting controls execution or public publication. Example: {"totals":{"dataset_key":"budget-totals","name":"Budget totals","coverage":"2024","requires_review":true,"fields":[{"name":"department","type":"string","meaning":"Department"},{"name":"amount","type":"decimal","meaning":"Budget allocation","unit":"ETB"}]}}' />
                    @endif
                </div>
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
                    <x-ui.input id="binding-{{ $input['name'] }}" label="{{ $input['name'] }} {{ ($input['source'] ?? 'warehouse') === 'warehouse' ? 'Data lake' : 'Data warehouse' }} version ID" type="number" min="1" wire:model.live.debounce.400ms="bindings.{{ $input['name'] }}" :placeholder="isset($input['default_version_id']) ? 'Default: '.$input['default_version_id'] : 'Required'" />
                @endforeach
                @if ($selected)
                    <section aria-label="Resolved inputs" class="space-y-2"><h2 class="text-sm font-semibold text-foreground">Resolved inputs before execution</h2>
                        <div wire:loading wire:target="workflowId,bindings"><x-ui.skeleton class="h-12 w-full" /></div>
                        @foreach ($this->resolvedInputs as $name => $input)<p class="text-sm text-muted" wire:key="resolved-{{ $name }}">{{ $name }}: {{ $input['source'] === 'warehouse' ? 'Data lake' : 'Data warehouse' }} version {{ $input['version_id'] ? '#'.$input['version_id'] : 'not bound' }} · {{ $input['status'] }} · {{ $input['message'] }} @if (isset($input['checksum'])) · SHA-256 {{ $input['checksum'] }} @endif</p>@endforeach
                    </section>
                @endif
                @if ($selected)<p class="text-sm text-muted">Selected outputs: {{ implode(', ', $selected->outputs) }}. Contracted passing outputs enter the warehouse unless separate review is required.</p>@endif
                <x-ui.button type="submit" :disabled="! $selected || collect($this->resolvedInputs)->contains(fn ($input) => $input['status'] !== 'available')" wire:loading.attr="disabled" wire:target="execute"><span wire:loading.remove wire:target="execute">Run processing</span><span wire:loading wire:target="execute">Processing...</span></x-ui.button>
            </form>
        @endif
    </x-ui.panel>

    @if ($this->selectedRun)
        @php($run = $this->selectedRun)
        <x-ui.panel :title="'Run #'.$run->id" description="Pinned inputs, processor versions, findings, intermediate and selected results remain inspectable here.">
            @if ($run->audit_redacted)<x-ui.alert variant="warning" title="Source access changed">Run metadata is retained for audit. Result rows are hidden because current source access is restricted.</x-ui.alert>@endif
            <x-ui.badge :variant="$run->status === 'SUCCEEDED' ? 'success' : 'danger'">{{ str($run->status)->lower()->headline() }}</x-ui.badge>
            <p class="mt-3 text-sm text-muted">Workflow: {{ $run->configuration['name'] }} · v{{ $run->configuration['version'] }} · Started {{ $run->created_at->format('Y-m-d H:i') }}</p>
            @foreach ($run->inputs as $name => $input)
                <p class="mt-2 break-all text-xs text-muted">{{ $name }}: {{ ($input['source'] ?? 'warehouse') === 'warehouse' ? 'Data lake' : 'Data warehouse' }} version #{{ $input['version_id'] }} · SHA-256 {{ $input['checksum'] }}</p>
            @endforeach
            <p class="mt-2 text-xs text-muted">Processor versions: {{ json_encode($run->processor_versions) }} · Parameters: {{ json_encode($run->parameters) }}</p>
            @foreach ($run->configuration['steps'] as $step)
                @if ($step['type'] === 'map')<p class="mt-2 break-words text-xs text-muted">Mapping: {{ $step['mapping']['name'] }} · v{{ $step['mapping']['version'] }} · #{{ $step['mapping']['id'] }} · Rules: {{ json_encode($step['mapping']['fields']) }}</p>@endif
            @endforeach
            @if ($run->status === 'SUCCEEDED' && auth()->user()->can('view:exchange-datasets'))<x-ui.button variant="secondary" :href="route('exchange.datasets.index')">Browse data warehouse</x-ui.button>@endif
            @foreach ($run->findings as $field => $messages)
                <x-ui.alert variant="danger" :title="str($field)->headline()">{{ implode(' ', $messages) }}</x-ui.alert>
            @endforeach
            @if ($run->executed_by_user_id === auth()->id())
                @foreach ($this->exchange->runReviews(auth()->user(), $run) as $review)
                    <div class="mt-3" wire:key="run-review-{{ $review->id }}"><x-ui.badge :variant="match ($review->status) {'APPROVED' => 'success', 'REJECTED' => 'danger', default => 'warning'}">{{ $review->output_name }} · {{ str($review->status)->lower()->headline() }} review</x-ui.badge>
                        @foreach ($review->findings as $finding)<p class="mt-2 text-sm text-danger">{{ $finding }}</p>@endforeach
                        @if ($review->status === 'REJECTED')<p class="text-sm text-muted">Correct the configuration or source and start a new run for review.</p>@endif
                    </div>
                @endforeach
            @endif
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

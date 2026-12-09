<?php

use App\Enums\GeographyLevel;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Processing\ProcessingMappingService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $setupMode = 'aggregate';
    public bool $showAdmission = false;
    public string $name = '';
    public string $inputName = '';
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
    public string $joinLeftField = '';
    public string $joinRightField = '';
    public string $joinKeyMeaning = '';
    public string $joinField = '';
    public string $joinAs = '';
    public string $joinSelections = '';
    public bool $combineInputs = false;
    public string $groupBy = '';
    public string $valueField = '';
    public string $checkRequiredFields = '';
    public string $checkUniqueBy = '';
    public string $checkAllowedField = '';
    public string $checkAllowedValues = '';
    public string $checkSeverity = 'blocking';
    public string $conversionValueField = '';
    public string $conversionTargetField = '';
    public string $conversionSourceUnit = '';
    public string $conversionTargetUnit = '';
    public string $conversionFactor = '';
    public string $pdfColumns = '';
    public string $targetLevel = '';
    public bool $multiLevelRollup = false;
    public array $rollupLevels = [];
    public string $geographyField = '';
    public string $outputName = '';
    public string $secondOutputName = '';
    public string $secondGroupBy = '';
    public string $secondValueField = '';
    public string $selectedOutputs = '';
    public string $exchangeContract = '';
    public ?int $mappingId = null;
    public bool $useMapping = false;

    private ProcessingWorkflowService $processing;
    private ProcessingMappingService $mappings;

    public function boot(ProcessingWorkflowService $processing, ProcessingMappingService $mappings): void
    {
        $this->processing = $processing;
        $this->mappings = $mappings;
    }

    public function updatedJoinInputs(bool $enabled): void
    {
        if ($enabled) {
            $this->combineInputs = false;
            $this->useMapping = false;
            $this->selectedOutputs = $this->outputName;
        }
    }

    public function updatedSetupMode(string $mode): void
    {
        $this->validate(['setupMode' => ['required', Rule::in(['aggregate', 'mapping', 'union', 'append', 'join', 'check', 'convert_unit', 'extract_pdf', 'rollup', 'advanced'])]]);
        if (! in_array($mode, ['union', 'append', 'join', 'advanced'], true)) {
            $this->secondInputName = '';
            $this->secondDefaultVersionId = null;
            $this->secondInputRequirements = '';
        }
        if ($mode !== 'advanced') {
            $this->additionalInputs = '';
            $this->inputRequirements = '';
            $this->targetLevel = '';
        }
        $this->useMapping = $mode === 'mapping';
        $this->combineInputs = $mode === 'append';
        $this->joinInputs = $mode === 'join';
        $this->multiLevelRollup = $mode === 'rollup';
        $this->workflowSteps = '';
        $this->secondOutputName = '';
        $this->selectedOutputs = $this->outputName;
    }

    public function updatedShowAdmission(bool $enabled): void
    {
        if (! $enabled) {
            $this->exchangeContract = '';
        }
    }

    public function updatedOutputName(string $name): void
    {
        if (! $this->multiLevelRollup && $this->setupMode !== 'advanced') {
            $this->selectedOutputs = $name;
        }
    }

    public function updatedMultiLevelRollup(bool $enabled): void
    {
        if ($enabled) {
            $this->secondInputName = '';
            $this->secondDefaultVersionId = null;
            $this->secondInputRequirements = '';
            $this->additionalInputs = '';
            $this->joinInputs = false;
            $this->combineInputs = false;
            $this->useMapping = false;
            $this->workflowSteps = '';
            $this->secondOutputName = '';
        }
    }

    #[Computed]
    public function mappingVersions()
    {
        return $this->mappings->mappings(auth()->user());
    }

    #[Computed]
    public function lakeVersions(): \Illuminate\Support\Collection
    {
        return app(WarehouseCollectionService::class)->catalogue(auth()->user())
            ->filter(fn ($version): bool => in_array($version->format, $this->setupMode === 'extract_pdf'
                ? ['PDF'] : ($this->setupMode === 'advanced' ? ['CSV', 'JSON', 'XLSX', 'PDF'] : ['CSV', 'JSON', 'XLSX']), true)
                && in_array($version->status, ['READY', 'PRESERVED'], true)
                && $version->source_authorization_grant_id !== null)->values();
    }

    public function configure(): void
    {
        abort_unless(auth()->user()->can('manage:ingestion-pipelines'), 403);
        $this->validate([
            'setupMode' => ['required', Rule::in(['aggregate', 'mapping', 'union', 'append', 'join', 'check', 'convert_unit', 'extract_pdf', 'rollup', 'advanced'])],
            'name' => ['required', 'string', 'max:255'],
            'inputName' => ['required', 'alpha_dash', 'max:50'],
            'outputName' => [filled($this->workflowSteps) ? 'nullable' : 'required', 'alpha_dash', 'max:50'],
        ]);
        if (in_array($this->setupMode, ['union', 'append', 'join'], true)) {
            $this->validate(['secondInputName' => ['required', 'alpha_dash', 'different:inputName', 'max:50']]);
        }
        if ($this->setupMode === 'join') {
            $this->validate([
                'joinLeftField' => ['required', 'string', 'max:100'],
                'joinRightField' => ['required', 'string', 'max:100'],
                'joinKeyMeaning' => ['required', 'string', 'max:500'],
                'joinField' => ['required', 'string', 'max:100'],
                'joinAs' => ['nullable', 'string', 'max:100'],
            ]);
        }
        if ($this->setupMode === 'check') {
            $this->validate([
                'checkRequiredFields' => ['string', 'max:2000'],
                'checkUniqueBy' => ['string', 'max:500'],
                'checkAllowedField' => ['required_with:checkAllowedValues', 'string', 'max:100'],
                'checkAllowedValues' => ['required_with:checkAllowedField', 'string', 'max:2000'],
                'checkSeverity' => ['required', Rule::in(['warning', 'blocking'])],
            ]);
        }
        if ($this->setupMode === 'convert_unit') {
            $this->validate([
                'conversionValueField' => ['required', 'string', 'max:100'],
                'conversionTargetField' => ['required', 'string', 'max:100', 'different:conversionValueField'],
                'conversionSourceUnit' => ['required', 'string', 'max:100', 'different:conversionTargetUnit'],
                'conversionTargetUnit' => ['required', 'string', 'max:100'],
                'conversionFactor' => ['required', 'string', 'max:60', 'regex:/^\d+(?:\.\d+)?$/'],
            ]);
        }
        if ($this->setupMode === 'extract_pdf') {
            $this->validate([
                'pdfColumns' => ['required', 'string', 'max:2000'],
            ]);
        }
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
        if ($this->setupMode === 'union') {
            $steps = [['type' => 'union', 'input' => $this->inputName, 'with' => $this->secondInputName, 'output' => $this->outputName]];
        }
        if ($this->setupMode === 'check') {
            $split = fn (string $values): array => array_values(array_filter(array_map('trim', explode(',', $values)), fn (string $value): bool => $value !== ''));
            $steps = [['type' => 'check', 'input' => $this->inputName, 'output' => $this->outputName,
                'required_fields' => $split($this->checkRequiredFields), 'unique_by' => $split($this->checkUniqueBy),
                'severity' => $this->checkSeverity]];
            if (filled($this->checkAllowedField)) {
                $steps[0]['allowed_field'] = trim($this->checkAllowedField);
                $steps[0]['allowed_values'] = $split($this->checkAllowedValues);
            }
        }
        if ($this->setupMode === 'convert_unit') {
            $steps = [['type' => 'convert_unit', 'input' => $this->inputName, 'output' => $this->outputName,
                'value_field' => trim($this->conversionValueField), 'target_field' => trim($this->conversionTargetField),
                'source_unit' => trim($this->conversionSourceUnit), 'target_unit' => trim($this->conversionTargetUnit),
                'factor' => $this->conversionFactor]];
        }
        if ($this->setupMode === 'extract_pdf') {
            $steps = [['type' => 'extract_pdf', 'input' => $this->inputName, 'output' => $this->outputName,
                'detection' => 'auto', 'columns' => array_map('trim', explode(',', $this->pdfColumns))]];
        }
        if ($this->combineInputs && ! $this->useMapping) {
            $steps = [
                ['type' => 'union', 'input' => $this->inputName, 'with' => $this->secondInputName, 'output' => 'combined_inputs'],
                ['type' => 'aggregate', 'input' => 'combined_inputs', 'group_by' => array_map('trim', explode(',', $this->groupBy)), 'value_field' => $this->valueField, 'output' => $this->outputName,
                    'target_level' => $this->targetLevel ?: null],
            ];
        }
        if ($this->joinInputs && ! $this->useMapping) {
            $selections = $this->setupMode === 'join'
                ? [['field' => $this->joinField, 'as' => $this->joinAs ?: $this->joinField]]
                : json_decode($this->joinSelections, true);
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
        $this->processing->configure(auth()->user(), [
            'name' => $this->name,
            'inputs' => $inputs,
            'steps' => $steps,
            'outputs' => $selectedOutputs,
            'exchange' => $exchange,
        ]);
        $this->redirectRoute('processing.workflows.index');
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Custom workflows', 'url' => route('processing.workflows.index')], ['label' => 'New workflow']]" />
    <x-layout.page-header eyebrow="Data processing" title="New custom workflow" description="Create a versioned recipe with named Data lake inputs. Saving it does not start a run." />
    @if ($errors->any())<x-ui.alert variant="danger" title="Workflow needs attention"><ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    <x-ui.alert variant="info" title="Private uploads">For privately collected lake versions, use <a class="underline" href="{{ route('processing.pipelines.index') }}" wire:navigate>Built-in pipelines</a>.</x-ui.alert>
    <x-ui.panel title="Configure a processing workflow" description="Start with one clear operation. A saved version stays unchanged; starting a run is a separate action.">
        <form wire:submit="configure" class="grid gap-5 sm:grid-cols-2">
            <x-ui.select id="processing-mode" label="Type of workflow" wire:model.live="setupMode" class="sm:col-span-2" hint="Choose the operation first; only its relevant fields appear below.">
                <option value="aggregate">Total rows by group</option>
                <option value="mapping">Map fields using saved rules</option>
                <option value="union">Append rows (no totaling)</option>
                <option value="append">Append compatible rows, then total</option>
                <option value="join">Add columns by shared key</option>
                <option value="check">Check data without changing it</option>
                <option value="convert_unit">Convert a declared unit</option>
                <option value="extract_pdf">Extract table from text PDF</option>
                <option value="rollup">Roll up to geographic levels</option>
                <option value="advanced">Advanced: compose ordered steps</option>
            </x-ui.select>

            <div class="border-t border-border pt-4 sm:col-span-2">
                <h2 class="text-sm font-semibold text-foreground">1. Name and inputs</h2>
                <p class="mt-1 text-sm text-muted">Choose a preserved Data lake version now, or bind one when you start a run.</p>
            </div>
            <x-ui.input id="processing-name" label="Workflow name" wire:model="name" required />
            <x-ui.input id="processing-input" label="First input name" wire:model="inputName" required hint="For example, budget. This is an alias for the workflow, not the dataset's name." />
            <x-ui.select id="processing-default" label="Default first Data lake version (optional)" wire:model="defaultVersionId">
                <option value="">Choose at run time</option>
                @foreach ($this->lakeVersions as $version)
                    <option value="{{ $version->id }}">#{{ $version->id }} · {{ $version->edition->series->name }} · {{ $version->edition->coverage }} · v{{ $version->version_number }} · {{ $version->original_filename ?? $version->format }}</option>
                @endforeach
            </x-ui.select>
            @if ($setupMode === 'advanced')
                <x-ui.select id="processing-input-source" label="First input source" wire:model="inputSource"><option value="warehouse">Data lake</option></x-ui.select>
                <x-ui.textarea id="processing-requirements" label="First input required fields (JSON list, optional)" wire:model="inputRequirements" class="sm:col-span-2" hint='Example: [{"name":"amount","type":"decimal","meaning":"Budget allocation","unit":"ETB"}].' />
            @endif
            @if (in_array($setupMode, ['union', 'append', 'join', 'advanced'], true) && ! $multiLevelRollup)
                <x-ui.input id="processing-second-input" label="Second input name" wire:model="secondInputName" :required="$setupMode !== 'advanced'" />
                <x-ui.select id="processing-second-default" label="Default second Data lake version (optional)" wire:model="secondDefaultVersionId">
                    <option value="">Choose at run time</option>
                    @foreach ($this->lakeVersions as $version)
                        <option value="{{ $version->id }}">#{{ $version->id }} · {{ $version->edition->series->name }} · {{ $version->edition->coverage }} · v{{ $version->version_number }} · {{ $version->original_filename ?? $version->format }}</option>
                    @endforeach
                </x-ui.select>
            @endif
            @if ($setupMode === 'advanced' && ! $multiLevelRollup)
                <x-ui.select id="processing-second-source" label="Second input source" wire:model="secondInputSource"><option value="warehouse">Data lake</option></x-ui.select>
                <x-ui.textarea id="processing-second-requirements" label="Second input required fields (JSON list, optional)" wire:model="secondInputRequirements" class="sm:col-span-2" hint="Type, meaning and unit must match the source description when specified." />
                <x-ui.textarea id="processing-additional-inputs" label="Additional named inputs (JSON list, optional; up to five total)" wire:model="additionalInputs" class="sm:col-span-2" hint='Example: [{"name":"reference","source":"warehouse","default_version_id":42}].' />
            @endif

            <div class="border-t border-border pt-4 sm:col-span-2">
                <h2 class="text-sm font-semibold text-foreground">2. Set up the operation</h2>
                <p class="mt-1 text-sm text-muted">Only selected outputs with a warehouse contract are submitted for admission.</p>
            </div>
            @if ($setupMode === 'advanced')
                <x-ui.checkbox id="processing-multiple-levels" label="Roll up one lake dataset to multiple geography levels" wire:model.live="multiLevelRollup" />
                @if (! $multiLevelRollup)
                    <x-ui.checkbox id="processing-combine" label="Append compatible rows before aggregating" wire:model="combineInputs" />
                    <x-ui.checkbox id="processing-join" label="Join first input with second input" wire:model.live="joinInputs" />
                    <x-ui.checkbox id="processing-use-mapping" label="Use a versioned mapping instead of aggregation" wire:model.live="useMapping" />
                @endif
            @endif
            @if ($multiLevelRollup)
                <div class="sm:col-span-2">
                    <p class="text-sm font-semibold text-foreground">Output geography levels</p>
                    <div class="mt-2 flex flex-wrap gap-4" role="group" aria-label="Output geography levels">
                        @foreach (GeographyLevel::cases() as $rollupLevel)
                            <x-ui.checkbox :label="str($rollupLevel->value)->lower()->headline()" :value="$rollupLevel->value" wire:model="rollupLevels" />
                        @endforeach
                    </div>
                    @error('rollupLevels')<p class="mt-1 text-sm text-danger" role="alert">{{ $message }}</p>@enderror
                </div>
                <x-ui.input id="processing-geography-field" label="Source geography code column" wire:model="geographyField" required hint="For example, geography. Codes must exist in the active geography catalogue." />
            @endif
            @if ($joinInputs && ! $multiLevelRollup)
                <x-ui.input id="processing-left-key" label="First input join field" wire:model="joinLeftField" required hint="For example, organization_id." />
                <x-ui.input id="processing-right-key" label="Second input join field" wire:model="joinRightField" required hint="For example, organization_id." />
                <x-ui.input id="processing-key-meaning" label="Shared join key meaning" wire:model="joinKeyMeaning" required hint="Declare what both identifiers mean." />
                @if ($setupMode === 'join')
                    <x-ui.input id="processing-join-field" label="Column from second input to add" wire:model="joinField" required hint="For example, 2026. Every first-input row must match exactly one second-input row." />
                    <x-ui.input id="processing-join-as" label="Output column name (optional)" wire:model="joinAs" hint="Leave blank to keep the source column name." />
                @else
                    <x-ui.textarea id="processing-join-select" label="Reference fields to add (JSON list)" wire:model="joinSelections" required class="sm:col-span-2" hint='Example: [{"field":"organization_name","as":"provider_name"}]. The second input key must be unique and every first-input row must match.' />
                @endif
            @endif
            @if ($setupMode === 'check')
                <p class="sm:col-span-2 text-sm text-muted">Declare only checks you can justify. Rows and source lineage stay unchanged; duplicate keys are checked only when you supply the key fields. Findings are saved with the run for inspection.</p>
                <x-ui.input id="processing-check-required" label="Required-value fields (comma-separated, optional)" wire:model="checkRequiredFields" hint="Empty or missing values are reported. Use exact source field names." />
                <x-ui.input id="processing-check-key" label="Unique key fields (comma-separated, optional)" wire:model="checkUniqueBy" hint="Rows with the same values across all listed fields are reported; missing keys are reported separately." />
                <x-ui.input id="processing-check-allowed-field" label="Field with allowed values (optional)" wire:model="checkAllowedField" hint="For example, year. The allowed values must be explicitly declared." />
                <x-ui.input id="processing-check-allowed-values" label="Allowed values (comma-separated)" wire:model="checkAllowedValues" hint="Exact matches only; for example, 2025, 2026." />
                <x-ui.select id="processing-check-severity" label="If a check finds an issue" wire:model="checkSeverity">
                    <option value="blocking">Stop the run; do not queue for warehouse review</option>
                    <option value="warning">Keep the result and show findings to the reviewer</option>
                </x-ui.select>
            @endif
            @if ($setupMode === 'convert_unit')
                <p class="sm:col-span-2 text-sm text-muted">The selected lake version must describe the numeric source field with this exact unit. Multiply by an explicitly verified positive factor; this adds a new column and keeps source values and lineage. Currency conversion is not supported. Check the resulting values before submitting a warehouse contract.</p>
                <x-ui.input id="processing-conversion-source" label="Numeric source field" wire:model="conversionValueField" required hint="Exact source column name, for example amount." />
                <x-ui.input id="processing-conversion-target" label="New converted field" wire:model="conversionTargetField" required hint="Must not already exist in the source rows." />
                <x-ui.input id="processing-conversion-from" label="Source unit (from lake field description)" wire:model="conversionSourceUnit" required />
                <x-ui.input id="processing-conversion-to" label="Target unit" wire:model="conversionTargetUnit" required />
                <x-ui.input id="processing-conversion-factor" label="Multiply source value by" wire:model="conversionFactor" required hint="Positive decimal factor, for example 0.001. Verify the unit relationship independently." />
            @endif
            @if ($setupMode === 'extract_pdf')
                <p class="sm:col-span-2 text-sm text-muted">Define the output structure here. Choose a PDF and up to 10 pages when starting a run; the app will find possible selectable-text tables for inspection. The run pauses for row verification. No OCR or inferred values.</p>
                <x-ui.input id="processing-pdf-columns" label="Output column names (comma-separated)" wire:model="pdfColumns" required hint="At least two columns. The source PDF must separate cells with a tab or two or more spaces." />
            @endif
            @if ($useMapping && ! $multiLevelRollup)
                <x-ui.select id="processing-mapping" label="Mapping version" wire:model="mappingId" required>
                    <option value="">Select a mapping</option>
                    @foreach ($this->mappingVersions as $mapping)
                        <option value="{{ $mapping->id }}">{{ $mapping->name }} · v{{ $mapping->version }}</option>
                    @endforeach
                </x-ui.select>
                <div class="flex items-end"><x-ui.button variant="secondary" :href="route('processing.workflows.mappings.index')">Manage field mappings</x-ui.button></div>
            @elseif (! in_array($setupMode, ['union', 'check', 'convert_unit', 'extract_pdf'], true) && (! $joinInputs || $multiLevelRollup))
                <x-ui.input id="processing-group" :label="$multiLevelRollup ? 'Other group fields (comma-separated, optional)' : 'Group by fields (comma-separated)'" wire:model="groupBy" :required="! $multiLevelRollup" hint="For example, department. Use the exact column name from your input." />
                <x-ui.input id="processing-value" label="Numeric value field" wire:model="valueField" required hint="For example, amount. Use the exact column name from your input." />
                @if ($setupMode === 'advanced' && ! $multiLevelRollup)
                    <x-ui.select id="processing-target" label="Geographic rollup (optional)" wire:model="targetLevel"><option value="">None</option>@foreach (GeographyLevel::cases() as $level)<option value="{{ $level->value }}">{{ str($level->value)->lower()->headline() }}</option>@endforeach</x-ui.select>
                @endif
            @endif
            <x-ui.input id="processing-output" :label="$multiLevelRollup ? 'Output name prefix' : 'Output name'" wire:model.live="outputName" :required="blank($workflowSteps)" :hint="$multiLevelRollup ? 'For example, totals. Each selected level is appended to this prefix.' : 'For example, totals. A working result stays in the run unless you add a warehouse contract below.'" />
            @if ($setupMode === 'advanced' && ! $multiLevelRollup)
                <x-ui.input id="processing-second-output" label="Second step output name (optional)" wire:model="secondOutputName" />
                <x-ui.input id="processing-second-group" label="Second step group fields" wire:model="secondGroupBy" />
                <x-ui.input id="processing-second-value" label="Second step numeric field" wire:model="secondValueField" />
                <x-ui.textarea id="processing-steps" label="Ordered workflow steps (JSON list, optional)" wire:model="workflowSteps" class="sm:col-span-2" hint="Overrides the controls above. Select final output names below." />
                <x-ui.input id="processing-selected" label="Selected output names (comma-separated)" wire:model="selectedOutputs" required hint="Intermediate results remain inspectable but are not selected for warehouse submission." />
            @endif
            @if ($multiLevelRollup)
                <p class="sm:col-span-2 text-sm text-muted">Each selected level produces its own output. Warehouse contracts apply separately.</p>
            @endif

            <div class="border-t border-border pt-4 sm:col-span-2">
                <h2 class="text-sm font-semibold text-foreground">3. Warehouse admission (optional)</h2>
                <p class="mt-1 text-sm text-muted">Without a contract, results stay in the run as working outputs; they are not admitted or published.</p>
            </div>
            @if ($setupMode !== 'advanced')
                <x-ui.checkbox id="processing-admission" label="Submit selected output for warehouse admission" wire:model.live="showAdmission" class="sm:col-span-2" />
            @endif
            @if ($setupMode === 'advanced' || $showAdmission)
                <x-ui.textarea id="processing-exchange-contract" label="Warehouse admission contracts by output (JSON)" wire:model="exchangeContract" class="sm:col-span-2" :required="$showAdmission" hint='Example: {"totals":{"dataset_key":"budget-totals","name":"Budget totals","coverage":"2024","fields":[{"name":"department","type":"string","meaning":"Department"},{"name":"amount","type":"decimal","meaning":"Budget allocation"}]}}. Contracted outputs are queued for approver review, not published.' />
            @endif
            <div class="border-t border-border pt-4 sm:col-span-2">
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="configure"><span wire:loading.remove wire:target="configure">Save workflow version</span><span wire:loading wire:target="configure">Saving...</span></x-ui.button>
            </div>
        </form>
    </x-ui.panel>
</div>

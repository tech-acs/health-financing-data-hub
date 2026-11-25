<?php

use App\Models\DataSource;
use App\Models\SourceIngestionPipeline;
use App\Services\Warehouse\SourceIngestionPipelineService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?int $dataSourceId = null;

    public string $view = 'index';

    public string $name = '';

    public string $description = '';

    public string $version = '';

    /** @var array<int, array{adapter_key: string, adapter_version: string, configuration: array<string, mixed>}> */
    public array $steps = [];

    public ?int $configuringStep = null;

    /** @var array<string, mixed> */
    public array $configurationDraft = [];

    public string $jsonDraft = '';

    public ?string $message = null;

    public ?int $pipelineId = null;

    public ?int $retiringPipelineId = null;

    public string $retirementReason = '';

    public function boot(SourceIngestionPipelineService $pipelineService): void
    {
        $this->pipelineService = $pipelineService;
    }

    public function mount(?SourceIngestionPipeline $pipeline = null): void
    {
        $this->dataSourceId = request()->integer('source') ?: null;
        $this->pipelineId = $pipeline?->id;
        $this->view = request()->routeIs('administration.ingestion-pipelines.create')
            ? 'create'
            : ($pipeline === null ? 'index' : 'show');
        if ($this->view === 'create' && $this->dataSourceId !== null) {
            $this->version = app(SourceIngestionPipelineService::class)->nextVersionForDataSource($this->dataSourceId);
        }
    }

    public function updatedDataSourceId(?int $dataSourceId): void
    {
        $this->version = $dataSourceId === null
            ? ''
            : app(SourceIngestionPipelineService::class)->nextVersionForDataSource($dataSourceId);
    }

    public function addStep(string $adapterKey): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        $descriptor = $this->pipelineService->descriptors()[$adapterKey] ?? null;
        if (! in_array($adapterKey, ['file_upload', 'api_pull', 'sftp_pickup'], true) || $descriptor === null || ! $descriptor['executable']) {
            $this->addError('steps', 'This step is not available for collection. Parsing and aggregation belong in Data Processing.');

            return;
        }

        $this->steps[] = [
            'adapter_key' => $adapterKey,
            'adapter_version' => $descriptor['version'],
            'configuration' => $this->pipelineService->defaultConfiguration($adapterKey),
        ];

        $position = array_key_last($this->steps);
        $hasRequiredUnconfiguredField = collect($descriptor['configuration'])
            ->contains(fn (array $field): bool => ($field['required'] ?? false) && ! array_key_exists('default', $field));
        if ($hasRequiredUnconfiguredField && $position !== null) {
            $this->configureStep($position);
        }
    }

    public function configureStep(int $position): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        if (! isset($this->steps[$position])) {
            $this->addError('steps', 'The selected adapter step no longer exists.');

            return;
        }

        $adapterKey = $this->steps[$position]['adapter_key'];
        $this->configuringStep = $position;
        $this->configurationDraft = $this->steps[$position]['configuration'] ?? [];
        $jsonField = collect($this->pipelineService->configurationSchema($adapterKey))->first(fn (array $field): bool => $field['type'] === 'json');
        $this->jsonDraft = json_encode($jsonField === null ? [] : ($this->configurationDraft[$jsonField['key']] ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->resetValidation();
        $this->dispatch('configuration-modal-opened', adapter: $adapterKey);
    }

    public function cancelConfiguration(): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        $this->configuringStep = null;
        $this->configurationDraft = [];
        $this->jsonDraft = '';
        $this->resetValidation();
    }

    public function applyConfiguration(): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        if ($this->configuringStep === null || ! isset($this->steps[$this->configuringStep])) {
            $this->addError('configuration', 'The selected adapter step no longer exists.');

            return;
        }

        $step = $this->steps[$this->configuringStep];
        $configuration = $this->configurationDraft;
        $schema = $this->pipelineService->configurationSchema($step['adapter_key']);
        $jsonField = collect($schema)->first(fn (array $field): bool => $field['type'] === 'json');
        if ($jsonField !== null) {
            $decoded = json_decode($this->jsonDraft, true);
            if (! is_array($decoded)) {
                $this->addError('jsonDraft', $jsonField['label'].' must be valid JSON containing an object.');

                return;
            }
            $configuration[$jsonField['key']] = $decoded;
        }

        try {
            $this->steps[$this->configuringStep]['configuration'] = $this->pipelineService->validateConfiguration($step['adapter_key'], $configuration);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError('configurationDraft.'.str_replace('.', '.', $field), $message);
                }
            }

            return;
        } catch (\InvalidArgumentException $exception) {
            $this->addError('configuration', $exception->getMessage());

            return;
        }

        $this->cancelConfiguration();
    }

    /** @param array<string, mixed> $adapter @param array<string, mixed> $configuration */
    public function configurationState(array $adapter, array $configuration): string
    {
        foreach ($adapter['configuration'] ?? [] as $field) {
            if (($field['required'] ?? false) && ! array_key_exists($field['key'], $configuration) && ! array_key_exists('default', $field)) {
                return 'Needs configuration';
            }
        }

        $defaults = $this->pipelineService->defaultConfiguration($adapter['key'] ?? '');

        return $configuration === $defaults ? 'Defaults' : 'Configured';
    }

    public function stageBadgeVariant(string $stage): string
    {
        return match ($stage) {
            'acquisition' => 'info',
            'decoding' => 'primary',
            'transformation' => 'warning',
            default => 'neutral',
        };
    }

    public function removeStep(int $position): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        unset($this->steps[$position]);
        $this->steps = array_values($this->steps);
    }

    public function moveStep(int $position, int $direction): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        $target = $position + $direction;
        if (! isset($this->steps[$position], $this->steps[$target])) {
            return;
        }

        [$this->steps[$position], $this->steps[$target]] = [$this->steps[$target], $this->steps[$position]];
    }

    public function createPipeline(SourceIngestionPipelineService $pipelineService): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        $this->resetValidation();
        $version = $this->dataSourceId === null
            ? $this->version
            : $pipelineService->nextVersionForDataSource($this->dataSourceId);
        $pipelineService->create(auth()->user(), [
            'data_source_id' => $this->dataSourceId,
            'name' => $this->name,
            'description' => $this->description,
            'version' => $version,
            'steps' => $this->steps,
        ]);

        $this->redirectRoute('administration.ingestion-pipelines', ['created' => '1']);
    }

    public function activatePipeline(int $pipelineId, SourceIngestionPipelineService $pipelineService): void
    {
        $pipeline = SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($pipelineId);
        $pipelineService->activate(auth()->user(), $pipeline);
        $this->message = 'Pipeline activated. Authorized collectors can select it for this source.';
    }

    public function openRetireModal(int $pipelineId): void
    {
        $pipeline = SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($pipelineId);

        $this->authorize('update', $pipeline);
        $this->retiringPipelineId = $pipeline->id;
        $this->retirementReason = '';
        $this->resetValidation();
    }

    public function cancelRetirement(): void
    {
        $this->retiringPipelineId = null;
        $this->retirementReason = '';
        $this->resetValidation();
    }

    public function retirePipeline(SourceIngestionPipelineService $pipelineService): void
    {
        $pipeline = SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($this->retiringPipelineId);

        $this->authorize('update', $pipeline);
        $this->validate([
            'retirementReason' => ['required', 'string', 'max:2000'],
        ]);

        $pipelineService->retire(auth()->user(), $pipeline, $this->retirementReason);
        $this->cancelRetirement();
        $this->message = 'Pipeline retired. It remains available for inspection and audit.';
    }

    #[Computed]
    public function viewingPipeline(): ?SourceIngestionPipeline
    {
        if ($this->pipelineId === null) {
            return null;
        }

        return SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->with('dataSource.provider', 'steps', 'creator', 'activator')
            ->findOrFail($this->pipelineId);
    }

    /** @param array<string, mixed> $field @param array<string, mixed> $configuration */
    public function configurationValue(array $field, array $configuration): string
    {
        if (! array_key_exists($field['key'], $configuration)) {
            return array_key_exists('default', $field)
                ? 'Default: '.$this->formatConfigurationValue($field['default'])
                : 'Not configured';
        }

        return $this->formatConfigurationValue($configuration[$field['key']]);
    }

    /** @param array<string, mixed> $field @param array<string, mixed> $configuration */
    public function configurationUsesDefault(array $field, array $configuration): bool
    {
        return array_key_exists('default', $field)
            && array_key_exists($field['key'], $configuration)
            && $configuration[$field['key']] === $field['default'];
    }

    /** @param array<string, mixed> $adapter @param array<string, mixed> $configuration @return array<string, mixed> */
    public function additionalConfiguration(array $adapter, array $configuration): array
    {
        $knownKeys = collect($adapter['configuration'] ?? [])->pluck('key')->all();

        return array_diff_key($configuration, array_flip($knownKeys));
    }

    private function formatConfigurationValue(mixed $value): string
    {
        if (is_array($value)) {
            return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
        }

        return is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value;
    }

    #[Computed]
    public function dataSources()
    {
        return DataSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->with('provider')
            ->latest()
            ->get();
    }

    #[Computed]
    public function pipelines()
    {
        return SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->with('dataSource.provider', 'steps')
            ->latest()
            ->get();
    }

    #[Computed]
    public function adapters(): array
    {
        $stageOrder = ['acquisition' => 1, 'decoding' => 2, 'transformation' => 3];

        return collect($this->pipelineService->descriptors())
            ->only(['file_upload', 'api_pull', 'sftp_pickup'])
            ->sortBy(fn (array $adapter): int => $stageOrder[$adapter['stage']] ?? 99)
            ->all();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceIngestionPipeline::class);

        return $this->view();
    }

    private SourceIngestionPipelineService $pipelineService;
}
?>

<div class="space-y-6">
        <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Sources & ingestion'], ['label' => 'Ingestion pipelines', 'url' => route('administration.ingestion-pipelines')], ...($view === 'create' ? [['label' => 'Create pipeline']] : []), ...($view === 'show' && $this->viewingPipeline ? [['label' => $this->viewingPipeline->name]] : [])]" />
    <x-layout.page-header eyebrow="System" title="Ingestion pipelines" description="Configure versioned collection pipelines for source systems. Activating a version retires the active version with the same name.">
        <x-slot name="actions">@if ($view === 'index')<x-ui.button :href="route('administration.ingestion-pipelines.create')"><x-ui.icon name="plus" size="4" /> Add pipeline</x-ui.button>@elseif ($view === 'show')<x-ui.button :href="route('administration.ingestion-pipelines')" variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to pipelines</x-ui.button>@else<x-ui.button :href="route('administration.ingestion-pipelines')" wire:navigate variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to pipelines</x-ui.button>@endif</x-slot>
    </x-layout.page-header>

    @if (request()->query('created'))<x-ui.alert variant="success" title="Pipeline draft created">The pipeline draft is ready for activation.</x-ui.alert>@endif
    @if ($message)<x-ui.alert variant="success">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary />

    @if ($view === 'show' && $this->viewingPipeline)
        @php($pipeline = $this->viewingPipeline)
        @php($pipelineStatus = $pipeline->status->value)
        <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(18rem,0.45fr)]">
            <x-ui.panel title="Pipeline definition" :description="$pipeline->description ?: 'No description recorded.'">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Pipeline</p><p class="mt-1 font-semibold text-foreground">{{ $pipeline->name }}</p><p class="mt-1 font-mono text-xs text-muted">{{ $pipeline->pipeline_id }}</p></div>
                    <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Status</p><p class="mt-1"><x-ui.badge :variant="$pipelineStatus === 'ACTIVE' ? 'success' : ($pipelineStatus === 'DRAFT' ? 'warning' : 'neutral')">{{ str($pipelineStatus)->lower()->headline() }}</x-ui.badge></p><p class="mt-1 text-xs text-muted">Version {{ $pipeline->version }}</p></div>
                    <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Source system</p><p class="mt-1 font-medium text-foreground">{{ $pipeline->dataSource?->name ?? 'Source system not recorded' }}</p><p class="mt-1 text-xs text-muted">{{ $pipeline->dataSource?->code ?? 'No source code' }} · {{ $pipeline->dataSource?->provider?->name ?? 'Provider not recorded' }}</p></div>
                    <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Created</p><p class="mt-1 text-sm text-foreground">{{ $pipeline->creator?->name ?? 'Unknown' }}</p><p class="mt-1 text-xs text-muted">{{ $pipeline->created_at?->toFormattedDateString() }}</p></div>
                    @if ($pipeline->activated_at)<div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Activated</p><p class="mt-1 text-sm text-foreground">{{ $pipeline->activator?->name ?? 'Unknown' }}</p><p class="mt-1 text-xs text-muted">{{ $pipeline->activated_at->toFormattedDateString() }}</p></div>@endif
                    @if ($pipeline->retired_at)<div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Retired</p><p class="mt-1 text-sm text-foreground">{{ $pipeline->retired_at->toFormattedDateString() }}</p><p class="mt-1 text-xs text-muted">{{ $pipeline->retirement_reason ?: 'No reason recorded' }}</p></div>@endif
                </div>
            </x-ui.panel>
            <x-ui.panel title="Lifecycle" description="Pipeline versions are retained for provenance and audit.">
                <div class="space-y-3 text-sm"><div class="flex items-center justify-between gap-3"><span class="text-muted">Execution</span><span class="font-medium text-foreground">{{ $pipelineStatus === 'ACTIVE' ? 'Available for new staging' : ($pipelineStatus === 'DRAFT' ? 'Not active' : 'Retained, not executable') }}</span></div><div class="flex items-center justify-between gap-3"><span class="text-muted">Steps</span><span class="font-medium text-foreground">{{ $pipeline->steps->count() }}</span></div><div class="flex items-center justify-between gap-3"><span class="text-muted">Version policy</span><span class="text-right font-medium text-foreground">Activation replaces the active version with the same name</span></div></div>
                @if ($pipelineStatus === 'ACTIVE')<x-ui.button class="mt-5 w-full" type="button" variant="danger" wire:click="openRetireModal({{ $pipeline->id }})">Retire pipeline</x-ui.button>@endif
            </x-ui.panel>
        </div>

        <x-ui.panel title="Ordered adapter steps" description="Each adapter runs in sequence. Configuration values are shown exactly as stored for this pipeline version.">
            <div class="space-y-4">
                @foreach ($pipeline->steps as $step)
                    @php($adapter = $this->adapters[$step->adapter_key] ?? ['label' => $step->adapter_key, 'description' => 'Adapter descriptor unavailable.', 'stage' => 'unknown', 'accepts' => 'unknown', 'produces' => 'unknown', 'configuration' => []])
                    @php($configuration = $step->configuration ?? [])
                    <article wire:key="pipeline-view-step-{{ $step->id }}" class="rounded-md border border-border bg-surface-muted/30 p-4 sm:p-5">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"><div class="flex gap-3"><span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary-soft text-sm font-semibold text-primary-strong">{{ $step->position }}</span><div><h2 class="font-semibold text-foreground">{{ $adapter['label'] }}</h2><p class="mt-1 text-xs text-muted">{{ $step->adapter_key }} · Adapter version {{ $step->adapter_version }}</p></div></div><x-ui.badge :variant="$this->stageBadgeVariant($adapter['stage'])">{{ str($adapter['stage'])->replace('_', ' ')->headline() }}</x-ui.badge></div>
                        <p class="mt-4 text-sm leading-6 text-muted">{{ $adapter['description'] }}</p>
                        <div class="mt-4 flex flex-wrap items-center gap-2 text-xs"><span class="rounded bg-surface px-2 py-1 text-muted">Accepts: {{ str($adapter['accepts'])->replace('_', ' ')->headline() }}</span><x-ui.icon name="arrow-right" size="3.5" class="text-primary" /><span class="rounded bg-surface px-2 py-1 font-medium text-foreground">Produces: {{ str($adapter['produces'])->replace('_', ' ')->headline() }}</span></div>
                        @if (($adapter['configuration'] ?? []) !== [])
                            <div class="mt-5 overflow-x-auto rounded-md border border-border bg-surface"><table class="min-w-full text-left text-sm"><caption class="sr-only">{{ $adapter['label'] }} configuration</caption><thead class="bg-surface-muted"><tr><th class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Setting</th><th class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Value</th><th class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Type</th></tr></thead><tbody class="divide-y divide-border">@foreach ($adapter['configuration'] as $field)<tr><th class="px-4 py-3 align-top font-medium text-foreground">{{ $field['label'] }}<span class="mt-1 block font-mono text-xs font-normal text-muted">{{ $field['key'] }}</span>@if (! empty($field['hint']))<span class="mt-1 block text-xs font-normal text-muted">{{ $field['hint'] }}</span>@endif</th><td class="whitespace-pre-wrap break-words px-4 py-3 align-top font-mono text-xs text-foreground">{{ $this->configurationValue($field, $configuration) }}@if ($this->configurationUsesDefault($field, $configuration)) <x-ui.badge variant="info">Default</x-ui.badge>@endif</td><td class="px-4 py-3 align-top text-xs text-muted">{{ $field['type'] }}</td></tr>@endforeach</tbody></table></div>
                        @else<p class="mt-5 text-xs text-muted">No configuration required.</p>@endif
                        @if ($additionalConfiguration = $this->additionalConfiguration($adapter, $configuration))<details class="mt-4 text-xs"><summary class="cursor-pointer font-semibold text-primary">Additional persisted settings</summary><pre class="mt-2 overflow-x-auto rounded-md bg-surface p-3 text-muted">{{ json_encode($additionalConfiguration, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre></details>@endif
                    </article>
                @endforeach
            </div>
        </x-ui.panel>
    @elseif ($view === 'create')
    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(20rem,0.7fr)]">
        <x-ui.panel title="Build pipeline draft" description="A pipeline must have at least one executable step. Authorization grants control who may use it for staging.">
            <form wire:submit="createPipeline" class="space-y-5">
                <div class="grid gap-4 md:grid-cols-2">
                    <x-ui.select id="pipeline-source" label="Source system" wire:model.change.live="dataSourceId" required>
                        <option value="">Select a source system</option>
                        @foreach ($this->dataSources as $dataSource)
                            <option value="{{ $dataSource->getKey() }}">{{ $dataSource->name }} ({{ $dataSource->code }})</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input id="pipeline-version" label="Version" wire:model="version" hint="Generated automatically per source system (for example, v1 or v2). Activation replaces an active pipeline with the same name." placeholder="Select a source system" readonly required />
                </div>
                <x-ui.input id="pipeline-name" label="Pipeline name" wire:model="name" required />
                <x-ui.textarea id="pipeline-description" label="Description" wire:model="description" rows="2" />

                <div class="space-y-3">
                    <div class="flex items-center justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">Ordered steps</h2><p class="mt-1 text-xs text-muted">Each step runs in the order shown, from top to bottom.</p></div></div>
                    @forelse ($steps as $position => $step)
                        <div wire:key="pipeline-step-{{ $position }}" class="flex items-center gap-3 rounded-md border border-border bg-surface-muted p-3">
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary-soft text-xs font-semibold text-primary-strong">{{ $position + 1 }}</span>
                            <div class="min-w-0 flex-1"><p class="text-sm font-medium text-foreground">{{ $this->adapters[$step['adapter_key']]['label'] ?? $step['adapter_key'] }}</p><p class="mt-1 text-xs text-muted">{{ $step['adapter_key'] }} · {{ $step['adapter_version'] }}</p>
                                @if (($this->adapters[$step['adapter_key']]['configuration'] ?? []) !== [])
                                    <div class="mt-3 flex flex-wrap items-center gap-2">
                                        <x-ui.badge variant="info">{{ $this->configurationState([...$this->adapters[$step['adapter_key']], 'key' => $step['adapter_key']], $step['configuration'] ?? []) }}</x-ui.badge>
                                        <x-ui.button type="button" size="compact" variant="secondary" wire:click="configureStep({{ $position }})">Configure</x-ui.button>
                                    </div>
                                @else
                                    <p class="mt-2 text-xs text-muted">No configuration required.</p>
                                @endif
                            </div>
                            <div class="flex shrink-0 gap-1"><x-ui.icon-button label="Move step up" wire:click="moveStep({{ $position }}, -1)" :disabled="$position === 0"><x-ui.icon name="chevron-up" size="4" /></x-ui.icon-button><x-ui.icon-button label="Move step down" wire:click="moveStep({{ $position }}, 1)" :disabled="$position === count($steps) - 1"><x-ui.icon name="chevron-down" size="4" /></x-ui.icon-button><x-ui.icon-button label="Remove step" wire:click="removeStep({{ $position }})" :disabled="count($steps) === 1"><x-ui.icon name="close" size="4" /></x-ui.icon-button></div>
                        </div>
                    @empty
                        <x-ui.empty-state title="No adapters added" description="Add an adapter from the catalog to build this pipeline." icon="plug" />
                    @endforelse
                </div>

                <div class="flex flex-wrap justify-end gap-2"><x-ui.button type="submit">Create pipeline draft</x-ui.button></div>
            </form>
        </x-ui.panel>

        <x-ui.panel title="Adapter catalog" description="Only adapters marked executable can be added to an activatable pipeline.">
            <div class="divide-y divide-border overflow-hidden rounded-md border border-border">
                @foreach ($this->adapters as $key => $adapter)
                    <div class="bg-surface p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0"><p class="text-sm font-semibold text-foreground">{{ $adapter['label'] }}</p><p class="mt-1 text-xs leading-5 text-muted">{{ $adapter['description'] }}</p></div>
                            <x-ui.badge :variant="$this->stageBadgeVariant($adapter['stage'])">{{ str($adapter['stage'])->replace('_', ' ')->headline() }}</x-ui.badge>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs" aria-label="Adapter boundary">
                                <span class="text-muted">{{ str($adapter['accepts'])->replace('_', ' ')->headline() }}</span>
                                <x-ui.icon name="arrow-right" size="3.5" class="text-primary" />
                                <span class="font-medium text-foreground">{{ str($adapter['produces'])->replace('_', ' ')->headline() }}</span>
                            </div>
                            @if ($adapter['executable'])
                                <x-ui.button class="shrink-0" type="button" size="sm" variant="secondary" wire:click="addStep('{{ $key }}')" wire:loading.attr="disabled" wire:target="addStep('{{ $key }}')"><x-ui.icon name="plus" size="3.5" /><span wire:loading.remove wire:target="addStep('{{ $key }}')">Add step</span><span wire:loading wire:target="addStep('{{ $key }}')">Adding...</span></x-ui.button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </x-ui.panel>
    </div>
    @if ($configuringStep !== null && isset($steps[$configuringStep]))
        @php($configuringAdapter = $steps[$configuringStep]['adapter_key'])
        <x-ui.modal title="Configure {{ $this->adapters[$configuringAdapter]['label'] ?? $configuringAdapter }}" description="These settings apply only to this unsaved pipeline step." close-action="cancelConfiguration">
            <form wire:submit="applyConfiguration" class="space-y-5">
                <x-ui.validation-summary title="Configuration requires attention" />
                @foreach (($this->adapters[$configuringAdapter]['configuration'] ?? []) as $field)
                    @php($fieldPath = "configurationDraft.{$field['key']}")
                    @if ($field['type'] === 'select')
                        <x-ui.select :id="'pipeline-config-'.$field['key']" :label="$field['label']" :hint="$field['hint'] ?? null" :wire:model="$fieldPath" :required="$field['required'] ?? false">
                            @foreach ($field['options'] ?? [] as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                        </x-ui.select>
                    @elseif ($field['type'] === 'multiselect')
                        <fieldset class="space-y-2">
                            <legend class="text-sm font-medium text-foreground">{{ $field['label'] }}@if ($field['required'] ?? false) <span aria-hidden="true" class="text-danger">*</span>@endif</legend>
                            @foreach ($field['options'] ?? [] as $value => $label)
                                <x-ui.checkbox :label="$label" :value="$value" wire:model="{{ $fieldPath }}" />
                            @endforeach
                            @if (! empty($field['hint']))<p class="text-xs text-muted">{{ $field['hint'] }}</p>@endif
                        </fieldset>
                    @elseif ($field['type'] === 'boolean')
                        <x-ui.checkbox :label="$field['label']" :wire:model="$fieldPath" />
                    @elseif ($field['type'] === 'json')
                        <x-ui.textarea :id="'pipeline-config-'.$field['key']" :label="$field['label']" :hint="$field['hint'] ?? null" :placeholder="$field['placeholder'] ?? '{&quot;concept&quot;: &quot;indicator_code&quot;, &quot;value&quot;: &quot;amount&quot;}'" wire:model="jsonDraft" rows="7" />
                    @else
                        <x-ui.input :id="'pipeline-config-'.$field['key']" :label="$field['label']" :hint="$field['hint'] ?? null" :type="$field['type'] === 'number' ? 'number' : 'text'" :wire:model="$fieldPath" :required="$field['required'] ?? false" />
                    @endif
                @endforeach
                <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <x-ui.button type="button" variant="secondary" wire:click="cancelConfiguration">Cancel</x-ui.button>
                    <x-ui.button type="submit">Apply configuration</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endif
    @else

        <x-ui.panel title="Pipeline register" description="A source can have multiple active pipelines. Activating a version replaces the active version with the same name.">
            <x-data.table class="hidden md:block"><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Pipeline</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Source system</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Steps</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->pipelines as $pipeline)<tr wire:key="pipeline-{{ $pipeline->id }}"><td class="px-5 py-4"><p class="font-medium text-foreground">{{ $pipeline->name }}</p><p class="mt-1 text-xs text-muted">v{{ $pipeline->version }}</p></td><td class="px-5 py-4 text-muted">{{ $pipeline->dataSource?->name }}</td><td class="px-5 py-4 text-muted">{{ $pipeline->steps->pluck('adapter_key')->join(' → ') }}</td><td class="px-5 py-4"><x-ui.badge :variant="$pipeline->status->value === 'ACTIVE' ? 'success' : ($pipeline->status->value === 'DRAFT' ? 'warning' : 'neutral')">{{ str($pipeline->status->value)->lower()->headline() }}</x-ui.badge></td><td class="whitespace-nowrap px-5 py-4 text-right"><div class="inline-flex items-center justify-end gap-2"><x-ui.button :href="route('administration.ingestion-pipelines.show', $pipeline)" size="compact" variant="secondary">View</x-ui.button>@if ($pipeline->status->value === 'DRAFT')<x-ui.button type="button" size="compact" wire:click="activatePipeline({{ $pipeline->id }})">Activate</x-ui.button>@elseif ($pipeline->status->value === 'ACTIVE')<x-ui.button type="button" size="compact" variant="danger" wire:click="openRetireModal({{ $pipeline->id }})">Retire</x-ui.button>@endif</div></td></tr>@empty<x-data.empty-row :colspan="5" title="No ingestion pipelines configured" description="Create a pipeline for a source system before new submissions can be processed." icon="sources" />@endforelse</tbody></table></x-data.table>
            <div class="divide-y divide-border md:hidden">@forelse ($this->pipelines as $pipeline)<article wire:key="mobile-pipeline-{{ $pipeline->id }}" class="space-y-3 p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="font-medium text-foreground">{{ $pipeline->name }}</h2><p class="mt-1 text-xs text-muted">v{{ $pipeline->version }} · {{ $pipeline->dataSource?->name }}</p></div><x-ui.badge :variant="$pipeline->status->value === 'ACTIVE' ? 'success' : ($pipeline->status->value === 'DRAFT' ? 'warning' : 'neutral')">{{ str($pipeline->status->value)->lower()->headline() }}</x-ui.badge></div><p class="text-xs text-muted">{{ $pipeline->steps->pluck('adapter_key')->join(' → ') }}</p><div class="flex flex-wrap gap-2"><x-ui.button :href="route('administration.ingestion-pipelines.show', $pipeline)" size="sm" variant="secondary">View details</x-ui.button>@if ($pipeline->status->value === 'DRAFT')<x-ui.button type="button" size="sm" wire:click="activatePipeline({{ $pipeline->id }})">Activate</x-ui.button>@elseif ($pipeline->status->value === 'ACTIVE')<x-ui.button type="button" size="sm" variant="danger" wire:click="openRetireModal({{ $pipeline->id }})">Retire</x-ui.button>@endif</div></article>@empty<x-ui.empty-state title="No ingestion pipelines configured" description="Create a pipeline for a source system before new submissions can be processed." icon="sources" />@endforelse</div>
        </x-ui.panel>
    @endif

    @if ($retiringPipelineId !== null)
        <x-ui.modal title="Retire pipeline" description="The pipeline will remain available for inspection and audit, but it will no longer run for new staging." close-action="cancelRetirement">
            <form wire:submit="retirePipeline" class="space-y-5">
                <x-ui.validation-summary title="Retirement requires attention" />
                <x-ui.textarea id="retirement-reason" label="Reason for retirement" hint="Record why this pipeline version is no longer approved for use." wire:model="retirementReason" rows="4" required />
                <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><x-ui.button type="button" variant="secondary" wire:click="cancelRetirement">Cancel</x-ui.button><x-ui.button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="retirePipeline"><span wire:loading.remove wire:target="retirePipeline">Retire pipeline</span><span wire:loading wire:target="retirePipeline">Retiring...</span></x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>

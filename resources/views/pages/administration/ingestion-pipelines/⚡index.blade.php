<?php

use App\Models\DataSource;
use App\Models\SourceIngestionPipeline;
use App\Services\SourceIngestionPipelineService;
use App\Services\SourceIngestionPipelines\SourceIngestionAdapterRegistry;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?int $dataSourceId = null;

    public string $view = 'index';

    public string $name = '';

    public string $description = '';

    public string $version = '1.0.0';

    /** @var array<int, array{adapter_key: string, adapter_version: string, configuration: array<string, mixed>}> */
    public array $steps = [];

    public ?int $configuringStep = null;

    /** @var array<string, mixed> */
    public array $configurationDraft = [];

    public string $jsonDraft = '';

    public ?string $message = null;

    public function boot(SourceIngestionAdapterRegistry $registry): void
    {
        $this->registry = $registry;
    }

    public function mount(): void
    {
        $this->dataSourceId = request()->integer('source') ?: null;
        $this->view = request()->routeIs('administration.ingestion-pipelines.create') ? 'create' : 'index';
    }

    public function addStep(string $adapterKey): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        $descriptor = $this->registry->descriptors()[$adapterKey] ?? null;
        if ($descriptor === null || ! $descriptor['executable']) {
            $this->addError('steps', 'This adapter is reserved for a future pipeline release.');

            return;
        }

        $this->steps[] = [
            'adapter_key' => $adapterKey,
            'adapter_version' => $descriptor['version'],
            'configuration' => $this->registry->defaultConfiguration($adapterKey),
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
        $jsonField = collect($this->registry->configurationSchema($adapterKey))->first(fn (array $field): bool => $field['type'] === 'json');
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
        $schema = $this->registry->configurationSchema($step['adapter_key']);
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
            $this->steps[$this->configuringStep]['configuration'] = $this->registry->validateConfiguration($step['adapter_key'], $configuration);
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

        $defaults = $this->registry->defaultConfiguration($adapter['key'] ?? '');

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
        $pipelineService->create(auth()->user(), [
            'data_source_id' => $this->dataSourceId,
            'name' => $this->name,
            'description' => $this->description,
            'version' => $this->version,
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
        $this->message = 'Pipeline activated. New submissions for its source system will use this version.';
    }

    public function runPipeline(int $pipelineId, SourceIngestionPipelineService $pipelineService): void
    {
        $pipeline = SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($pipelineId);
        $submission = $pipelineService->runNow(auth()->user(), $pipeline);
        $adapter = $submission->stagedSource?->payload_manifest['pipeline']['acquisition']['adapter'] ?? 'acquisition';
        $recordCount = $submission->stagedSource?->rows()->count() ?? 0;
        $this->message = 'Run completed via '.str($adapter)->replace('_', ' ')->headline().': '.$recordCount.' source record(s) staged.';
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

        return collect($this->registry->descriptors())
            ->sortBy(fn (array $adapter): int => $stageOrder[$adapter['stage']] ?? 99)
            ->all();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceIngestionPipeline::class);

        return $this->view();
    }

    private SourceIngestionAdapterRegistry $registry;
}
?>

<div class="space-y-6">
                    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Ingestion pipelines', 'url' => route('administration.ingestion-pipelines')], ...($view === 'create' ? [['label' => 'Create pipeline']] : [])]" />
    <x-layout.page-header eyebrow="System" title="Ingestion pipelines" description="Configure versioned ingestion pipelines for source systems.">
        <x-slot name="actions">@if ($view === 'index')<x-ui.button :href="route('administration.ingestion-pipelines.create')"><x-ui.icon name="plus" size="4" /> Add pipeline</x-ui.button>@endif</x-slot>
    </x-layout.page-header>

    @if (request()->query('created'))<x-ui.alert variant="success" title="Pipeline draft created">The pipeline draft is ready for activation.</x-ui.alert>@endif
    @if ($message)<x-ui.alert variant="success">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary />

    @if ($view === 'create')
    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(20rem,0.7fr)]">
        <x-ui.panel title="Build pipeline draft" description="A pipeline must have at least one executable step. Authorization grants control who may use it for staging.">
            <form wire:submit="createPipeline" class="space-y-5">
                <div class="grid gap-4 md:grid-cols-2">
                    <x-ui.select id="pipeline-source" label="Source system" wire:model="dataSourceId" required>
                        <option value="">Select a source system</option>
                        @foreach ($this->dataSources as $dataSource)
                            <option value="{{ $dataSource->getKey() }}">{{ $dataSource->name }} ({{ $dataSource->code }})</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input id="pipeline-version" label="Version" wire:model="version" placeholder="1.0.0" required />
                </div>
                <x-ui.input id="pipeline-name" label="Pipeline name" wire:model="name" required />
                <x-ui.textarea id="pipeline-description" label="Description" wire:model="description" rows="2" />

                <div class="space-y-3">
                    <div class="flex items-center justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">Ordered steps</h2><p class="mt-1 text-xs text-muted">Steps execute from top to bottom through Laravel's pipeline runner.</p></div></div>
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

        <x-ui.panel title="Pipeline register" description="The active pipeline version controls ingestion for each source system.">
        <x-data.table><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Pipeline</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Source system</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Steps</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Action</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->pipelines as $pipeline)<tr wire:key="pipeline-{{ $pipeline->id }}"><td class="px-5 py-4"><p class="font-medium text-foreground">{{ $pipeline->name }}</p><p class="mt-1 text-xs text-muted">v{{ $pipeline->version }}</p></td><td class="px-5 py-4 text-muted">{{ $pipeline->dataSource?->name }}</td><td class="px-5 py-4 text-muted">{{ $pipeline->steps->pluck('adapter_key')->join(' → ') }}</td><td class="px-5 py-4"><x-ui.badge :variant="$pipeline->status->value === 'ACTIVE' ? 'success' : ($pipeline->status->value === 'DRAFT' ? 'warning' : 'neutral')">{{ str($pipeline->status->value)->lower()->headline() }}</x-ui.badge></td><td class="whitespace-nowrap px-5 py-4 text-right">@if ($pipeline->status->value === 'DRAFT')<x-ui.button type="button" size="compact" wire:click="activatePipeline({{ $pipeline->id }})">Activate</x-ui.button>@elseif ($pipeline->status->value === 'ACTIVE' && in_array($pipeline->steps->first()?->adapter_key, ['api_pull', 'sftp_pickup'], true))<x-ui.button type="button" size="compact" wire:click="runPipeline({{ $pipeline->id }})" wire:loading.attr="disabled" wire:target="runPipeline({{ $pipeline->id }})"><span wire:loading.remove wire:target="runPipeline({{ $pipeline->id }})">Run now</span><span wire:loading wire:target="runPipeline({{ $pipeline->id }})">Running...</span></x-ui.button>@else<span class="text-xs text-muted">{{ $pipeline->status->value === 'ACTIVE' ? 'In use for new staging' : 'Historical version' }}</span>@endif</td></tr>@empty<x-data.empty-row :colspan="5" title="No ingestion pipelines configured" description="Create a pipeline for a source system before new submissions can be processed." icon="sources" />@endforelse</tbody></table></x-data.table>
    </x-ui.panel>
    @endif
</div>

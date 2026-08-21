<?php

use App\Enums\SourceIngestionAdapterKey;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Services\SourceIngestionPipelineService;
use App\Services\SourceIngestionPipelines\SourceIngestionAdapterRegistry;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?int $sourceAuthorizationGrantId = null;

    public string $name = '';

    public string $description = '';

    public string $version = '1.0.0';

    /** @var array<int, array{adapter_key: string, adapter_version: string, configuration: array<string, mixed>}> */
    public array $steps = [];

    public ?string $message = null;

    public function boot(SourceIngestionAdapterRegistry $registry): void
    {
        $this->registry = $registry;
    }

    public function mount(): void
    {
        $this->sourceAuthorizationGrantId = request()->integer('grant') ?: null;
        $this->steps = [[
            'adapter_key' => SourceIngestionAdapterKey::FileParser->value,
            'adapter_version' => '1.0.0',
            'configuration' => [],
        ]];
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
            'configuration' => [],
        ];
    }

    public function removeStep(int $position): void
    {
        $this->authorize('create', SourceIngestionPipeline::class);
        if (count($this->steps) <= 1) {
            return;
        }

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
            'source_authorization_grant_id' => $this->sourceAuthorizationGrantId,
            'name' => $this->name,
            'description' => $this->description,
            'version' => $this->version,
            'steps' => $this->steps,
        ]);

        $this->reset('name', 'description', 'version', 'sourceAuthorizationGrantId');
        $this->version = '1.0.0';
        $this->steps = [[
            'adapter_key' => SourceIngestionAdapterKey::FileParser->value,
            'adapter_version' => '1.0.0',
            'configuration' => [],
        ]];
        $this->message = 'Pipeline draft created.';
    }

    public function activatePipeline(int $pipelineId, SourceIngestionPipelineService $pipelineService): void
    {
        $pipeline = SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($pipelineId);
        $pipelineService->activate(auth()->user(), $pipeline);
        $this->message = 'Pipeline activated. New submissions for its grant must use this version.';
    }

    #[Computed]
    public function grants()
    {
        return SourceAuthorizationGrant::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->with('sourceOwner', 'activeIngestionPipeline')
            ->latest()
            ->get();
    }

    #[Computed]
    public function pipelines()
    {
        return SourceIngestionPipeline::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->with('grant.sourceOwner', 'steps')
            ->latest()
            ->get();
    }

    #[Computed]
    public function adapters(): array
    {
        return $this->registry->descriptors();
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
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Ingestion pipelines']]" />
                    <x-layout.page-header eyebrow="System" title="Ingestion pipelines" description="Configure versioned ingestion pipelines attached to source authorization grants.">
        <x-slot name="actions"><x-ui.badge variant="info">File parser available</x-ui.badge></x-slot>
    </x-layout.page-header>

    @if ($message)<x-ui.alert variant="success">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary />

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(20rem,0.7fr)]">
        <x-ui.panel title="Build pipeline draft" description="A pipeline must have at least one executable step and can only be activated for a grant that permits staging.">
            <form wire:submit="createPipeline" class="space-y-5">
                <div class="grid gap-4 md:grid-cols-2">
                    <x-ui.select id="pipeline-grant" label="Source authorization grant" wire:model="sourceAuthorizationGrantId" required>
                        <option value="">Select a grant</option>
                        @foreach ($this->grants as $grant)
                            <option value="{{ $grant->id }}">{{ $grant->source_name }} ({{ $grant->status->value }})</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input id="pipeline-version" label="Version" wire:model="version" placeholder="1.0.0" required />
                </div>
                <x-ui.input id="pipeline-name" label="Pipeline name" wire:model="name" required />
                <x-ui.textarea id="pipeline-description" label="Description" wire:model="description" rows="2" />

                <div class="space-y-3">
                    <div class="flex items-center justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">Ordered steps</h2><p class="mt-1 text-xs text-muted">Steps execute from top to bottom through Laravel's pipeline runner.</p></div></div>
                    @foreach ($steps as $position => $step)
                        <div wire:key="pipeline-step-{{ $position }}" class="flex items-center gap-3 rounded-md border border-border bg-surface-muted p-3">
                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary-soft text-xs font-semibold text-primary-strong">{{ $position + 1 }}</span>
                            <div class="min-w-0 flex-1"><p class="text-sm font-medium text-foreground">{{ $this->adapters[$step['adapter_key']]['label'] ?? $step['adapter_key'] }}</p><p class="mt-1 text-xs text-muted">{{ $step['adapter_key'] }} · {{ $step['adapter_version'] }}</p></div>
                            <div class="flex shrink-0 gap-1"><x-ui.icon-button label="Move step up" wire:click="moveStep({{ $position }}, -1)" :disabled="$position === 0"><x-ui.icon name="chevron-up" size="4" /></x-ui.icon-button><x-ui.icon-button label="Move step down" wire:click="moveStep({{ $position }}, 1)" :disabled="$position === count($steps) - 1"><x-ui.icon name="chevron-down" size="4" /></x-ui.icon-button><x-ui.icon-button label="Remove step" wire:click="removeStep({{ $position }})" :disabled="count($steps) === 1"><x-ui.icon name="close" size="4" /></x-ui.icon-button></div>
                        </div>
                    @endforeach
                </div>

                <div class="flex flex-wrap justify-end gap-2"><x-ui.button type="submit">Create pipeline draft</x-ui.button></div>
            </form>
        </x-ui.panel>

        <x-ui.panel title="Adapter catalog" description="Only adapters marked executable can be added to an activatable pipeline.">
            <div class="space-y-3">
                @foreach ($this->adapters as $key => $adapter)
                    <div class="rounded-md border border-border p-3"><div class="flex items-start justify-between gap-3"><div><p class="text-sm font-medium text-foreground">{{ $adapter['label'] }}</p><p class="mt-1 text-xs leading-5 text-muted">{{ $adapter['description'] }}</p></div><x-ui.badge :variant="$adapter['executable'] ? 'success' : 'neutral'">{{ $adapter['executable'] ? 'Available' : 'Reserved' }}</x-ui.badge></div>@if ($adapter['executable'])<div class="mt-3"><x-ui.button type="button" size="sm" variant="secondary" wire:click="addStep('{{ $key }}')">Add step</x-ui.button></div>@endif</div>
                @endforeach
            </div>
        </x-ui.panel>
    </div>

    <x-ui.panel title="Pipeline register" description="Active pipeline versions control whether their attached grants can stage new submissions.">
        <x-data.table><table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Pipeline</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Grant</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Steps</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Action</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->pipelines as $pipeline)<tr wire:key="pipeline-{{ $pipeline->id }}"><td class="px-5 py-4"><p class="font-medium text-foreground">{{ $pipeline->name }}</p><p class="mt-1 text-xs text-muted">v{{ $pipeline->version }}</p></td><td class="px-5 py-4 text-muted">{{ $pipeline->grant?->source_name }}</td><td class="px-5 py-4 text-muted">{{ $pipeline->steps->pluck('adapter_key')->join(' → ') }}</td><td class="px-5 py-4"><x-ui.badge :variant="$pipeline->status->value === 'ACTIVE' ? 'success' : ($pipeline->status->value === 'DRAFT' ? 'warning' : 'neutral')">{{ str($pipeline->status->value)->lower()->headline() }}</x-ui.badge></td><td class="whitespace-nowrap px-5 py-4 text-right">@if ($pipeline->status->value === 'DRAFT')<x-ui.button type="button" size="compact" wire:click="activatePipeline({{ $pipeline->id }})">Activate</x-ui.button>@else<span class="text-xs text-muted">{{ $pipeline->status->value === 'ACTIVE' ? 'In use for new staging' : 'Historical version' }}</span>@endif</td></tr>@empty<x-data.empty-row :colspan="5" title="No ingestion pipelines configured" description="Create a pipeline and attach it to an active staging grant before new submissions can be processed." icon="sources" />@endforelse</tbody></table></x-data.table>
    </x-ui.panel>
</div>

<?php

use App\Models\SourceSubmission;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public ?int $previewVersionId = null;

    #[Locked]
    public string $previewOrigin = 'desktop';

    #[Computed]
    public function versions(): \Illuminate\Support\Collection
    {
        return app(WarehouseCollectionService::class)->catalogue(auth()->user());
    }

    public function canCollectCorrection(WarehouseDatasetVersion $version): bool
    {
        return app(WarehouseCollectionService::class)->canCollectCorrection(auth()->user(), $version);
    }

    #[Computed]
    public function previewVersion(): ?WarehouseDatasetVersion
    {
        return $this->previewVersionId === null ? null
            : app(WarehouseCollectionService::class)->view(auth()->user(), WarehouseDatasetVersion::findOrFail($this->previewVersionId));
    }

    /** @return array{rows: array<int, array<string, mixed>>, reason: ?string} */
    #[Computed]
    public function previewSample(): array
    {
        abort_if($this->previewVersion === null, 404);

        return app(WarehouseCollectionService::class)->previewSample(auth()->user(), $this->previewVersion);
    }

    public function openPreview(int $versionId, string $origin = 'desktop'): void
    {
        abort_unless(in_array($origin, ['desktop', 'mobile'], true), 404);
        app(WarehouseCollectionService::class)->view(auth()->user(), WarehouseDatasetVersion::findOrFail($versionId));
        $this->previewVersionId = $versionId;
        $this->previewOrigin = $origin;
    }

    public function closePreview(): void
    {
        $target = 'warehouse-preview-'.$this->previewOrigin.'-'.$this->previewVersionId;
        $this->previewVersionId = null;
        $this->dispatch('warehouse-preview-closed', target: $target);
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceSubmission::class);

        return $this->view();
    }
};
?>

<div class="space-y-6" x-on:warehouse-preview-closed.window="$nextTick(() => document.getElementById($event.detail.target)?.focus())">
    <x-layout.breadcrumbs :items="[['label' => 'Data lake'], ['label' => 'Collected datasets']]" />
    <x-layout.page-header eyebrow="Data lake" title="Collected datasets" description="Browse preserved source editions, compare versions, and inspect a sample of their data.">
        <x-slot:actions>
            @can('create', SourceSubmission::class)
                <x-ui.button :href="route('warehouse.datasets.create')">Collect a source</x-ui.button>
            @endcan
        </x-slot:actions>
    </x-layout.page-header>
    <x-ui.panel title="Dataset versions" description="The 100 most recently collected accessible versions. Corrections retain the original material.">
        @if ($this->versions->isEmpty())
            <x-ui.empty-state title="No collected datasets yet" description="Collect a source using an authorized pipeline to see its versions here." icon="sources" />
        @else
            <x-data.table class="hidden md:block">
                <table class="min-w-full divide-y divide-border text-left">
                    <thead class="bg-surface-muted">
                        <tr>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Dataset / coverage</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Source</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Edition version / ID</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Collected</th>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($this->versions as $entry)
                            <tr wire:key="lake-version-row-{{ $entry->id }}">
                                <td class="px-5 py-4 text-sm"><a class="font-semibold text-primary underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('warehouse.datasets.show', $entry->id) }}">{{ $entry->edition->series->name }}</a><span class="mt-1 block text-muted">{{ $entry->edition->coverage }}</span></td>
                                <td class="px-5 py-4 text-sm text-muted">{{ $entry->edition->series->dataSource->name }}</td>
                                <td class="px-5 py-4 text-sm text-foreground">v{{ $entry->version_number }} @if ($entry->edition->current_version_id === $entry->id)<x-ui.badge variant="info">Current</x-ui.badge>@endif<span class="mt-1 block text-xs text-muted">Version ID #{{ $entry->id }}</span></td>
                                <td class="px-5 py-4 text-sm text-muted">{{ $entry->created_at->format('j M Y') }}</td>
                                <td class="px-5 py-4"><div class="flex items-center gap-2"><x-ui.button id="warehouse-preview-desktop-{{ $entry->id }}" type="button" size="compact" variant="secondary" wire:click="openPreview({{ $entry->id }}, 'desktop')" wire:loading.attr="disabled" wire:target="openPreview">Preview</x-ui.button>@if ($this->canCollectCorrection($entry))<x-ui.button size="compact" variant="quiet" :href="route('warehouse.datasets.correction', $entry->id)">Correct</x-ui.button>@endif</div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-data.table>
            <div class="grid gap-3 md:hidden">
                @foreach ($this->versions as $entry)
                    <article wire:key="lake-version-card-{{ $entry->id }}" class="rounded border border-border bg-surface p-4 text-sm">
                        <h2 class="font-semibold text-foreground">{{ $entry->edition->series->name }}</h2>
                        <p class="mt-1 text-muted">{{ $entry->edition->coverage }} · {{ $entry->edition->series->dataSource->name }}</p>
                        <div class="mt-3 flex flex-wrap items-center gap-2"><span class="text-muted">Edition version v{{ $entry->version_number }}</span>@if ($entry->edition->current_version_id === $entry->id)<x-ui.badge variant="info">Current</x-ui.badge>@endif</div>
                        <p class="mt-1 text-xs text-muted">Version ID #{{ $entry->id }}</p>
                        <p class="mt-2 text-xs text-muted">Collected {{ $entry->created_at->format('j M Y') }}</p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-ui.button id="warehouse-preview-mobile-{{ $entry->id }}" type="button" variant="secondary" wire:click="openPreview({{ $entry->id }}, 'mobile')" wire:loading.attr="disabled" wire:target="openPreview">Preview dataset</x-ui.button>
                            @if ($this->canCollectCorrection($entry))
                                <x-ui.button variant="quiet" :href="route('warehouse.datasets.correction', $entry->id)">Collect correction</x-ui.button>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </x-ui.panel>
    @if ($previewVersionId !== null)
        <x-warehouse.preview-modal :version="$this->previewVersion" :sample="$this->previewSample" />
    @endif
</div>

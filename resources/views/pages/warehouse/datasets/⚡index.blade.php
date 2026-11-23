<?php

use App\Models\SourceSubmission;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function versions(): \Illuminate\Support\Collection
    {
        return app(WarehouseCollectionService::class)->catalogue(auth()->user());
    }

    public function canCollectCorrection(WarehouseDatasetVersion $version): bool
    {
        return app(WarehouseCollectionService::class)->canCollectCorrection(auth()->user(), $version);
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceSubmission::class);

        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data lake'], ['label' => 'Collected datasets']]" />
    <x-layout.page-header eyebrow="Data lake" title="Collected datasets" description="Browse preserved source editions and versions.">
        <x-slot:actions>
            @can('create', SourceSubmission::class)
                <x-ui.button :href="route('warehouse.datasets.create')">Collect a source</x-ui.button>
            @endcan
        </x-slot:actions>
    </x-layout.page-header>
    <x-ui.panel title="Dataset editions" description="Corrections create new versions without replacing earlier material.">
        @if ($this->versions->isEmpty())
            <x-ui.empty-state title="No collected datasets yet" description="Collect a source using an authorized pipeline to see its versions here." icon="sources" />
        @else
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($this->versions as $entry)
                    <article wire:key="lake-version-{{ $entry->id }}" class="rounded border border-border bg-surface p-4 text-sm">
                        <h2 class="font-semibold text-foreground">{{ $entry->edition->series->name }} · {{ $entry->edition->coverage }}</h2>
                        <p class="mt-1 text-muted">v{{ $entry->version_number }} · {{ str($entry->status)->lower()->headline() }} @if ($entry->edition->current_version_id === $entry->id) · Current @endif</p>
                        <p class="mt-1 text-xs text-muted">{{ $entry->edition->series->dataSource->name }}</p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-ui.button variant="secondary" :href="route('warehouse.datasets.show', $entry->id)">View version</x-ui.button>
                            @if ($this->canCollectCorrection($entry))
                                <x-ui.button variant="quiet" :href="route('warehouse.datasets.correction', $entry->id)">Collect correction</x-ui.button>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </x-ui.panel>
</div>

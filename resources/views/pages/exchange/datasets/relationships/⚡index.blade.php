<?php

use App\Models\ExchangeDataset;
use App\Services\Exchange\ExchangeDatasetService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $datasetId;

    public function mount(int $dataset): void
    {
        $this->datasetId = $dataset;
    }

    #[Computed]
    public function dataset(): ExchangeDataset
    {
        return app(ExchangeDatasetService::class)->detail(auth()->user(), ExchangeDataset::findOrFail($this->datasetId));
    }

    #[Computed]
    public function relationships(): \Illuminate\Support\Collection
    {
        return app(ExchangeDatasetService::class)->relationships(auth()->user(), $this->dataset);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => 'Dataset detail', 'url' => route('exchange.datasets.show', $this->dataset)], ['label' => 'Relationships']]" />
    <x-layout.page-header eyebrow="Data warehouse" title="Version-specific field relationships" description="Relationships document links; they never run joins.">
        @can('manage:ingestion-pipelines')
            <x-slot:actions><x-ui.button :href="route('exchange.datasets.relationships.create', $this->dataset)">Record relationship</x-ui.button></x-slot:actions>
        @endcan
    </x-layout.page-header>
    <x-ui.panel title="Relationships">
        @forelse ($this->relationships as $relationship)
            <p class="border-b border-border py-2 text-sm text-muted">Warehouse #{{ $relationship->left_dataset_id }} · {{ $relationship->left_field }} → Warehouse #{{ $relationship->right_dataset_id }} · {{ $relationship->right_field }} — {{ $relationship->description }}</p>
        @empty
            <x-ui.empty-state title="No relationships" description="No field relationships have been recorded for this version." icon="sources" />
        @endforelse
    </x-ui.panel>
</div>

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
    public ?int $relatedDatasetId = null;
    public string $leftField = '';
    public string $rightField = '';
    public string $relationshipDescription = '';

    public function mount(int $dataset): void
    {
        abort_unless(auth()->user()->can('manage:ingestion-pipelines'), 403);
        $this->datasetId = $dataset;
        app(ExchangeDatasetService::class)->detail(auth()->user(), ExchangeDataset::findOrFail($dataset));
    }

    #[Computed]
    public function dataset(): ExchangeDataset
    {
        return app(ExchangeDatasetService::class)->detail(auth()->user(), ExchangeDataset::findOrFail($this->datasetId));
    }

    #[Computed]
    public function datasets(): \Illuminate\Support\Collection
    {
        return app(ExchangeDatasetService::class)->catalogue(auth()->user());
    }

    public function save(ExchangeDatasetService $service): void
    {
        $service->relate(auth()->user(), $this->dataset, $this->leftField,
            ExchangeDataset::findOrFail($this->relatedDatasetId), $this->rightField, $this->relationshipDescription);
        $this->redirectRoute('exchange.datasets.relationships.index', ['dataset' => $this->datasetId]);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => 'Dataset detail', 'url' => route('exchange.datasets.show', $this->dataset)], ['label' => 'Relationships', 'url' => route('exchange.datasets.relationships.index', $this->dataset)], ['label' => 'Record relationship']]" />
    <x-layout.page-header eyebrow="Data warehouse" title="Record field relationship" description="A relationship never runs a join; explicitly execute a processing workflow to combine data." />
    <x-ui.panel title="Relationship">
        @if ($errors->any())<x-ui.alert variant="danger" title="Relationship needs attention">{{ implode(' ', $errors->all()) }}</x-ui.alert>@endif
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
            <x-ui.select id="relationship-left" label="Field in this version" wire:model="leftField" required><option value="">Select a field</option>@foreach ($this->dataset->metadata['fields'] as $field)<option value="{{ $field['name'] }}">{{ $field['name'] }}</option>@endforeach</x-ui.select>
            <x-ui.select id="relationship-version" label="Related warehouse version" wire:model.live="relatedDatasetId" required><option value="">Select a version</option>@foreach ($this->datasets as $candidate)<option value="{{ $candidate->id }}">#{{ $candidate->id }} · {{ $candidate->metadata['name'] }}</option>@endforeach</x-ui.select>
            <x-ui.input id="relationship-right" label="Field in related version" wire:model="rightField" required hint="Use an exact field name in the selected version." />
            <x-ui.input id="relationship-description" label="Relationship description" wire:model="relationshipDescription" required />
            <div class="sm:col-span-2"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">Record relationship</x-ui.button></div>
        </form>
    </x-ui.panel>
</div>

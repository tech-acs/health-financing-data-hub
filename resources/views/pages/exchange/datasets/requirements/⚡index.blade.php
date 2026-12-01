<?php

use App\Services\Exchange\ExchangeDatasetService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function requirements(): \Illuminate\Support\Collection
    {
        return app(ExchangeDatasetService::class)->reviewRequirements(auth()->user());
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data warehouse', 'url' => route('exchange.datasets.index')], ['label' => 'Admission requirements']]" />
    <x-layout.page-header eyebrow="Data warehouse" title="Admission requirements" description="Govern future outputs by stable dataset key.">
        <x-slot:actions><x-ui.button :href="route('exchange.datasets.requirements.create')">New requirement</x-ui.button></x-slot:actions>
    </x-layout.page-header>
    <x-ui.panel title="Dataset requirements">
        @forelse ($this->requirements as $requirement)
            <div wire:key="requirement-{{ $requirement->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3 text-sm">
                <span>{{ $requirement->dataset_key }} · {{ $requirement->requires_review ? 'Separate review required' : 'Direct admission allowed when the workflow permits it' }}</span>
                <x-ui.button variant="secondary" :href="route('exchange.datasets.requirements.edit', $requirement)">Edit</x-ui.button>
            </div>
        @empty
            <x-ui.empty-state title="No dataset rules yet" description="Create an admission requirement for future outputs." icon="sources" />
        @endforelse
    </x-ui.panel>
</div>

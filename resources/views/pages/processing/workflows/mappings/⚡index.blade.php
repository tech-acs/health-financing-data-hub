<?php

use App\Services\Processing\ProcessingMappingService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function mappings(): \Illuminate\Support\Collection
    {
        return app(ProcessingMappingService::class)->mappings(auth()->user());
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Custom workflows', 'url' => route('processing.workflows.index')], ['label' => 'Field mappings']]" />
    <x-layout.page-header eyebrow="Data processing" title="Field mappings" description="Versioned source-to-output field rules for custom workflows. Existing runs remain unchanged.">
        <x-slot:actions><x-ui.button :href="route('processing.workflows.mappings.create')">New mapping</x-ui.button></x-slot:actions>
    </x-layout.page-header>
    <x-ui.panel title="Mapping versions">
        @forelse ($this->mappings as $mapping)
            <p wire:key="mapping-{{ $mapping->id }}" class="border-b border-border py-3 text-sm text-foreground first:pt-0 last:pb-0">{{ $mapping->name }} · v{{ $mapping->version }} · #{{ $mapping->id }}</p>
        @empty
            <x-ui.empty-state title="No mappings yet" description="Create a field mapping to use it in a workflow." icon="sources" />
        @endforelse
    </x-ui.panel>
</div>

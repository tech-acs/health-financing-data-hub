<?php

use App\Services\Processing\StandardizationService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function runs(): \Illuminate\Support\Collection
    {
        return app(StandardizationService::class)->runs(auth()->user());
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Built-in pipelines', 'url' => route('processing.pipelines.index')], ['label' => 'Tabular dataset preparation']]" />
    <x-layout.page-header eyebrow="Data processing" title="Tabular dataset preparation" description="Select a lake dataset, adjust its columns and types, and run. Successful tables await warehouse approval." />
    @can('execute:tabular-preparation')<x-ui.button :href="route('processing.tabular.start')">Start a run</x-ui.button>@endcan
    <x-ui.panel title="Recent runs">
        @forelse ($this->runs as $run)
            <div wire:key="run-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3">
                <p class="text-sm text-foreground">Run #{{ $run->id }} · {{ $run->status }} · {{ $run->created_at }}</p>
                <x-ui.button variant="secondary" :href="route('processing.tabular.show', $run)">Inspect run</x-ui.button>
            </div>
        @empty
            <x-ui.empty-state title="No preparation runs" description="Select a CSV, XLS, or XLSX dataset to prepare a warehouse candidate." icon="sources" />
        @endforelse
    </x-ui.panel>
</div>

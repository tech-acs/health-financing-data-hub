<?php

use App\Models\ProcessingRun;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function runs(): \Illuminate\Support\Collection
    {
        return ProcessingRun::query()->where('executed_by_user_id', auth()->id())->latest('id')->limit(50)->get()
            ->filter(fn (ProcessingRun $run): bool => count($run->configuration['inputs'] ?? []) === 1
                && collect($run->configuration['steps'] ?? [])->isNotEmpty()
                && collect($run->configuration['steps'])->every(fn (array $step): bool => $step['type'] === 'aggregate'
                    && isset($step['geography_field'], $step['target_level'])))->values();
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Built-in pipelines', 'url' => route('processing.pipelines.index')], ['label' => 'Geographic roll-up']]" />
    <x-layout.page-header eyebrow="Data processing" title="Geographic roll-up" description="Roll up a pinned lake dataset to one or more selected geography levels. The original lake dataset remains unchanged." />
    <x-ui.panel title="Prepare a geographic roll-up" description="Choose an existing recipe and an authorized lake version, or configure a new recipe if you manage processing workflows.">
        <x-ui.button :href="route('processing.geography.start')">Start a roll-up</x-ui.button>
    </x-ui.panel>
    <x-ui.panel title="Recent roll-up runs">
        @forelse ($this->runs as $run)
            <div wire:key="rollup-run-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3">
                <p class="text-sm text-foreground">Run #{{ $run->id }} · {{ str($run->status)->lower()->headline() }} · {{ $run->created_at }}</p>
                <x-ui.button variant="secondary" :href="route('processing.geography.show', $run)">Inspect run</x-ui.button>
            </div>
        @empty
            <x-ui.empty-state title="No geographic roll-up runs" description="Start a run with an authorized lake dataset to see its output and review status here." icon="sources" />
        @endforelse
    </x-ui.panel>
</div>

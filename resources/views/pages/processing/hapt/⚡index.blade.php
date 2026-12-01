<?php

use App\Models\ProcessingRun;
use App\Services\Processing\HaptHandoffService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function runs(): \Illuminate\Support\Collection
    {
        return ProcessingRun::query()->where('executed_by_user_id', auth()->id())->latest('id')->limit(100)->get()
            ->filter(fn (ProcessingRun $run): bool => ($run->configuration['exchange'][HaptHandoffService::OUTPUT]['handoff']['kind'] ?? null) === 'hapt')->take(50)->values();
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Built-in pipelines', 'url' => route('processing.pipelines.index')], ['label' => 'HAPT handoff']]" />
    <x-layout.page-header eyebrow="Data processing" title="HAPT handoff" description="Prepare a pinned lake original as an expenditure dataset for warehouse review. Export from the admitted warehouse version; nothing is sent to HAPT automatically." />
    <x-ui.alert variant="info" title="Guide-based handoff">The public HAPT guide describes file imports, but this output has not been tested against an authorized country study.</x-ui.alert>
    <x-ui.panel title="Prepare an expenditure handoff">
        <x-ui.button :href="route('processing.hapt.start')">Start a HAPT handoff</x-ui.button>
    </x-ui.panel>
    <x-ui.panel title="Recent handoff runs">
        @forelse ($this->runs as $run)
            <div wire:key="hapt-run-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3">
                <p class="text-sm text-foreground">Run #{{ $run->id }} · {{ str($run->status)->lower()->headline() }} · {{ $run->created_at }}</p>
                <x-ui.button variant="secondary" :href="route('processing.hapt.show', $run)">Inspect run</x-ui.button>
            </div>
        @empty
            <x-ui.empty-state title="No HAPT handoff runs" description="A run will appear here after a recipe is configured and executed." icon="sources" />
        @endforelse
    </x-ui.panel>
</div>

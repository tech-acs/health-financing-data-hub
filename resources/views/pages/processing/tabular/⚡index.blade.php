<?php

use App\Services\Processing\TabularPreparationService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    #[Computed]
    public function revisions(): \Illuminate\Support\Collection { return app(TabularPreparationService::class)->revisions(auth()->user()); }
    #[Computed]
    public function runs(): \Illuminate\Support\Collection { return app(TabularPreparationService::class)->runs(auth()->user()); }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Built-in pipelines', 'url' => route('processing.pipelines.index')], ['label' => 'Tabular dataset preparation']]" />
    <x-layout.page-header eyebrow="Data processing" title="Tabular dataset preparation" description="Headered UTF-8 comma-delimited CSV with text fields. Configure, preview, execute and deliberately admit." />
    <div class="flex flex-wrap gap-3">
        @can('manage:ingestion-pipelines')<x-ui.button :href="route('processing.tabular.create')">New configuration draft</x-ui.button>@endcan
        @if (auth()->user()->can('execute:tabular-preparation') || auth()->user()->can('manage:ingestion-pipelines'))<x-ui.button :href="route('processing.tabular.start')" variant="secondary">Preview or start a run</x-ui.button>@else<p class="text-sm text-muted">Ask an administrator for tabular execution permission.</p>@endif
    </div>
    <x-ui.panel title="Configuration revisions">
        @forelse ($this->revisions as $revision)
            <div wire:key="revision-{{ $revision->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3">
                <p>{{ $revision->name }} · #{{ $revision->id }} · {{ $revision->status }}</p>
                <x-ui.button variant="secondary" :href="route('processing.tabular.edit', $revision)">Inspect revision</x-ui.button>
            </div>
        @empty
            <x-ui.empty-state title="No accessible revisions" description="A manager must configure a lake series you are authorized to use." icon="sources" />
        @endforelse
    </x-ui.panel>
    <x-ui.panel title="Recent runs">
        @forelse ($this->runs as $run)
            <div wire:key="run-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3">
                <p>Run #{{ $run->id }} · {{ $run->status }} · {{ $run->created_at }}</p>
                <x-ui.button variant="secondary" :href="route('processing.tabular.show', $run)">Inspect run</x-ui.button>
            </div>
        @empty
            <x-ui.empty-state title="No accessible runs" description="Explicitly start a run using an available configuration revision." icon="sources" />
        @endforelse
    </x-ui.panel>
</div>

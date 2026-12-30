<?php

use App\Services\Processing\ProcessingWorkflowService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function workflows(): \Illuminate\Support\Collection
    {
        return app(ProcessingWorkflowService::class)->workflows(auth()->user());
    }

    #[Computed]
    public function runs(): \Illuminate\Support\Collection
    {
        return app(ProcessingWorkflowService::class)->runs(auth()->user());
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data processing'], ['label' => 'Custom workflows']]" />
    <x-layout.page-header eyebrow="Data processing" title="Custom workflows" description="Choose a saved recipe for authorized Data lake inputs. Creating a workflow does not run it.">
        @can('manage:ingestion-pipelines')
            <x-slot:actions>
                <x-ui.button :href="route('processing.workflows.create')">New workflow</x-ui.button>
            </x-slot:actions>
        @endcan
    </x-layout.page-header>
    <x-ui.panel title="Saved workflows" description="Each version pins its processing steps. Select a workflow to bind lake versions and start a run.">
        @forelse ($this->workflows as $workflow)
            <div wire:key="workflow-{{ $workflow->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3 first:pt-0 last:pb-0">
                <div>
                    <p class="text-sm font-semibold text-foreground">{{ $workflow->name }} · v{{ $workflow->version }}</p>
                    <p class="mt-1 text-xs text-muted">{{ count($workflow->inputs) }} {{ count($workflow->inputs) === 1 ? 'input' : 'inputs' }} · {{ count($workflow->steps) }} {{ count($workflow->steps) === 1 ? 'step' : 'steps' }} · {{ count($workflow->outputs) }} selected {{ count($workflow->outputs) === 1 ? 'output' : 'outputs' }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-ui.button variant="secondary" :href="route('processing.workflows.show', $workflow)">View details</x-ui.button>
                    <x-ui.button :href="route('processing.workflows.start', $workflow)">Run workflow</x-ui.button>
                </div>
            </div>
        @empty
            <x-ui.empty-state title="No custom workflows" description="A manager can create a versioned workflow before anyone runs it." icon="sources" />
        @endforelse
    </x-ui.panel>
    <x-ui.panel title="Your processing runs">
        @forelse ($this->runs as $run)
            <div wire:key="run-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3 first:pt-0 last:pb-0">
                <p class="text-sm text-foreground">Run #{{ $run->id }} · {{ str($run->status)->lower()->headline() }}</p>
                <x-ui.button variant="secondary" :href="route('processing.runs.show', $run)">Inspect run</x-ui.button>
            </div>
        @empty
            <x-ui.empty-state title="No runs yet" description="Run a configured workflow to see its results and findings here." icon="sources" />
        @endforelse
    </x-ui.panel>
    @can('manage:ingestion-pipelines')
        <p class="text-sm text-muted">Need to map source columns? <a class="font-medium text-primary underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('processing.workflows.mappings.index') }}" wire:navigate>Manage field mappings</a>.</p>
    @endcan
</div>

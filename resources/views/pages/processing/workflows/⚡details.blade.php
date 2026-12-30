<?php

use App\Models\ProcessingWorkflow;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $workflowId;

    public function mount(ProcessingWorkflow $workflow): void
    {
        abort_unless($workflow->country_code === auth()->user()->country_code, 404);
        $this->workflowId = $workflow->id;
    }

    #[Computed]
    public function workflow(): ProcessingWorkflow
    {
        return ProcessingWorkflow::query()->where('country_code', auth()->user()->country_code)->findOrFail($this->workflowId);
    }
};
?>

<div class="space-y-6">
    @php($workflow = $this->workflow)
    <x-layout.breadcrumbs :items="[['label' => 'Custom workflows', 'url' => route('processing.workflows.index')], ['label' => $workflow->name]]" />
    <x-layout.page-header eyebrow="Data processing" :title="$workflow->name" :description="'Saved workflow · version '.$workflow->version">
        <x-slot:actions><x-ui.button :href="route('processing.workflows.start', $workflow)">Run workflow</x-ui.button></x-slot:actions>
    </x-layout.page-header>
    <x-ui.panel title="Inputs" description="Inputs are bound to accessible source versions when a run starts.">
        <dl class="space-y-3">
            @foreach ($workflow->inputs as $input)
                <div class="border-b border-border pb-3 last:border-0 last:pb-0" wire:key="input-{{ $loop->index }}">
                    <dt class="font-medium text-foreground">{{ $input['name'] }}</dt>
                    <dd class="mt-1 text-sm text-muted">{{ ($input['source'] ?? 'warehouse') === 'warehouse' ? 'Data lake' : 'Data warehouse' }} · Default version: {{ $input['default_version_id'] ?? 'Choose when running' }}</dd>
                    @if (! empty($input['required_fields']))<dd class="mt-1 break-words text-xs text-muted">Required field contract: {{ json_encode($input['required_fields'], JSON_UNESCAPED_UNICODE) }}</dd>@endif
                </div>
            @endforeach
        </dl>
    </x-ui.panel>
    <x-ui.panel title="Ordered processing steps">
        <ol class="space-y-4">
            @foreach ($workflow->steps as $step)
                <li class="border-b border-border pb-4 last:border-0 last:pb-0" wire:key="step-{{ $loop->index }}">
                    <p class="font-medium text-foreground">{{ $loop->iteration }}. {{ str($step['type'])->replace('_', ' ')->headline() }} · {{ $step['input'] ?? 'Inputs' }} → {{ $step['output'] ?? 'Output' }}</p>
                    @if (isset($step['mapping']))
                        <p class="mt-1 text-sm text-muted">Pinned mapping: {{ $step['mapping']['name'] }} · v{{ $step['mapping']['version'] }} · #{{ $step['mapping']['id'] }}</p>
                    @endif
                    <details class="mt-2 text-sm">
                        <summary class="cursor-pointer font-medium text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">View step configuration</summary>
                        <pre class="mt-2 overflow-x-auto whitespace-pre-wrap break-words rounded border border-border bg-surface-muted p-3 text-xs text-foreground">{{ json_encode($step, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    </details>
                </li>
            @endforeach
        </ol>
    </x-ui.panel>
    <x-ui.panel title="Selected outputs and admission">
        @foreach ($workflow->outputs as $output)
            <div class="border-b border-border py-3 first:pt-0 last:border-0 last:pb-0" wire:key="output-{{ $loop->index }}">
                <p class="font-medium text-foreground">{{ $output }}</p>
                @if (isset($workflow->exchange[$output]))
                    <p class="mt-1 text-sm text-muted">Warehouse admission contract · {{ $workflow->exchange[$output]['name'] ?? $workflow->exchange[$output]['dataset_key'] ?? 'Contracted output' }}</p>
                    <details class="mt-2 text-sm">
                        <summary class="cursor-pointer font-medium text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">View field and review contract</summary>
                        <pre class="mt-2 overflow-x-auto whitespace-pre-wrap break-words rounded border border-border bg-surface-muted p-3 text-xs text-foreground">{{ json_encode($workflow->exchange[$output], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    </details>
                @else
                    <p class="mt-1 text-sm text-muted">Working output only; no warehouse admission contract.</p>
                @endif
            </div>
        @endforeach
    </x-ui.panel>
</div>

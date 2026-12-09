<?php

use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeAdmissionReview;
use App\Services\Processing\StandardizationService;
use App\Services\Processing\TabularPreparationService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $runId;

    public bool $showTechnicalDetails = false;

    public function mount(int $run): void
    {
        $this->runId = $run;
        $candidate = $this->run;
        $review = ExchangeAdmissionReview::query()->where('built_in_pipeline_run_id', $candidate->id)->first();
        if ($candidate->status === 'SUCCEEDED' && $review !== null) {
            $this->redirectRoute('exchange.reviews.show', ['review' => $review->id]);
        }
    }

    #[Computed]
    public function run(): BuiltInPipelineRun
    {
        $run = BuiltInPipelineRun::findOrFail($this->runId);

        return match ($run->pipeline) {
            'standardize' => app(StandardizationService::class)->view(auth()->user(), $run),
            'tabular' => app(TabularPreparationService::class)->view(auth()->user(), $run),
            default => abort(404),
        };
    }

    public function cancel(StandardizationService $standardization, TabularPreparationService $tabular): void
    {
        $run = $this->run;
        if ($run->pipeline === 'tabular') {
            $tabular->cancel(auth()->user(), $run);
        } else {
            $standardization->cancel(auth()->user(), $run);
        }
        unset($this->run);
    }

    public function openTechnicalDetails(): void
    {
        $this->showTechnicalDetails = true;
    }

    public function closeTechnicalDetails(): void
    {
        $this->showTechnicalDetails = false;
        $this->dispatch('technical-details-closed', target: 'run-technical-details-trigger');
    }
};
?>
<div class="space-y-6" x-on:technical-details-closed.window="$nextTick(() => document.getElementById($event.detail.target)?.focus())">
    @php($run = $this->run)
    <x-layout.breadcrumbs :items="[['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'Run #'.$run->id]]" />
    <x-layout.page-header eyebrow="Data processing" :title="'Preparation run #'.$run->id" :description="'Status: '.$run->status" />
    @if (in_array($run->status, ['QUEUED', 'RUNNING'], true))
        <div wire:poll.3s role="status"><x-ui.alert variant="info" :title="$run->status">The dataset is being prepared. This page refreshes automatically.</x-ui.alert></div>
        <x-ui.button variant="danger" wire:click="cancel" wire:loading.attr="disabled">Cancel run</x-ui.button>
    @elseif ($run->status === 'FAILED')
        <x-ui.alert variant="danger" title="Run failed">No warehouse candidate was created. Review the finding below, then start a new run after the cause is resolved. The original lake file was not changed.</x-ui.alert>
        <x-ui.button variant="secondary" :href="route('processing.tabular.start', ['version' => $run->warehouse_dataset_version_id])">Start a new run</x-ui.button>
    @elseif ($run->status === 'SUCCEEDED' && $run->input->source_authorization_grant_id === null)
        <x-ui.alert variant="warning" title="Private result cannot enter independent review">The prepared result remains in this run. Ask a source manager for an active grant and collection pipeline for this source, with an independent approver authorized to access and reuse it. Then collect a new source version and start a new run. This private version and its results will not be shared automatically.</x-ui.alert>
        <x-ui.button variant="secondary" :href="route('warehouse.datasets.correction', ['corrects' => $run->warehouse_dataset_version_id])">Collect an authorized version</x-ui.button>
    @else
        <x-ui.alert variant="warning" :title="$run->status">No warehouse candidate was created from this run.</x-ui.alert>
    @endif
    <x-ui.panel title="Input and interpretation">
        <dl class="space-y-2 text-sm">
            <div><dt class="font-semibold">Lake version</dt><dd>#{{ $run->warehouse_dataset_version_id }}</dd></div>
            <div><dt class="font-semibold">Target series</dt><dd>{{ $run->configuration['target_series'] }}</dd></div>
            @if (in_array($run->configuration['format'] ?? null, ['XLS', 'XLSX'], true))
                <div><dt class="font-semibold">Worksheet rows used</dt><dd>Header {{ $run->configuration['header_row'] ?? 1 }} · Data {{ $run->configuration['first_row'] ?? 2 }}–{{ $run->configuration['last_row'] ?? 'end of sheet' }}@if (filled($run->configuration['excluded_rows'] ?? null)) · Excluded {{ $run->configuration['excluded_rows'] }}@endif</dd></div>
            @endif
            <div><dt class="font-semibold">Prepared rows</dt><dd>{{ $run->statistics['included'] ?? count($run->output) }}@if (isset($run->statistics['scanned'])) · {{ $run->statistics['scanned'] }} source rows scanned @endif</dd></div>
        </dl>
        <x-ui.button id="run-technical-details-trigger" type="button" size="compact" variant="secondary" class="mt-4" aria-haspopup="dialog" wire:click="openTechnicalDetails" wire:loading.attr="disabled" wire:target="openTechnicalDetails">View technical details</x-ui.button>
    </x-ui.panel>
    @if ($showTechnicalDetails)
        <x-ui.modal id="run-technical-details-title" title="Run technical details" description="Read-only configuration, source identity, and scan record." size="3xl" :focus-trap="true" close-action="closeTechnicalDetails">
            <div class="space-y-5">
                <div><h3 class="text-sm font-semibold text-foreground">Source checksum (SHA-256)</h3><p class="mt-1 break-all font-mono text-xs text-muted">{{ $run->input_checksum }}</p></div>
                <div><h3 class="text-sm font-semibold text-foreground">Run options</h3><pre class="mt-2 max-h-64 overflow-auto rounded-md border border-border bg-surface-muted p-3 text-xs text-foreground">{{ json_encode($run->configuration, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></div>
                <div><h3 class="text-sm font-semibold text-foreground">Runtime and scan</h3><pre class="mt-2 max-h-64 overflow-auto rounded-md border border-border bg-surface-muted p-3 text-xs text-foreground">{{ json_encode(['runtime' => $run->runtime, 'statistics' => $run->statistics], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></div>
            </div>
        </x-ui.modal>
    @endif
    @include('pages.processing.tabular._findings', ['findings' => $run->findings])
</div>

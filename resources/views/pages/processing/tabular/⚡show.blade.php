<?php

use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Services\Processing\StandardizationService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public int $runId;

    public int $page = 1;

    public function mount(int $run): void
    {
        $this->runId = $run;
    }

    #[Computed]
    public function run(): BuiltInPipelineRun
    {
        return app(StandardizationService::class)->view(auth()->user(), BuiltInPipelineRun::findOrFail($this->runId));
    }

    #[Computed]
    public function review(): ?ExchangeAdmissionReview
    {
        return ExchangeAdmissionReview::query()->where('built_in_pipeline_run_id', $this->run->id)->first();
    }

    #[Computed]
    public function admitted(): ?ExchangeDataset
    {
        return ExchangeDataset::query()->where('built_in_pipeline_run_id', $this->run->id)->first();
    }

    public function cancel(StandardizationService $service): void
    {
        $service->cancel(auth()->user(), $this->run);
        unset($this->run);
    }

    public function changePage(int $page): void
    {
        $this->page = max(1, min($page, (int) max(1, ceil(count($this->run->output) / 100))));
    }
};
?>
<div class="space-y-6">
    @php($run = $this->run)
    <x-layout.breadcrumbs :items="[['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'Run #'.$run->id]]" />
    <x-layout.page-header eyebrow="Data processing" :title="'Preparation run #'.$run->id" :description="'Status: '.$run->status" />
    @if (in_array($run->status, ['QUEUED', 'RUNNING'], true))
        <div wire:poll.3s role="status"><x-ui.alert variant="info" :title="$run->status">The dataset is being prepared. This page refreshes automatically.</x-ui.alert></div>
        <x-ui.button variant="danger" wire:click="cancel" wire:loading.attr="disabled">Cancel run</x-ui.button>
    @elseif ($this->admitted)
        <x-ui.alert variant="success" title="Approved and admitted">The dataset was admitted to the warehouse. It was not published or selected as current.</x-ui.alert>
        <x-ui.button variant="secondary" :href="route('exchange.datasets.show', $this->admitted)">Inspect warehouse dataset</x-ui.button>
    @elseif ($this->review)
        <x-ui.alert :variant="$this->review->status === 'REJECTED' ? 'danger' : 'warning'" :title="$this->review->status === 'REJECTED' ? 'Rejected' : 'Awaiting independent approval'">
            @if ($this->review->status === 'REJECTED')
                {{ implode(' ', $this->review->findings) }}
            @else
                You cannot approve your own run. Ask an administrator to give a different reviewer approval permission and access to this source grant.
                That reviewer opens Data warehouse, then Admission reviews, selects this candidate, records their finding, and chooses Approve and admit.
                Until then it remains a pending candidate, not an admitted warehouse dataset.
            @endif
        </x-ui.alert>
    @elseif ($run->status === 'FAILED')
        <x-ui.alert variant="danger" title="Run failed">No warehouse candidate was created. Review the finding below, then start a new run after the cause is resolved. The original lake file was not changed.</x-ui.alert>
        <x-ui.button variant="secondary" :href="route('processing.tabular.start', ['version' => $run->warehouse_dataset_version_id])">Start a new run</x-ui.button>
    @else
        <x-ui.alert variant="warning" :title="$run->status">No warehouse candidate was created from this run.</x-ui.alert>
    @endif
    @if (($run->statistics['rounded_cells'] ?? 0) > 0)
        <x-ui.alert variant="info" title="Decimal values rounded">{{ $run->statistics['rounded_cells'] }} values were rounded half up to their selected decimal places. The preserved original was not changed.</x-ui.alert>
    @endif
    <x-ui.panel title="Input and interpretation">
        <dl class="space-y-2 break-all text-sm">
            <div><dt class="font-semibold">Lake version</dt><dd>#{{ $run->warehouse_dataset_version_id }} · SHA-256 {{ $run->input_checksum }}</dd></div>
            <div><dt class="font-semibold">Target series</dt><dd>{{ $run->configuration['target_series'] }}</dd></div>
            @if (in_array($run->configuration['format'] ?? null, ['XLS', 'XLSX'], true))
                <div><dt class="font-semibold">Worksheet rows used</dt><dd>Header {{ $run->configuration['header_row'] ?? 1 }} · Data {{ $run->configuration['first_row'] ?? 2 }}–{{ $run->configuration['last_row'] ?? 'end of sheet' }}@if (filled($run->configuration['excluded_rows'] ?? null)) · Excluded {{ $run->configuration['excluded_rows'] }}@endif</dd></div>
            @endif
            <div><dt class="font-semibold">Run options</dt><dd>{{ json_encode($run->configuration, JSON_UNESCAPED_UNICODE) }}</dd></div>
            <div><dt class="font-semibold">Runtime and scan</dt><dd>{{ json_encode(['runtime' => $run->runtime, 'statistics' => $run->statistics], JSON_UNESCAPED_UNICODE) }}</dd></div>
        </dl>
    </x-ui.panel>
    @include('pages.processing.tabular._findings', ['findings' => $run->findings])
    @include('pages.processing.tabular._table', ['rows' => array_slice($run->output, ($page - 1) * 100, 100)])
    @if (count($run->output) > 100)
        <div class="flex items-center gap-3"><x-ui.button variant="secondary" wire:click="changePage({{ $page - 1 }})" :disabled="$page <= 1">Previous</x-ui.button><span>Page {{ $page }} of {{ (int) ceil(count($run->output) / 100) }}</span><x-ui.button variant="secondary" wire:click="changePage({{ $page + 1 }})" :disabled="$page >= ceil(count($run->output) / 100)">Next</x-ui.button></div>
    @endif
</div>

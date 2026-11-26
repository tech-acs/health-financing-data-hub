<?php
use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeDataset;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\TabularPreparationService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked] public int $runId;
    public int $page = 1;
    public function mount(int $run): void { $this->runId = $run; }
    #[Computed]
    public function run(): BuiltInPipelineRun { return app(TabularPreparationService::class)->view(auth()->user(), BuiltInPipelineRun::findOrFail($this->runId)); }
    #[Computed]
    public function admitted(): ?ExchangeDataset {
        if (! auth()->user()->can('view:exchange-datasets')) { return null; }
        $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $this->run->id)->first();
        return $dataset === null ? null : app(ExchangeDatasetService::class)->detail(auth()->user(), $dataset);
    }
    public function cancel(TabularPreparationService $service): void { $service->cancel(auth()->user(), $this->run); unset($this->run); }
    public function admit(ExchangeDatasetService $service): void { $service->admitBuiltIn(auth()->user(), $this->run); unset($this->admitted); }
    public function changePage(int $page): void { $this->page = max(1, min($page, (int) max(1, ceil(count($this->run->output) / 100)))); }
};
?>
<div class="space-y-6">
    @php($run = $this->run)
    <x-layout.breadcrumbs :items="[['label' => 'Tabular dataset preparation', 'url' => route('processing.tabular.index')], ['label' => 'Run #'.$run->id]]" />
    <x-layout.page-header eyebrow="Data processing" :title="'Preparation run #'.$run->id" :description="'Status: '.$run->status" />
    @if ($errors->any())<x-ui.alert variant="danger" title="Action needs attention"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    @if ($run->getAttribute('audit_redacted'))
        <x-ui.alert variant="warning" title="Metadata only">Source disclosure is not authorized. Input details, findings, configuration and output are hidden.</x-ui.alert>
        <x-ui.panel title="Run metadata">
            <dl class="space-y-2 text-sm">
                <div><dt class="font-semibold">Actor</dt><dd>User #{{ $run->executed_by_user_id }}</dd></div>
                <div><dt class="font-semibold">Started</dt><dd>{{ $run->started_at ?? 'Not started' }}</dd></div>
                <div><dt class="font-semibold">Completed</dt><dd>{{ $run->completed_at ?? 'Not completed' }}</dd></div>
            </dl>
        </x-ui.panel>
    @else
    @if (in_array($run->status, ['QUEUED', 'RUNNING'], true))
        <div wire:poll.3s role="status"><x-ui.alert variant="info" :title="$run->status">Background execution is pending or in progress. This page refreshes automatically.</x-ui.alert></div>
        @can('execute:tabular-preparation')<x-ui.button variant="danger" wire:click="cancel" wire:loading.attr="disabled">Cancel run</x-ui.button>@endcan
    @elseif ($run->status === 'SUCCEEDED')
        @if ($this->admitted)
            <x-ui.alert variant="success" title="Admitted">Admission neither publishes this dataset nor selects it as current.</x-ui.alert>
            <x-ui.button variant="secondary" :href="route('exchange.datasets.show', $this->admitted)">Inspect warehouse dataset</x-ui.button>
        @elseif ($run->configuration['requires_review'])
            <x-ui.alert variant="warning" title="Review required — admission blocked">Independent review support is not yet available for this candidate.</x-ui.alert>
        @else
            <x-ui.alert variant="success" title="Eligible candidate">Execution has not admitted, published or selected this candidate as current.</x-ui.alert>
            @can('admit:tabular-datasets')<x-ui.button wire:click="admit" wire:loading.attr="disabled">Request warehouse admission</x-ui.button>@else<p class="text-sm text-muted">Separate admission permission is required. Catalogue viewing is insufficient.</p>@endcan
        @endif
    @else
        <x-ui.alert variant="warning" :title="$run->status">No admissible output exists. Correct the source or configuration if needed, then explicitly start another run.</x-ui.alert>
    @endif
    <p wire:loading role="status" class="text-sm text-muted">Checking current rights and run status…</p>
    <x-ui.panel title="Provenance and completion">
        <dl class="space-y-2 break-all text-sm">
            <div><dt class="font-semibold">Pinned lake version</dt><dd>#{{ $run->warehouse_dataset_version_id }} · SHA-256 {{ $run->input_checksum }}</dd></div>
            <div><dt class="font-semibold">Configuration</dt><dd>#{{ $run->tabular_preparation_revision_id }} · SHA-256 {{ $run->configuration_version }}</dd></div>
            <div><dt class="font-semibold">Actor</dt><dd>User #{{ $run->executed_by_user_id }}</dd></div>
            <div><dt class="font-semibold">Scan</dt><dd>{{ ($run->statistics['scan_complete'] ?? false) ? 'Complete' : 'Incomplete — counts are partial' }} · {{ $run->statistics['scanned'] ?? 0 }} scanned · {{ $run->statistics['included'] ?? 0 }} included</dd></div>
            <div><dt class="font-semibold">Metadata assurance</dt><dd>{{ $run->statistics['metadata_assurance'] ?? 'UNVERIFIED' }}</dd></div>
            <div><dt class="font-semibold">CSV interpretation</dt><dd>{{ $run->configuration['parser']['encoding'] }} · {{ $run->configuration['parser']['delimiter'] === "\t" ? 'Tab' : $run->configuration['parser']['delimiter'] }} · {{ $run->configuration['parser']['header_record'] === null ? 'Headerless — manager acknowledged weaker structural assurance' : 'Header record '.$run->configuration['parser']['header_record'] }}</dd></div>
        </dl>
        <details class="mt-4"><summary class="cursor-pointer font-semibold focus-visible:outline focus-visible:outline-primary">Runtime, effective limits, interpretation and lineage</summary>
            <pre class="mt-3 overflow-x-auto whitespace-pre-wrap break-all text-xs">{{ json_encode(['runtime' => $run->runtime, 'configuration' => $run->configuration, 'statistics' => $run->statistics], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
        </details>
    </x-ui.panel>
    @include('pages.processing.tabular._findings', ['findings' => $run->findings])
    @if ($run->statistics['findings_truncated'] ?? false)<p class="text-sm text-warning">Detailed findings were truncated; issue counts remain available above.</p>@endif
    @include('pages.processing.tabular._table', ['rows' => array_slice($run->output, (max(1, $page) - 1) * 100, 100)])
    @if (count($run->output) > 100)
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.button variant="secondary" wire:click="changePage({{ $page - 1 }})" :disabled="$page <= 1">Previous</x-ui.button>
            <span>Page {{ $page }} of {{ (int) ceil(count($run->output) / 100) }}</span>
            <x-ui.button variant="secondary" wire:click="changePage({{ $page + 1 }})" :disabled="$page >= ceil(count($run->output) / 100)">Next</x-ui.button>
        </div>
    @endif
    @endif
</div>

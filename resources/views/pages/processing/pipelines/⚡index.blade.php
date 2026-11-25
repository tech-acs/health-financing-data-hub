<?php

use App\Models\BuiltInPipelineRun;
use App\Models\SourceSubmission;
use App\Services\Processing\BuiltInPipelineService;
use App\Services\Exchange\ExchangeDatasetService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $pipeline = 'provider-register';
    public ?int $versionId = null;
    public string $idColumn = 'provider_id';
    public string $nameColumn = 'provider_name';
    public ?int $runId = null;
    public int $outputPage = 1;
    public ?int $admittedDatasetId = null;
    public bool $unavailableInput = false;

    public function mount(?int $run = null): void
    {
        $this->runId = $run;
        $requestedVersion = request()->integer('version');
        if ($requestedVersion > 0) {
            if ($this->inputs->contains('id', $requestedVersion)) {
                $this->versionId = $requestedVersion;
            } else {
                $this->unavailableInput = true;
            }
        }
    }

    #[Computed]
    public function inputs()
    {
        return app(BuiltInPipelineService::class)->inputs(auth()->user());
    }

    #[Computed]
    public function runs()
    {
        return app(BuiltInPipelineService::class)->runs(auth()->user());
    }

    #[Computed]
    public function selectedRun(): ?BuiltInPipelineRun
    {
        return $this->runId === null ? null : app(BuiltInPipelineService::class)->view(auth()->user(), BuiltInPipelineRun::findOrFail($this->runId));
    }

    #[Computed]
    public function admittedDataset(): ?\App\Models\ExchangeDataset
    {
        if ($this->selectedRun === null || ! auth()->user()->can('view:exchange-datasets')) {
            return null;
        }

        return app(ExchangeDatasetService::class)->admittedBuiltInDataset(auth()->user(), $this->selectedRun);
    }

    public function updatedVersionId(): void
    {
        $this->unavailableInput = false;
    }

    public function execute(BuiltInPipelineService $service): void
    {
        $this->validate(['versionId' => ['required', 'integer']]);
        $this->admittedDatasetId = null;
        $run = $service->execute(auth()->user(), $this->pipeline, $this->versionId, ['id_column' => $this->idColumn, 'name_column' => $this->nameColumn]);
        $this->runId = $run->id;
        $this->outputPage = 1;
        unset($this->runs, $this->selectedRun);
    }

    public function changeOutputPage(int $page): void
    {
        $total = count($this->selectedRun?->output ?? []);
        $this->outputPage = max(1, min($page, (int) max(1, ceil($total / 100))));
    }

    public function admit(ExchangeDatasetService $exchange): void
    {
        $run = $this->selectedRun;
        if ($run === null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['admission' => 'Select a run before submitting an output.']);
        }
        $this->admittedDatasetId = $exchange->admitBuiltIn(auth()->user(), $run)->id;
        unset($this->admittedDataset);
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data processing'], ['label' => 'Built-in pipelines']]" />
    <x-layout.page-header eyebrow="Data processing" title="Built-in pipelines" description="Explicitly prepare a pinned Data lake version. Collection never starts processing automatically." />
    <p class="text-sm text-muted">Data lake uses configured collection pipelines to preserve sources. Data processing uses built-in pipelines to prepare selected lake versions for warehouse admission.</p>
    <x-ui.panel title="Tabular dataset preparation" description="Prepare a CSV using an immutable manager-declared text contract, then deliberately request warehouse admission.">
        <x-ui.button :href="route('processing.tabular.index')" variant="secondary">Tabular dataset preparation</x-ui.button>
    </x-ui.panel>
    @if ($unavailableInput)
        <x-ui.alert variant="warning" title="Lake version unavailable">This version is not an available input. It may be incompatible or your source access may have changed. Select an available CSV version or ask a source manager for access.</x-ui.alert>
    @endif
    @if ($errors->any())
        <x-ui.alert variant="danger" title="Run needs attention">
            <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </x-ui.alert>
    @endif
    <x-ui.panel title="Start a run" description="Provider register preparation maps two UTF-8 CSV columns to provider ID and name. Inputs are limited to 10 MB and 10,000 rows.">
        @if ($this->inputs->isEmpty())
            <x-ui.empty-state title="No compatible lake versions" description="Collect a CSV in the Data lake to start a run." icon="sources" />
            @can('create', SourceSubmission::class)
                <x-ui.button :href="route('warehouse.datasets.create')" variant="secondary">Collect a source</x-ui.button>
            @else
                <p class="text-sm text-muted">Ask an authorized user to collect a source.</p>
            @endcan
        @else
            <form wire:submit="execute" class="space-y-4">
                <x-ui.select id="pipeline" label="Pipeline" wire:model="pipeline"><option value="provider-register">Provider register preparation (v1.0.0)</option></x-ui.select>
                <x-ui.select id="input-version" label="Pinned lake version" wire:model.live="versionId" required>
                    <option value="">Select a version</option>
                    @foreach ($this->inputs as $input)
                        <option value="{{ $input->id }}">{{ $input->edition->series->name }} — {{ $input->edition->coverage }} — v{{ $input->version_number }} (#{{ $input->id }})</option>
                    @endforeach
                </x-ui.select>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ui.input id="id-column" label="Provider ID source column" wire:model="idColumn" required />
                    <x-ui.input id="name-column" label="Provider name source column" wire:model="nameColumn" required />
                </div>
                <p wire:loading wire:target="execute" role="status" class="text-sm text-muted">Processing the selected version...</p>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="execute">Start run</x-ui.button>
            </form>
        @endif
    </x-ui.panel>
    <x-ui.panel title="Recent runs">
        @forelse ($this->runs as $run)
            <p class="py-2 text-sm"><a class="text-primary underline" href="{{ route('processing.pipelines.runs.show', $run->id) }}">Run #{{ $run->id }}</a> — {{ $run->status }} — {{ $run->created_at }}</p>
        @empty
            <x-ui.empty-state title="No runs yet" description="Explicitly start a run to see its result here." icon="sources" />
        @endforelse
    </x-ui.panel>
    @if ($this->selectedRun)
        @php($run = $this->selectedRun)
        <x-ui.panel :title="'Run #'.$run->id" :description="'Status: '.$run->status">
            @if ($admittedDatasetId && $this->admittedDataset)
                <x-ui.alert variant="success" title="Admitted to the Data warehouse">The output passed its dataset checks. <a class="underline" href="{{ route('exchange.datasets.show', $this->admittedDataset) }}">Inspect the dataset</a>.</x-ui.alert>
            @elseif ($this->admittedDataset)
                <x-ui.button variant="secondary" :href="route('exchange.datasets.show', $this->admittedDataset)">Inspect admitted dataset in the Data warehouse</x-ui.button>
            @endif
            <dl class="space-y-1 text-sm text-muted">
                <div><dt class="inline font-semibold text-foreground">Pipeline:</dt> <dd class="inline">{{ $run->pipeline }} v{{ $run->pipeline_version }}</dd></div>
                <div><dt class="inline font-semibold text-foreground">Input:</dt> <dd class="inline">Lake version #{{ $run->warehouse_dataset_version_id }} — SHA-256 {{ $run->input_checksum }}</dd></div>
                <div><dt class="inline font-semibold text-foreground">Configuration version:</dt> <dd class="inline break-all">{{ $run->configuration_version }}</dd></div>
                <div><dt class="inline font-semibold text-foreground">Mapping:</dt> <dd class="inline">ID: {{ $run->configuration['id_column'] }}; name: {{ $run->configuration['name_column'] }}</dd></div>
            </dl>
            <h3 class="mt-4 font-semibold text-foreground">Findings</h3>
            <ul class="list-disc pl-5 text-sm text-muted">@foreach ($run->findings as $finding)<li>{{ $finding }}</li>@endforeach</ul>
            @if ($run->status === 'SUCCEEDED' && auth()->user()->can('view:exchange-datasets'))
                <div class="mt-4"><x-ui.button type="button" wire:click="admit" wire:loading.attr="disabled" wire:target="admit">Submit for warehouse admission</x-ui.button></div>
                <p wire:loading wire:target="admit" role="status" class="text-sm text-muted">Checking the prepared output...</p>
            @elseif ($run->status === 'SUCCEEDED')
                <p class="mt-4 text-sm text-muted">Warehouse admission requires dataset catalogue permission. Ask an administrator for access.</p>
            @endif
            @if ($run->output)
                <h3 class="mt-4 font-semibold text-foreground">Prepared output</h3>
                <x-data.table><table class="min-w-full text-left text-sm"><thead><tr><th class="px-4 py-2">Provider ID</th><th class="px-4 py-2">Provider name</th><th class="px-4 py-2">Source record</th></tr></thead><tbody>
                    @foreach (array_slice($run->output, (max(1, $outputPage) - 1) * 100, 100) as $row)<tr class="border-t border-border"><td class="px-4 py-2">{{ $row['data']['provider_id'] }}</td><td class="px-4 py-2">{{ $row['data']['provider_name'] }}</td><td class="px-4 py-2">{{ $row['lineage']['record'] }}</td></tr>@endforeach
                </tbody></table></x-data.table>
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <x-ui.button type="button" variant="secondary" wire:click="changeOutputPage({{ $outputPage - 1 }})" :disabled="$outputPage <= 1">Previous</x-ui.button>
                    <span class="text-sm text-muted">Page {{ $outputPage }} of {{ (int) ceil(count($run->output) / 100) }}</span>
                    <x-ui.button type="button" variant="secondary" wire:click="changeOutputPage({{ $outputPage + 1 }})" :disabled="$outputPage >= ceil(count($run->output) / 100)">Next</x-ui.button>
                </div>
            @endif
        </x-ui.panel>
    @endif
</div>

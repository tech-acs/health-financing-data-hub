<?php

use App\Models\BuiltInPipelineRun;
use App\Services\Processing\PassThroughService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?int $versionId = null;

    public ?BuiltInPipelineRun $selectedRun = null;

    public function mount(?BuiltInPipelineRun $run = null): void
    {
        if ($run !== null) {
            $this->selectedRun = app(PassThroughService::class)->view(auth()->user(), $run);
        } elseif (request()->integer('version') > 0) {
            $this->versionId = request()->integer('version');
        }
    }

    #[Computed]
    public function inputs(): \Illuminate\Support\Collection
    {
        return app(PassThroughService::class)->inputs(auth()->user());
    }

    #[Computed]
    public function runs(): \Illuminate\Support\Collection
    {
        return app(PassThroughService::class)->runs(auth()->user());
    }

    public function execute(PassThroughService $service): void
    {
        $this->authorize('execute:tabular-preparation');
        $this->validate(['versionId' => ['required', 'integer']]);
        abort_unless($this->inputs->contains('id', $this->versionId), 403);
        $run = $service->run(auth()->user(), $this->versionId);
        $this->redirectRoute('processing.pass-through.show', ['run' => $run->id]);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Built-in pipelines', 'url' => route('processing.pipelines.index')], ['label' => 'Pass-through']]" />
    <x-layout.page-header eyebrow="Data processing" title="Pass-through" description="No processing or transformation takes place. The pipeline validates the original CSV and admits the same field names and values to the warehouse." />
    <x-ui.alert variant="info" title="What pass-through does—and does not do">
        It checks the CSV structure, source authorization, and warehouse admission rules. It does not rename columns, convert values, map SHA codes, or alter the original file. Invalid input is blocked, not corrected.
    </x-ui.alert>

    @if ($selectedRun)
        <x-ui.panel title="Run #{{ $selectedRun->id }}" description="Source lake version #{{ $selectedRun->warehouse_dataset_version_id }} · {{ $selectedRun->status }}">
            @if ($selectedRun->status === 'SUCCEEDED')
                <x-ui.alert variant="success" title="Admitted without transformation">The unchanged CSV rows were admitted to the Data warehouse. Select the admitted dataset on the NHA working report page.</x-ui.alert>
                <div class="mt-4"><x-ui.button :href="route('applications.nha.report')" variant="secondary">Open NHA working report</x-ui.button></div>
            @elseif ($selectedRun->status === 'FAILED')
                <x-ui.alert variant="danger" title="Pass-through blocked">{{ $selectedRun->findings[0]['message'] ?? 'The input could not be admitted.' }}</x-ui.alert>
            @endif
        </x-ui.panel>
    @endif

    @can('execute:tabular-preparation')
        @can('admit:tabular-datasets')
            <x-ui.panel title="Run pass-through" description="Choose an already-classified CSV version in the Data lake. No mapping or column settings are needed.">
                @if ($this->inputs->isEmpty())
                    <x-ui.empty-state title="No accessible CSV versions" description="Collect an authorized CSV in the Data lake first. The source grant must permit transformation and reuse for warehouse admission." icon="sources" />
                @else
                    <form wire:submit="execute" class="space-y-4">
                        <x-ui.select id="pass-through-version" label="Data lake version" wire:model="versionId" required>
                            <option value="">Select a CSV version</option>
                            @foreach ($this->inputs as $input)
                                <option value="{{ $input->id }}">#{{ $input->id }} · {{ $input->edition->series->name }} · {{ $input->edition->coverage }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="execute">Validate and pass through unchanged</x-ui.button>
                    </form>
                @endif
            </x-ui.panel>
        @else
            <x-ui.alert variant="info" title="Admission permission required">An authorized warehouse operator must run pass-through admission.</x-ui.alert>
        @endcan
    @else
        <x-ui.alert variant="info" title="Processing permission required">You need permission to run built-in pipelines.</x-ui.alert>
    @endcan

    <x-ui.panel title="Recent runs">
        @forelse ($this->runs as $run)
            <div wire:key="run-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-3 border-b border-border py-3">
                <p class="text-sm text-foreground">Run #{{ $run->id }} · {{ $run->status }} · lake version #{{ $run->warehouse_dataset_version_id }}</p>
                <x-ui.button variant="secondary" :href="route('processing.pass-through.show', $run)">Inspect run</x-ui.button>
            </div>
        @empty
            <x-ui.empty-state title="No pass-through runs" description="Choose an authorized CSV version to validate and admit without transformation." icon="sources" />
        @endforelse
    </x-ui.panel>
</div>

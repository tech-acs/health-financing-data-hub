<?php

use App\Models\ProcessingWorkflow;
use App\Services\Processing\HaptHandoffService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?int $versionId = null;
    public ?int $workflowId = null;
    public string $name = '';
    public string $targetSeries = '';
    public string $amountColumn = '';
    public string $currencyColumn = '';
    public string $budgetColumn = '';
    public string $dataType = '';
    public string $collectionMethod = '';
    public ?string $message = null;

    public function mount(): void
    {
        if (request()->integer('version') > 0) {
            $this->versionId = request()->integer('version');
        }
    }

    #[Computed]
    public function inputs(): \Illuminate\Support\Collection
    {
        return app(HaptHandoffService::class)->inputs(auth()->user());
    }

    #[Computed]
    public function workflows(): \Illuminate\Support\Collection
    {
        $service = app(HaptHandoffService::class);

        $available = $this->inputs->pluck('id')->all();

        return ProcessingWorkflow::query()->latest('id')->limit(100)->get()
            ->filter(fn (ProcessingWorkflow $workflow): bool => $service->isHaptWorkflow($workflow)
                && in_array($workflow->inputs[0]['default_version_id'] ?? null, $available, true))->values();
    }

    public function configure(HaptHandoffService $service): void
    {
        $this->authorize('manage:ingestion-pipelines');
        $this->validate(['versionId' => ['required', 'integer']]);
        $workflow = $service->configure(auth()->user(), (int) $this->versionId, [
            'name' => $this->name, 'target_series' => $this->targetSeries,
            'amount_column' => $this->amountColumn, 'currency_column' => $this->currencyColumn,
            'budget_column' => $this->budgetColumn, 'data_type' => $this->dataType,
            'collection_method' => $this->collectionMethod,
        ]);
        $this->workflowId = $workflow->id;
        $this->message = 'HAPT handoff recipe saved. Start its run below.';
        unset($this->workflows);
    }

    public function execute(HaptHandoffService $service): void
    {
        $this->validate(['workflowId' => ['required', 'integer']]);
        $workflow = $this->workflows->firstWhere('id', $this->workflowId);
        abort_unless($workflow !== null, 404);
        $run = $service->execute(auth()->user(), $workflow);
        $this->redirectRoute('processing.hapt.show', ['run' => $run->id]);
    }
};
?>
<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'HAPT handoff', 'url' => route('processing.hapt.index')], ['label' => 'Start']]" />
    <x-layout.page-header eyebrow="Data processing" title="Prepare a HAPT handoff" description="Configure a versioned recipe against one authorized lake original. Select source columns; no SHA classification or HAPT import occurs here." />
    @if ($message)<x-ui.alert variant="success" title="Recipe saved">{{ $message }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert variant="danger" title="Handoff needs attention"><ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>@endif
    @if (auth()->user()->can('manage:ingestion-pipelines'))
        <x-ui.panel title="Configure a recipe" description="Use the exact column names from the preserved source. HAPT data type and collection method must be verified by the study operator.">
            <form wire:submit="configure" class="space-y-4">
                <x-ui.select id="hapt-version" label="Lake original" wire:model="versionId">
                    <option value="">Select an authorized version</option>
                    @foreach ($this->inputs as $input)<option value="{{ $input->id }}">#{{ $input->id }} · {{ $input->edition->series->name }} · {{ $input->format }}</option>@endforeach
                </x-ui.select>
                @if ($this->inputs->isEmpty())<x-ui.empty-state title="No eligible lake originals" description="Collect an authorized CSV or XLSX expenditure source before configuring a handoff." icon="sources" />@endif
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ui.input id="hapt-name" label="Warehouse dataset name" wire:model="name" />
                    <x-ui.input id="hapt-target" label="Warehouse series key" wire:model="targetSeries" />
                    <x-ui.input id="hapt-amount" label="Amount column" wire:model="amountColumn" />
                    <x-ui.input id="hapt-currency" label="Currency column" wire:model="currencyColumn" />
                    <x-ui.input id="hapt-budget" label="Budget line column" wire:model="budgetColumn" />
                    <x-ui.input id="hapt-data-type" label="HAPT data type" wire:model="dataType" />
                    <x-ui.input id="hapt-method" label="HAPT data collection method" wire:model="collectionMethod" />
                </div>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="configure">Save handoff recipe</x-ui.button>
            </form>
        </x-ui.panel>
    @endif
    <x-ui.panel title="Start a run" description="The selected recipe remains pinned to its lake original. Warehouse admission requires independent review.">
        <form wire:submit="execute" class="space-y-4">
            <x-ui.select id="hapt-workflow" label="HAPT handoff recipe" wire:model="workflowId">
                <option value="">Select a recipe</option>
                @foreach ($this->workflows as $workflow)<option value="{{ $workflow->id }}">{{ $workflow->name }} · v{{ $workflow->version }} · Lake #{{ $workflow->inputs[0]['default_version_id'] }}</option>@endforeach
            </x-ui.select>
            @if ($this->workflows->isEmpty())<x-ui.empty-state title="No handoff recipes" description="A processing manager must configure a recipe before a run can start." icon="sources" />@endif
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="execute">Start handoff run</x-ui.button>
        </form>
    </x-ui.panel>
</div>

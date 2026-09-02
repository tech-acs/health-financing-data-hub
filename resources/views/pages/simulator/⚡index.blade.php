<?php

declare(strict_types=1);

use App\Enums\SimulatorRunStatus;
use App\Enums\SimulatorEnvironment;
use App\Models\SimulatorRun;
use App\Services\SimulatorRunService;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: 'all')]
    public string $statusFilter = 'all';

    public string $view = 'baselines';

    public ?string $message = null;

    public ?int $baselinePackageId = null;

    public string $selectedCells = '';

    public string $externalInputs = '[]';

    public string $parameters = '{"scenario":"baseline","unit":"ETB"}';

    public string $modelVersion = 'model-v1';

    public string $calibrationVersion = 'calibration-v1';

    public string $horizon = '2025-2030';

    public string $contractVersion = 'simulator-contract-v1';

    public string $environment = 'testing';

    private SimulatorRunService $runService;

    public function mount(): void
    {
        if (request()->routeIs('workspace.simulator.runs.create')) {
            $this->view = 'baselines';

            return;
        }
        $requestedView = (string) (request()->route('simulatorView') ?? request()->query('view', 'baselines'));
        $this->view = in_array($requestedView, ['baselines', 'runs', 'status', 'results'], true) ? $requestedView : 'baselines';
    }

    public function boot(SimulatorRunService $runService): void
    {
        $this->runService = $runService;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function index(): void
    {
        $this->view = 'baselines';
        $this->message = null;
    }

    public function submit(): void
    {
        $externalInputs = json_decode($this->externalInputs, true);
        $parameters = json_decode($this->parameters, true);
        if (! is_array($externalInputs) || ! is_array($parameters)) {
            Validator::make([], ['bundle' => ['required']])->after(fn ($validator) => $validator->errors()->add('bundle', 'External inputs and parameters must be valid JSON objects or arrays.'))->validate();
        }

        $this->runService->submit(auth()->user(), [
            'baseline_package_id' => $this->baselinePackageId,
            'selected_cells' => collect(preg_split('/\r\n|\r|\n|,/', $this->selectedCells) ?: [])->map(fn (string $cell): string => trim($cell))->filter()->values()->all(),
            'external_inputs' => $externalInputs,
            'parameters' => $parameters,
            'model_version' => $this->modelVersion,
            'calibration_version' => $this->calibrationVersion,
            'horizon' => $this->horizon,
            'contract_version' => $this->contractVersion,
            'environment' => $this->environment,
        ]);
        $this->message = 'Scenario run queued with a pinned release baseline.';
        $this->view = 'runs';
    }

    public function cancel(int $runId): void
    {
        $run = SimulatorRun::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($runId);
        $this->runService->cancel(auth()->user(), $run);
        $this->message = 'Scenario run cancelled.';
        $this->view = 'status';
    }

    #[Computed]
    public function baselines(): array
    {
        return $this->runService->availableBaselines(auth()->user());
    }

    #[Computed]
    public function runs()
    {
        return $this->runService->paginateRuns(auth()->user(), $this->search, $this->statusFilter);
    }

    #[Computed]
    public function statusCounts(): array
    {
        return $this->runService->runStatusCounts(auth()->user(), $this->search);
    }

    #[Computed]
    public function results(): array
    {
        return $this->view === 'results' ? $this->runService->results(auth()->user()) : [];
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SimulatorRun::class);

        return $this->view();
    }
};
?>

<div class="space-y-6">
    @php($breadcrumbLabels = ['baselines' => 'Approved baselines', 'runs' => 'Scenario runs', 'status' => 'Run status', 'results' => 'Modeled results'])
    <x-layout.breadcrumbs :items="[['label' => 'Simulator'], ['label' => 'Scenarios'], ['label' => $breadcrumbLabels[$view] ?? 'Approved baselines']]" />
    <x-layout.page-header eyebrow="Simulator" title="Scenario workspace" description="Pin an approved release as a baseline and submit a reproducible asynchronous scenario run." />

    @if ($message)
        <x-ui.alert variant="success" title="Simulator update">{{ $message }}</x-ui.alert>
    @endif

    <div class="flex flex-wrap gap-2 border-b border-border pb-3" role="tablist" aria-label="Simulator views">
        @foreach ([['baselines', 'Approved baselines'], ['runs', 'Scenario runs'], ['status', 'Run status'], ['results', 'Modeled results']] as [$key, $label])
            <a href="{{ route('workspace.simulator.view', ['simulatorView' => $key]) }}" wire:navigate @class(['rounded-md px-3 py-2 text-sm font-medium', 'bg-primary-soft text-primary-strong' => $view === $key, 'text-muted hover:bg-surface-muted hover:text-foreground' => $view !== $key]) aria-current="{{ $view === $key ? 'page' : 'false' }}">{{ $label }}</a>
        @endforeach
    </div>

    @if ($view === 'baselines')
        <div class="grid gap-6 xl:grid-cols-[1fr_1.1fr]">
            <x-ui.panel title="Approved baselines" description="Only explicitly current approved packages can be used for new runs.">
                <div class="space-y-3">
                    @forelse ($this->baselines as $baseline)
                        <button type="button" wire:click="$set('baselinePackageId', {{ $baseline->id }})" @class(['w-full rounded-md border p-4 text-left transition-colors', 'border-primary bg-primary-soft' => $baselinePackageId === $baseline->id, 'border-border hover:border-primary' => $baselinePackageId !== $baseline->id])>
                            <div class="flex items-start justify-between gap-3"><span class="font-semibold text-foreground">{{ $baseline->version }}</span><x-ui.badge variant="success">APPROVED / CURRENT</x-ui.badge></div>
                            <p class="mt-1 text-sm text-muted">{{ $baseline->reference_period }} · {{ data_get($baseline->scope, 'geography', 'national') }} · {{ $baseline->package_id }}</p>
                            <p class="mt-2 text-xs text-muted">{{ count($baseline->included_outputs ?? []) }} governed outputs in the pinned manifest.</p>
                        </button>
                    @empty
                        <x-ui.empty-state title="No approved baseline is available" description="A current approved release package is required before a scenario can be submitted." icon="simulator" />
                    @endforelse
                </div>
            </x-ui.panel>

            <x-ui.panel title="Pin a scenario run" description="This issue defines the contract only; scientific execution remains a separate adapter.">
                <form wire:submit="submit" class="space-y-5">
                    <div><label for="selected-cells" class="block text-sm font-medium text-foreground">Selected output codes <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span></label><textarea id="selected-cells" wire:model="selectedCells" rows="3" placeholder="One package output code per line" required class="mt-1 block w-full rounded-md border-border bg-surface text-sm text-foreground shadow-sm focus:border-primary focus:ring-primary"></textarea><p class="mt-1 text-xs text-muted">Use codes from the selected release package.</p></div>
                    <details class="rounded-md border border-border bg-surface-muted p-4"><summary class="cursor-pointer text-sm font-semibold text-foreground">Advanced configuration</summary><div class="mt-4 space-y-4"><div class="grid gap-4 sm:grid-cols-2"><div><label for="model-version" class="block text-sm font-medium text-foreground">Model version</label><input id="model-version" wire:model="modelVersion" class="mt-1 block min-h-10 w-full rounded-md border-border bg-surface text-sm text-foreground" /></div><div><label for="calibration-version" class="block text-sm font-medium text-foreground">Calibration version</label><input id="calibration-version" wire:model="calibrationVersion" class="mt-1 block min-h-10 w-full rounded-md border-border bg-surface text-sm text-foreground" /></div><div><label for="horizon" class="block text-sm font-medium text-foreground">Horizon</label><input id="horizon" wire:model="horizon" class="mt-1 block min-h-10 w-full rounded-md border-border bg-surface text-sm text-foreground" /></div><x-ui.select id="environment" label="Environment" wire:model="environment" required>@foreach (SimulatorEnvironment::cases() as $environmentOption)<option value="{{ $environmentOption->value }}">{{ str($environmentOption->value)->title() }}</option>@endforeach</x-ui.select></div><div><label for="external-inputs" class="block text-sm font-medium text-foreground">External inputs JSON</label><textarea id="external-inputs" wire:model="externalInputs" rows="3" class="mt-1 block w-full rounded-md border-border bg-surface font-mono text-xs text-foreground"></textarea></div><div><label for="parameters" class="block text-sm font-medium text-foreground">Parameters JSON</label><textarea id="parameters" wire:model="parameters" rows="3" class="mt-1 block w-full rounded-md border-border bg-surface font-mono text-xs text-foreground"></textarea></div></div></details>
                    <div class="flex justify-end"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="submit"><span wire:loading.remove wire:target="submit">Queue scenario run</span><span wire:loading wire:target="submit">Queuing run...</span></x-ui.button></div>
                    <x-ui.validation-summary title="The scenario could not be queued" />
                </form>
            </x-ui.panel>
        </div>
    @elseif ($view === 'results')
        <x-ui.panel title="Modeled results" description="Results are private, run-scoped, and never become observed SHA facts.">
            <x-data.table><table class="min-w-full divide-y divide-border text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Result</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Run</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Type</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Lineage</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->results as $result)<tr><td class="px-5 py-4 font-medium text-foreground">{{ $result->result_version }}</td><td class="px-5 py-4 text-muted">{{ $result->run?->run_id }}</td><td class="px-5 py-4"><x-ui.badge variant="info">{{ $result->data_type }} / {{ $result->value_type }}</x-ui.badge></td><td class="px-5 py-4 text-xs text-muted">{{ $result->run?->baseline_version }} · {{ $result->run?->model_version }}</td></tr>@empty<x-data.empty-row :colspan="4" title="No modeled results are available" description="Submit a scenario run to produce private, run-scoped modeled results." icon="simulator" />@endforelse</tbody></table></x-data.table>
        </x-ui.panel>
    @else
        <x-ui.panel title="{{ $view === 'runs' ? 'Scenario runs' : 'Run status' }}" description="Every run retains its exact baseline identity and bundle fingerprint.">
            <div class="mb-4 max-w-md"><x-data.search-input id="run-search" wire:model.live.debounce.300ms="search" placeholder="Run ID, baseline, or model" /></div>
            <div class="-mx-5 mb-5 border-b border-border px-5 sm:-mx-6 sm:px-6"><x-ui.tabs aria-label="Simulator run status tabs"><x-ui.tab :href="route('workspace.simulator.view', ['simulatorView' => $view, 'status' => 'all'])" wire:navigate :active="$this->statusFilter === 'all'">All <span class="text-xs font-normal text-muted">({{ $this->statusCounts['all'] }})</span></x-ui.tab>@foreach (SimulatorRunStatus::cases() as $status)<x-ui.tab :href="route('workspace.simulator.view', ['simulatorView' => $view, 'status' => $status->value])" wire:navigate :active="$this->statusFilter === $status->value">{{ str($status->value)->lower()->headline() }} <span class="text-xs font-normal text-muted">({{ $this->statusCounts[$status->value] }})</span></x-ui.tab>@endforeach</x-ui.tabs></div>
            <div class="space-y-3">@forelse ($this->runs as $run)<div class="rounded-md border border-border p-4"><div class="flex flex-wrap items-start justify-between gap-3"><div><p class="font-semibold text-foreground">{{ $run->baseline_version }} · {{ $run->model_version }}</p><p class="mt-1 text-xs text-muted">{{ $run->run_id }} · {{ $run->created_at?->toDateTimeString() }}</p></div><x-ui.badge variant="{{ match ($run->status->value) { 'SUCCEEDED' => 'success', 'FAILED', 'CANCELLED' => 'danger', 'RUNNING' => 'info', default => 'warning' } }}">{{ $run->status->value }}</x-ui.badge></div>@if ($run->failure_reason)<p class="mt-3 text-sm text-danger">{{ $run->failure_reason }}</p>@endif<p class="mt-2 text-xs text-muted">Fingerprint: {{ $run->bundle_fingerprint }}</p>@if (in_array($run->status->value, ['QUEUED', 'RUNNING'], true))<x-ui.button size="sm" variant="danger" type="button" wire:click="cancel({{ $run->id }})" wire:loading.attr="disabled" wire:target="cancel({{ $run->id }})"><span wire:loading.remove wire:target="cancel({{ $run->id }})">Cancel run</span><span wire:loading wire:target="cancel({{ $run->id }})">Cancelling...</span></x-ui.button>@endif</div>@empty<x-ui.empty-state title="No scenario runs match these filters" description="Broaden the search or status filter to see other simulator runs." icon="simulator" />@endforelse</div>@if ($this->runs->hasPages())<nav aria-label="Simulator run pagination" class="mt-4 flex items-center justify-between gap-4 border-t border-border pt-4 text-sm"><p class="text-muted">Showing {{ $this->runs->firstItem() }}–{{ $this->runs->lastItem() }} of {{ $this->runs->total() }} runs</p><div class="flex items-center gap-2"><x-ui.button type="button" size="sm" variant="secondary" wire:click="previousPage" wire:loading.attr="disabled" :disabled="$this->runs->onFirstPage()">Previous</x-ui.button><span class="text-xs text-muted" aria-current="page">Page {{ $this->runs->currentPage() }} of {{ $this->runs->lastPage() }}</span><x-ui.button type="button" size="sm" variant="secondary" wire:click="nextPage" wire:loading.attr="disabled" :disabled="! $this->runs->hasMorePages()">Next</x-ui.button></div></nav>@endif
        </x-ui.panel>
    @endif
</div>

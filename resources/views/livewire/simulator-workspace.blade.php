<div class="mt-7 space-y-6">
    @if ($message)
        <x-ui.alert variant="success">{{ $message }}</x-ui.alert>
    @endif

    <div class="flex flex-wrap gap-2 border-b border-border pb-3" role="tablist" aria-label="Simulator views">
        @foreach ([['baselines', 'Approved baselines'], ['runs', 'Scenario runs'], ['status', 'Run status'], ['results', 'Modeled results']] as [$key, $label])
            <a href="{{ route('simulator.view', ['simulatorView' => $key]) }}" @class(['rounded-md px-3 py-2 text-sm font-medium', 'bg-primary-soft text-primary-strong' => $view === $key, 'text-muted hover:bg-surface-muted hover:text-foreground' => $view !== $key]) aria-current="{{ $view === $key ? 'page' : 'false' }}">{{ $label }}</a>
        @endforeach
    </div>

    @if ($view === 'baselines')
        <div class="grid gap-6 xl:grid-cols-[1fr_1.1fr]">
            <x-ui.panel title="Approved baselines" description="Only explicitly current approved packages can be used for new runs.">
                <div class="space-y-3">
                    @forelse ($baselines as $baseline)
                        <button type="button" wire:click="$set('baselinePackageId', {{ $baseline->id }})" @class(['w-full rounded-md border p-4 text-left transition-colors', 'border-primary bg-primary-soft' => $baselinePackageId === $baseline->id, 'border-border hover:border-primary' => $baselinePackageId !== $baseline->id])>
                            <div class="flex items-start justify-between gap-3"><span class="font-semibold text-foreground">{{ $baseline->version }}</span><x-ui.badge variant="success">APPROVED / CURRENT</x-ui.badge></div>
                            <p class="mt-1 text-sm text-muted">{{ $baseline->reference_period }} · {{ data_get($baseline->scope, 'geography', 'national') }} · {{ $baseline->package_id }}</p>
                            <p class="mt-2 text-xs text-muted">{{ count($baseline->included_outputs ?? []) }} governed outputs in the pinned manifest.</p>
                        </button>
                    @empty
                        <x-ui.empty-state title="No approved baseline is available" description="A current approved Ethiopia release package is required before a scenario can be submitted." />
                    @endforelse
                </div>
            </x-ui.panel>

            <x-ui.panel title="Pin a scenario run" description="This issue defines the contract only; scientific execution remains a separate adapter.">
                <form wire:submit="submit" class="space-y-5">
                    <div><label for="selected-cells" class="block text-sm font-medium text-foreground">Selected output codes</label><textarea id="selected-cells" wire:model="selectedCells" rows="3" placeholder="One package output code per line" class="mt-1 block w-full rounded-md border-border bg-surface text-sm text-foreground shadow-sm focus:border-primary focus:ring-primary"></textarea><p class="mt-1 text-xs text-muted">Use codes from the selected release package.</p></div>
                    <div class="grid gap-4 sm:grid-cols-2"><div><label for="model-version" class="block text-sm font-medium text-foreground">Model version</label><input id="model-version" wire:model="modelVersion" class="mt-1 block w-full rounded-md border-border bg-surface text-sm text-foreground" /></div><div><label for="calibration-version" class="block text-sm font-medium text-foreground">Calibration version</label><input id="calibration-version" wire:model="calibrationVersion" class="mt-1 block w-full rounded-md border-border bg-surface text-sm text-foreground" /></div><div><label for="horizon" class="block text-sm font-medium text-foreground">Horizon</label><input id="horizon" wire:model="horizon" class="mt-1 block w-full rounded-md border-border bg-surface text-sm text-foreground" /></div><div><label for="environment" class="block text-sm font-medium text-foreground">Environment</label><input id="environment" wire:model="environment" class="mt-1 block w-full rounded-md border-border bg-surface text-sm text-foreground" /></div></div>
                    <div><label for="external-inputs" class="block text-sm font-medium text-foreground">External inputs JSON</label><textarea id="external-inputs" wire:model="externalInputs" rows="3" class="mt-1 block w-full rounded-md border-border bg-surface font-mono text-xs text-foreground"></textarea></div>
                    <div><label for="parameters" class="block text-sm font-medium text-foreground">Parameters JSON</label><textarea id="parameters" wire:model="parameters" rows="3" class="mt-1 block w-full rounded-md border-border bg-surface font-mono text-xs text-foreground"></textarea></div>
                    <div class="flex justify-end"><x-ui.button type="submit" wire:loading.attr="disabled">Queue scenario run</x-ui.button></div>
                </form>
            </x-ui.panel>
        </div>
    @elseif ($view === 'results')
        <x-ui.panel title="Modeled results" description="Results are private, run-scoped, and never become observed SHA facts.">
            <div class="overflow-x-auto"><table class="min-w-full divide-y divide-border text-left text-sm"><thead><tr class="text-xs uppercase tracking-wide text-muted"><th class="px-3 py-3">Result</th><th class="px-3 py-3">Run</th><th class="px-3 py-3">Type</th><th class="px-3 py-3">Lineage</th></tr></thead><tbody class="divide-y divide-border">@forelse ($results as $result)<tr><td class="px-3 py-3 font-medium text-foreground">{{ $result->result_version }}</td><td class="px-3 py-3 text-muted">{{ $result->run?->run_id }}</td><td class="px-3 py-3"><x-ui.badge variant="info">{{ $result->data_type }} / {{ $result->value_type }}</x-ui.badge></td><td class="px-3 py-3 text-xs text-muted">{{ $result->run?->baseline_version }} · {{ $result->run?->model_version }}</td></tr>@empty<tr><td colspan="4" class="px-3 py-8 text-center text-muted">No modeled results are available.</td></tr>@endforelse</tbody></table></div>
        </x-ui.panel>
    @else
        <x-ui.panel title="{{ $view === 'runs' ? 'Scenario runs' : 'Run status' }}" description="Every run retains its exact baseline identity and bundle fingerprint.">
            <div class="space-y-3">@forelse ($runs as $run)<div class="rounded-md border border-border p-4"><div class="flex flex-wrap items-start justify-between gap-3"><div><p class="font-semibold text-foreground">{{ $run->baseline_version }} · {{ $run->model_version }}</p><p class="mt-1 text-xs text-muted">{{ $run->run_id }} · {{ $run->created_at?->toDateTimeString() }}</p></div><x-ui.badge variant="{{ match ($run->status->value) { 'SUCCEEDED' => 'success', 'FAILED', 'CANCELLED' => 'danger', 'RUNNING' => 'info', default => 'warning' } }}">{{ $run->status->value }}</x-ui.badge></div>@if ($run->failure_reason)<p class="mt-3 text-sm text-danger">{{ $run->failure_reason }}</p>@endif<p class="mt-2 text-xs text-muted">Fingerprint: {{ $run->bundle_fingerprint }}</p>@if (in_array($run->status->value, ['QUEUED', 'RUNNING'], true))<button type="button" wire:click="cancel({{ $run->id }})" class="mt-3 text-sm font-semibold text-danger hover:underline">Cancel run</button>@endif</div>@empty<x-ui.empty-state title="No scenario runs" description="Submit a pinned bundle from the approved baselines view." />@endforelse</div>
        </x-ui.panel>
    @endif
</div>

<?php

declare(strict_types=1);

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\StatisticalReleasePackage;
use App\Services\ReleaseOutputService;
use Livewire\Component;

new class extends Component
{
    public StatisticalReleasePackage $package;

    private ReleaseOutputService $releaseOutputService;

    public function mount(StatisticalReleasePackage $package): void
    {
        $this->package = app(ReleaseOutputService::class)->packageFor(auth()->user(), $package);
    }

    public function boot(ReleaseOutputService $releaseOutputService): void
    {
        $this->releaseOutputService = $releaseOutputService;
    }

    public function export()
    {
        return $this->releaseOutputService->export(auth()->user(), $this->package);
    }

    public function render(): mixed
    {
        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Analytics & Publication'], ['label' => 'Publication'], ['label' => 'Release packages', 'url' => route('workspace.releases.view', ['releaseView' => 'catalogue'])], ['label' => 'Release package outputs']]" />
    @php
        $status = $this->package->status;
        $statusLabel = str($status->value)->lower()->headline();
        $statusVariant = $status === StatisticalReleasePackageStatus::Approved ? 'success' : ($status === StatisticalReleasePackageStatus::Review ? 'warning' : 'neutral');
    @endphp
    <x-layout.page-header eyebrow="Analytics & Publication" title="Release package outputs" description="{{ $this->package->version }} · {{ $this->package->reference_period }} · {{ $this->package->scope['geography'] ?? 'N/A' }} · {{ $statusLabel }}">
        <x-slot name="actions">
            @if ($this->package->status === StatisticalReleasePackageStatus::Approved && $this->package->is_current)
                <x-ui.button wire:click="export" wire:loading.attr="disabled" variant="secondary">Export approved package</x-ui.button>
            @endif
        </x-slot>
    </x-layout.page-header>

    <div class="flex flex-wrap items-center gap-3 text-sm">
        <x-ui.badge :variant="$statusVariant">{{ $statusLabel }}{{ $this->package->is_current ? ' / current' : '' }}</x-ui.badge>
        <span class="text-muted">Package ID: {{ $this->package->package_id }}</span>
    </div>

    <x-ui.panel title="SHA accounts" description="Account outputs retain their version, scope, row count, and reconciliation evidence.">
        <x-data.table>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm">
                    <thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Account</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Version</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Scope</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Rows</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Reconciliation</th></tr></thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($this->package->items->filter(fn ($item): bool => $item->shaAccount !== null) as $item)
                            <tr><td class="px-5 py-4 font-medium text-foreground">{{ $item->shaAccount->account_id ?? $item->output_code }}<span class="block text-xs text-muted">{{ $item->output_code }}</span></td><td class="px-5 py-4 text-muted">{{ $item->shaAccount->version }}</td><td class="px-5 py-4 text-muted">{{ $item->shaAccount->period }} / {{ str($item->shaAccount->geography)->headline() }}</td><td class="px-5 py-4 text-muted">{{ $item->shaAccount->rows->count() }}</td><td class="px-5 py-4 text-muted">{{ $item->shaAccount->reconciliationChecks->count() }} checks</td></tr>
                        @empty
                            <x-data.empty-row :colspan="5" title="No SHA accounts in this package" description="The package manifest does not include SHA account outputs." icon="accounts" />
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-data.table>
    </x-ui.panel>

    <x-ui.panel title="Indicators" description="Values retain type, limitations, source period, and lineage.">
        <x-data.table>
            <div class="overflow-x-auto">
                <table class="min-w-full text-left text-sm"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Indicator</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Value</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Type / quality</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Lineage</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->package->items->filter(fn ($item): bool => $item->derivedIndicator !== null) as $item)<tr><td class="px-5 py-4 font-medium text-foreground">{{ $item->derivedIndicator->contract?->title ?? 'Indicator title not recorded' }}<span class="block text-xs font-semibold text-primary">{{ $item->derivedIndicator->code }}</span><span class="block text-xs text-muted">{{ $item->derivedIndicator->result_version }}</span></td><td class="px-5 py-4 font-semibold text-foreground">{{ $item->derivedIndicator->display_value }} {{ $item->derivedIndicator->unit }}</td><td class="px-5 py-4 text-muted">{{ $item->derivedIndicator->data_type }} / {{ $item->derivedIndicator->quality_status->value }}</td><td class="px-5 py-4 text-xs text-muted">{{ count($item->derivedIndicator->dependency_manifest) }} pinned dependencies</td></tr>@empty<x-data.empty-row :colspan="4" title="No indicators in this package" description="The package manifest does not include derived indicator outputs." icon="indicators" />@endforelse</tbody></table>
            </div>
        </x-data.table>
    </x-ui.panel>
</div>

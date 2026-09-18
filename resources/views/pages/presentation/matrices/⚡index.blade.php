<?php

use App\Services\MatrixTableService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts.public')] class extends Component
{
    #[Url(as: 'matrix')]
    public string $selectedMatrix = 'hc_hp';
    #[Url(as: 'valuation')]
    public string $selectedValuation = 'local';
    #[Url(as: 'release')]
    public string $selectedRelease = '';
    #[Url(as: 'depth')]
    public int $hierarchyDepth = 99;
    #[Url(as: 'row', except: null)]
    public ?string $selectedRow = null;
    #[Url(as: 'column', except: null)]
    public ?string $selectedColumn = null;
    public ?array $audit = null;
    private MatrixTableService $matrixService;

    public function mount(): void
    {
        $this->selectedMatrix = request()->string('matrix')->toString() ?: 'hc_hp';
        $this->selectedValuation = request()->string('valuation')->toString() ?: 'local';
        $this->selectedRelease = request()->string('release')->toString();
        $this->hierarchyDepth = max(1, request()->integer('depth', 99));
    }

    public function boot(MatrixTableService $matrixService): void
    {
        $this->matrixService = $matrixService;
    }

    public function selectCell(string $row, string $column): void
    {
        $this->selectedRow = $row;
        $this->selectedColumn = $column;
        $this->audit = auth()->user()?->can('view:matrix-audit-lineage')
            ? $this->matrixService->audit(auth()->user(), $row, $column, $this->selectedMatrix, $this->selectedValuation, $this->selectedRelease ?: null)
            : null;
    }

    public function closeCell(): void
    {
        $this->selectedRow = null;
        $this->selectedColumn = null;
        $this->audit = null;
    }

    public function expandHierarchy(): void
    {
        $this->hierarchyDepth = 99;
    }

    public function collapseHierarchy(): void
    {
        $this->hierarchyDepth = 1;
        $this->selectedRow = null;
        $this->selectedColumn = null;
        $this->audit = null;
    }

    #[Computed]
    public function visibleRows(): array
    {
        return array_values(array_filter($this->grid->rows, fn (array $row): bool => ($row['level'] ?? 1) <= $this->hierarchyDepth));
    }

    #[Computed]
    public function visibleColumns(): array
    {
        return array_values(array_filter($this->grid->columns, fn (string $column): bool => substr_count($column, '.') + 1 <= $this->hierarchyDepth));
    }

    #[Computed]
    public function grid(): \App\Services\MatrixGridResult
    {
        return $this->matrixService->grid(auth()->user(), $this->selectedMatrix, $this->selectedValuation, $this->selectedRelease ?: null);
    }

    #[Computed]
    public function axes(): array
    {
        return $this->matrixService->availableAxes(auth()->user(), $this->selectedRelease ?: null);
    }
};
?>

<div class="matrix-print-page">
    <style>
        @media print {
            @page { size: landscape; margin: 0.75cm; }
            body:has(.matrix-print-page) { background: #fff !important; }
            body:has(.matrix-print-page) > div > header { display: none !important; }
            body:has(.matrix-print-page) main { margin: 0 !important; }
            .matrix-print-hidden { display: none !important; }
            .matrix-print-page > section { max-width: none !important; padding: 0 !important; }
            .matrix-print-panel { border: 0 !important; box-shadow: none !important; }
            .matrix-print-panel > div { padding: 0 !important; }
            .matrix-print-panel .overflow-x-auto { overflow: visible !important; }
            .matrix-print-table { width: 100% !important; min-width: 0 !important; table-layout: fixed; font-size: 8pt; }
            .matrix-print-table th,
            .matrix-print-table td { min-width: 0 !important; overflow-wrap: anywhere; padding: 0.2cm 0.15cm !important; }
            .matrix-print-table th { position: static !important; }
            .matrix-print-table thead { display: table-header-group; }
            .matrix-print-table tr { break-inside: avoid; }
        }
    </style>
    <section class="mx-auto max-w-7xl space-y-6 px-5 py-12 sm:px-8 lg:px-10 lg:py-16">
        <div class="matrix-print-hidden"><x-layout.page-header title="SHA Matrices" :description="$this->grid->rowLabel.' by '.$this->grid->columnLabel.' expenditure using the selected valuation basis from the governed release package.'">
            <x-slot name="actions"><div class="flex flex-wrap gap-2"><x-ui.button :href="route('presentation.matrices.export', ['matrix' => $selectedMatrix, 'valuation' => $selectedValuation, 'release' => $selectedRelease, 'depth' => $hierarchyDepth])" :navigate="false" download variant="secondary"><x-ui.icon name="download" size="4" /> Export Excel</x-ui.button><x-ui.button type="button" variant="secondary" x-on:click="window.print()"><x-ui.icon name="printer" size="4" /> Print</x-ui.button></div></x-slot>
        </x-layout.page-header></div>
        <div class="matrix-print-hidden flex flex-wrap items-end justify-between gap-4 border-b border-border pb-4">
            @php([$selectedRowAxis, $selectedColumnAxis] = array_pad(explode('_', $selectedMatrix, 2), 2, ''))
            <form method="get" action="{{ route('presentation.matrices') }}" class="grid w-full items-end gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(12rem,1fr)_minmax(12rem,1fr)_13rem_auto]"><input type="hidden" name="release" value="{{ $selectedRelease }}"><input type="hidden" name="depth" value="{{ $hierarchyDepth }}"><x-ui.select id="matrix-row-axis" name="row_axis" label="Row classification" x-ref="rowAxis" x-on:change="$refs.matrixKey.value = $event.target.value + '_' + $refs.columnAxis.value"><option value="">Select rows</option>@foreach ($this->axes as $axis => $label)<option value="{{ $axis }}" @selected($selectedRowAxis === $axis)>{{ strtoupper($axis) }} · {{ $label }}</option>@endforeach</x-ui.select><x-ui.select id="matrix-column-axis" name="column_axis" label="Column classification" x-ref="columnAxis" x-on:change="$refs.matrixKey.value = $refs.rowAxis.value + '_' + $event.target.value"><option value="">Select columns</option>@foreach ($this->axes as $axis => $label)<option value="{{ $axis }}" @selected($selectedColumnAxis === $axis)>{{ strtoupper($axis) }} · {{ $label }}</option>@endforeach</x-ui.select><input x-ref="matrixKey" type="hidden" name="matrix" value="{{ $selectedMatrix }}"><x-ui.select id="valuation" name="valuation" label="Valuation"><option value="local" @selected($selectedValuation === 'local')>Local currency</option><option value="usd" @selected($selectedValuation === 'usd')>USD</option><option value="che_percent" @selected($selectedValuation === 'che_percent')>Percentage of CHE</option><option value="gdp_percent" @selected($selectedValuation === 'gdp_percent')>Percentage of GDP</option></x-ui.select><x-ui.button type="submit">Apply</x-ui.button></form>
        </div>
        <div class="matrix-print-hidden flex flex-wrap items-center gap-2" aria-label="Hierarchy controls"><span class="mr-2 text-sm font-semibold text-foreground">Hierarchy depth: {{ $hierarchyDepth === 99 ? 'All' : $hierarchyDepth }}</span><x-ui.button type="button" variant="secondary" wire:click="expandHierarchy" aria-label="Expand row and column hierarchies">Expand rows and columns</x-ui.button><x-ui.button type="button" variant="secondary" wire:click="collapseHierarchy" aria-label="Collapse row and column hierarchies">Collapse rows and columns</x-ui.button></div>
        @php($matrixReason = $this->grid->reason ?? 'No eligible evidence is available.')
        @php($scope = $this->grid->package?->scope)
        @php($scopeSummary = is_array($scope) && $scope !== [] ? collect($scope)->map(fn (mixed $value, string $key): string => str($key)->replace('_', ' ')->headline().': '.(is_array($value) ? implode(', ', $value) : (string) $value))->join(' · ') : 'Not stated')
        @php($qualityAssessment = $this->grid->package?->quality_assessment)
        @php($balanceStatus = is_array($qualityAssessment) ? ($qualityAssessment['status'] ?? 'Not stated') : 'Not stated')
        <dl class="mb-4 hidden grid-cols-2 gap-x-6 gap-y-2 border-y border-border py-3 text-sm print:grid"><div><dt class="font-semibold text-foreground">Matrix</dt><dd class="text-muted">{{ $this->grid->rowLabel }} by {{ $this->grid->columnLabel }}</dd></div><div><dt class="font-semibold text-foreground">Period</dt><dd class="text-muted">{{ $this->grid->package?->reference_period ?? 'Not stated' }}</dd></div><div><dt class="font-semibold text-foreground">Scope</dt><dd class="text-muted">{{ $scopeSummary }}</dd></div><div><dt class="font-semibold text-foreground">Currency / valuation</dt><dd class="text-muted">{{ $this->grid->valuation }}</dd></div><div><dt class="font-semibold text-foreground">Release</dt><dd class="text-muted">{{ $this->grid->package?->version ?? 'Not stated' }}</dd></div><div><dt class="font-semibold text-foreground">Balance status</dt><dd class="text-muted">{{ $balanceStatus }}</dd></div></dl>
        @if (! $this->grid->available)
            <x-ui.empty-state title="Matrix evidence is unavailable" :description="$matrixReason" icon="releases" />
        @else
            <x-ui.panel class="matrix-print-panel" :title="$this->grid->rowLabel.' by '.$this->grid->columnLabel" :description="'Release '.$this->grid->package?->version.' · Valuation: '.$this->grid->valuation.' · Display precision: '.$this->grid->displayPrecision.' decimal places.'">
                <div class="overflow-x-auto rounded-md border border-border" tabindex="0" aria-label="Use the buttons to inspect a matrix cell.">
                    <table class="matrix-print-table min-w-[42rem] divide-y divide-border text-left"><caption class="sr-only">{{ $this->grid->rowLabel }} by {{ $this->grid->columnLabel }}</caption>
                        <thead class="bg-surface-muted"><tr><th scope="col" class="sticky left-0 z-10 min-w-48 border-r border-border bg-surface-muted px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">{{ $this->grid->rowLabel }}</th>@foreach ($this->visibleColumns as $column)<th scope="col" class="min-w-36 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">{{ $column }}</th>@endforeach</tr></thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($this->visibleRows as $row)
                                <tr><th scope="row" class="sticky left-0 z-[1] border-r border-border bg-surface px-4 py-3 text-sm font-medium text-foreground" style="padding-left: {{ 1 + (($row['level'] ?? 1) - 1) * 0.75 }}rem">{{ $row['label'] }}</th>
                                    @foreach ($this->visibleColumns as $column)
                                        @php($cell = $this->grid->cells[$row['code']][$column] ?? null)
                                        <td class="px-4 py-3 text-sm">@if ($cell && $cell['value'] !== null)<button type="button" wire:click="selectCell('{{ $row['code'] }}', '{{ $column }}')" class="w-full rounded-md px-2 py-1 text-left text-foreground underline-offset-4 hover:bg-primary-soft hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="Inspect {{ $row['code'] }} by {{ $column }} value"><span class="font-medium">{{ $cell['value'] }}</span><span class="mt-1 block text-xs text-muted">{{ $cell['value_type'] }} · {{ $cell['coverage'] }}</span></button>@else<span class="text-xs text-muted">Unavailable</span>@endif</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.panel>
        @endif
    </section>
    @if ($selectedRow !== null && $selectedColumn !== null)
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-foreground/30 p-0 sm:items-center sm:p-6" role="presentation">
            <section class="max-h-[90vh] w-full max-w-xl overflow-y-auto rounded-t-panel border border-border bg-surface p-6 shadow-panel sm:rounded-panel" role="dialog" aria-modal="true" aria-labelledby="matrix-cell-title" tabindex="-1" wire:keydown.escape="closeCell">
                <div class="flex items-start justify-between gap-4"><div><p class="text-xs font-bold uppercase tracking-wider text-primary">Cell audit</p><h2 id="matrix-cell-title" class="mt-2 text-xl font-semibold text-foreground">{{ $selectedRow }} by {{ $selectedColumn }}</h2></div><x-ui.icon-button label="Close cell audit" wire:click="closeCell"><x-ui.icon name="close" size="4" /></x-ui.icon-button></div>
                @php($selectedCell = $this->grid->cells[$selectedRow][$selectedColumn] ?? null)
                @if ($selectedCell)<dl class="mt-6 grid gap-4 text-sm sm:grid-cols-2"><div><dt class="text-muted">Value</dt><dd class="mt-1 font-semibold text-foreground">{{ $selectedCell['value'] ?? 'Unavailable' }} {{ $selectedCell['unit'] }}</dd></div><div><dt class="text-muted">Valuation</dt><dd class="mt-1 font-semibold text-foreground">{{ $this->grid->valuation }}</dd></div><div><dt class="text-muted">Display precision</dt><dd class="mt-1 font-semibold text-foreground">{{ $this->grid->displayPrecision }} decimal places</dd></div><div><dt class="text-muted">Value type</dt><dd class="mt-1 font-semibold text-foreground">{{ $selectedCell['value_type'] }}</dd></div><div><dt class="text-muted">Coverage</dt><dd class="mt-1 font-semibold text-foreground">{{ $selectedCell['coverage'] }}</dd></div><div><dt class="text-muted">Release</dt><dd class="mt-1 font-semibold text-foreground">{{ $this->grid->package?->version }}</dd></div></dl><div class="mt-5 border-t border-border pt-4 text-sm"><h3 class="font-semibold text-foreground">Valuation dependencies</h3>@if ($selectedCell['dependencies'] === [])<p class="mt-1 text-muted">None available</p>@else<ul class="mt-3 space-y-3">@foreach ($selectedCell['dependencies'] as $dependency)<li class="rounded-md border border-border bg-surface-muted p-3"><p class="font-semibold text-foreground">{{ str($dependency['type'] ?? 'Dependency')->replace('_', ' ')->headline() }}</p><dl class="mt-2 grid gap-x-4 gap-y-2 text-xs sm:grid-cols-2">@foreach ($dependency as $key => $value)@if ($key !== 'type')<div><dt class="text-muted">{{ str($key)->replace('_', ' ')->headline() }}</dt><dd class="mt-0.5 font-medium text-foreground">{{ is_array($value) ? implode(', ', $value) : ($value ?? 'Not stated') }}</dd></div>@endif @endforeach</dl></li>@endforeach</ul>@endif @if ($selectedCell['unavailable_reasons'] !== [])<p class="mt-3 text-danger">{{ implode(' ', $selectedCell['unavailable_reasons']) }}</p>@endif</div>@endif
                @if ($audit)<div class="mt-6 space-y-4 border-t border-border pt-5 text-sm"><h3 class="font-semibold text-foreground">Authenticated lineage</h3><p class="text-muted">{{ count($audit['canonical_facts']) }} canonical fact(s), {{ count($audit['source_decisions']) }} source decision(s), and {{ count($audit['balancing_adjustments']) }} approved balancing adjustment(s).</p><dl class="space-y-3"><div><dt class="font-medium text-foreground">Limitations</dt><dd class="mt-1 whitespace-pre-wrap text-muted">{{ json_encode($audit['limitations'], JSON_PRETTY_PRINT) }}</dd></div><div><dt class="font-medium text-foreground">Canonical facts</dt><dd class="mt-1 whitespace-pre-wrap text-muted">{{ json_encode($audit['canonical_facts'], JSON_PRETTY_PRINT) }}</dd></div><div><dt class="font-medium text-foreground">Source decisions</dt><dd class="mt-1 whitespace-pre-wrap text-muted">{{ json_encode($audit['source_decisions'], JSON_PRETTY_PRINT) }}</dd></div><div><dt class="font-medium text-foreground">Balancing adjustments</dt><dd class="mt-1 whitespace-pre-wrap text-muted">{{ json_encode($audit['balancing_adjustments'], JSON_PRETTY_PRINT) }}</dd></div></dl></div>@else<p class="mt-6 border-t border-border pt-5 text-sm text-muted">This aggregate includes cleared release provenance. Source-level lineage is restricted to authorized authenticated auditors.</p>@endif
            </section>
        </div>
    @endif
</div>

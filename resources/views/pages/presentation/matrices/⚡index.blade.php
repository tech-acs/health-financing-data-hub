<?php

use App\Services\MatrixTableService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $selectedMatrix = 'hc_hp';
    public string $selectedValuation = 'local';
    public ?string $selectedRow = null;
    public ?string $selectedColumn = null;
    public ?array $audit = null;
    private MatrixTableService $matrixService;

    public function mount(): void
    {
        $this->selectedMatrix = request()->string('matrix')->toString() ?: 'hc_hp';
        $this->selectedValuation = request()->string('valuation')->toString() ?: 'local';
    }

    public function boot(MatrixTableService $matrixService): void
    {
        $this->matrixService = $matrixService;
    }

    public function selectCell(string $row, string $column): void
    {
        $this->selectedRow = $row;
        $this->selectedColumn = $column;
        $this->audit = auth()->user()?->can('view matrix audit lineage')
            ? $this->matrixService->audit(auth()->user(), $row, $column, $this->selectedMatrix, $this->selectedValuation)
            : null;
    }

    public function closeCell(): void
    {
        $this->selectedRow = null;
        $this->selectedColumn = null;
        $this->audit = null;
    }

    #[Computed]
    public function grid(): \App\Services\MatrixGridResult
    {
        return $this->matrixService->grid(auth()->user(), $this->selectedMatrix, $this->selectedValuation);
    }
};
?>

<x-public-layout>
    <section class="mx-auto max-w-7xl space-y-8 px-5 py-12 sm:px-8 lg:px-10 lg:py-16">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.18em] text-primary">Last Mile / Analytics &amp; Publication</p>
            <div class="mt-4 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="text-4xl font-semibold tracking-tight text-foreground sm:text-5xl">Interactive Matrix Tables</h1>
                    <p class="mt-4 max-w-2xl text-lg leading-8 text-muted">{{ $this->grid->rowLabel }} by {{ $this->grid->columnLabel }} expenditure using the selected valuation basis from the governed release package.</p>
                </div>
                <x-ui.button :href="route('presentation.matrices.export', ['matrix' => $selectedMatrix, 'valuation' => $selectedValuation])" variant="secondary"><x-ui.icon name="download" size="4" /> Export CSV</x-ui.button>
            </div>
        </div>
        <nav aria-label="Matrix views" class="flex flex-wrap gap-2 border-b border-border pb-4">
            @foreach (['hc_hp' => 'HC by HP', 'hp_hf' => 'HP by HF', 'hc_hf' => 'HC by HF', 'fs_hf' => 'FS by HF (scheme revenue)'] as $matrix => $label)
                @if (app(\App\Services\PresentationModuleService::class)->matrixViews()[$matrix] ?? false)
                    <a href="{{ route('presentation.matrices', ['matrix' => $matrix, 'valuation' => $selectedValuation]) }}" class="rounded-md px-3 py-2 text-sm font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary {{ $selectedMatrix === $matrix ? 'bg-primary text-white' : 'text-muted hover:bg-surface-muted hover:text-foreground' }}" @if ($selectedMatrix === $matrix) aria-current="page" @endif>{{ $label }}</a>
                @endif
            @endforeach
        </nav>
        <form method="get" action="{{ route('presentation.matrices') }}" class="max-w-sm"><input type="hidden" name="matrix" value="{{ $selectedMatrix }}"><x-ui.select id="valuation" name="valuation" label="Valuation" hint="Underlying released totals are retained; only the displayed valuation changes."><option value="local" @selected($selectedValuation === 'local')>Local currency</option><option value="usd" @selected($selectedValuation === 'usd')>USD</option><option value="che_percent" @selected($selectedValuation === 'che_percent')>Percentage of CHE</option><option value="gdp_percent" @selected($selectedValuation === 'gdp_percent')>Percentage of GDP</option></x-ui.select><div class="mt-3"><x-ui.button type="submit">Apply valuation</x-ui.button></div></form>
        @php($matrixReason = $this->grid->reason ?? 'No eligible evidence is available.')
        @if (! $this->grid->available)
            <x-ui.empty-state title="Matrix evidence is unavailable" :description="$matrixReason" icon="releases" />
        @else
            <x-ui.panel :title="$this->grid->rowLabel.' by '.$this->grid->columnLabel" :description="'Release '.$this->grid->package?->version.' · Valuation: '.$this->grid->valuation.' · Display precision: '.$this->grid->displayPrecision.' decimal places.'">
                <div class="overflow-x-auto rounded-md border border-border" tabindex="0" aria-label="Use the buttons to inspect a matrix cell.">
                    <table class="min-w-[42rem] divide-y divide-border text-left"><caption class="sr-only">{{ $this->grid->rowLabel }} by {{ $this->grid->columnLabel }}</caption>
                        <thead class="bg-surface-muted"><tr><th scope="col" class="sticky left-0 z-10 min-w-48 border-r border-border bg-surface-muted px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">{{ $this->grid->rowLabel }}</th>@foreach ($this->grid->columns as $column)<th scope="col" class="min-w-36 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-muted">{{ $column }}</th>@endforeach</tr></thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($this->grid->rows as $row)
                                <tr><th scope="row" class="sticky left-0 z-[1] border-r border-border bg-surface px-4 py-3 text-sm font-medium text-foreground" style="padding-left: {{ 1 + (($row['level'] ?? 1) - 1) * 0.75 }}rem">{{ $row['label'] }}</th>
                                    @foreach ($this->grid->columns as $column)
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
                <div class="flex items-start justify-between gap-4"><div><p class="text-xs font-bold uppercase tracking-wider text-primary">Cell audit</p><h2 id="matrix-cell-title" class="mt-2 text-xl font-semibold text-foreground">{{ $selectedRow }} by {{ $selectedColumn }}</h2></div><x-ui.icon-button icon="x" label="Close cell audit" wire:click="closeCell" /></div>
                @php($selectedCell = $this->grid->cells[$selectedRow][$selectedColumn] ?? null)
                @if ($selectedCell)<dl class="mt-6 grid gap-4 text-sm sm:grid-cols-2"><div><dt class="text-muted">Value</dt><dd class="mt-1 font-semibold text-foreground">{{ $selectedCell['value'] ?? 'Unavailable' }} {{ $selectedCell['unit'] }}</dd></div><div><dt class="text-muted">Valuation</dt><dd class="mt-1 font-semibold text-foreground">{{ $this->grid->valuation }}</dd></div><div><dt class="text-muted">Display precision</dt><dd class="mt-1 font-semibold text-foreground">{{ $this->grid->displayPrecision }} decimal places</dd></div><div><dt class="text-muted">Value type</dt><dd class="mt-1 font-semibold text-foreground">{{ $selectedCell['value_type'] }}</dd></div><div><dt class="text-muted">Coverage</dt><dd class="mt-1 font-semibold text-foreground">{{ $selectedCell['coverage'] }}</dd></div><div><dt class="text-muted">Release</dt><dd class="mt-1 font-semibold text-foreground">{{ $this->grid->package?->version }}</dd></div></dl><div class="mt-5 border-t border-border pt-4 text-sm"><h3 class="font-semibold text-foreground">Valuation dependencies</h3><p class="mt-1 whitespace-pre-wrap text-muted">{{ $selectedCell['dependencies'] === [] ? 'None available' : json_encode($selectedCell['dependencies'], JSON_PRETTY_PRINT) }}</p>@if ($selectedCell['unavailable_reasons'] !== [])<p class="mt-3 text-danger">{{ implode(' ', $selectedCell['unavailable_reasons']) }}</p>@endif</div>@endif
                @if ($audit)<div class="mt-6 space-y-4 border-t border-border pt-5 text-sm"><h3 class="font-semibold text-foreground">Authenticated lineage</h3><p class="text-muted">{{ count($audit['canonical_facts']) }} canonical fact(s), {{ count($audit['source_decisions']) }} source decision(s), and {{ count($audit['balancing_adjustments']) }} approved balancing adjustment(s).</p><dl class="space-y-3"><div><dt class="font-medium text-foreground">Limitations</dt><dd class="mt-1 whitespace-pre-wrap text-muted">{{ json_encode($audit['limitations'], JSON_PRETTY_PRINT) }}</dd></div><div><dt class="font-medium text-foreground">Canonical facts</dt><dd class="mt-1 whitespace-pre-wrap text-muted">{{ json_encode($audit['canonical_facts'], JSON_PRETTY_PRINT) }}</dd></div><div><dt class="font-medium text-foreground">Source decisions</dt><dd class="mt-1 whitespace-pre-wrap text-muted">{{ json_encode($audit['source_decisions'], JSON_PRETTY_PRINT) }}</dd></div><div><dt class="font-medium text-foreground">Balancing adjustments</dt><dd class="mt-1 whitespace-pre-wrap text-muted">{{ json_encode($audit['balancing_adjustments'], JSON_PRETTY_PRINT) }}</dd></div></dl></div>@else<p class="mt-6 border-t border-border pt-5 text-sm text-muted">This aggregate includes cleared release provenance. Source-level lineage is restricted to authorized authenticated auditors.</p>@endif
            </section>
        </div>
    @endif
</x-public-layout>

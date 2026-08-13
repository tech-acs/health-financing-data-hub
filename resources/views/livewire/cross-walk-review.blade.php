<div class="space-y-6">
    @if ($view === 'create')
        <x-layout.page-header eyebrow="Data ingestion" title="New mapping rule" description="Map a source label and code to one or more ICHA dimensions."><x-slot name="actions"><x-ui.button type="button" variant="secondary" wire:click="index"><x-ui.icon name="arrow-left" size="4" /> Back to cross-walks</x-ui.button></x-slot></x-layout.page-header>
        <x-ui.panel title="Mapping rule details"><form wire:submit="createRule" class="grid gap-4 md:grid-cols-2"><x-ui.input label="Source system" wire:model="sourceSystem" required /><x-ui.input label="Source code" wire:model="sourceCode" /><x-ui.input label="Source label" wire:model="sourceLabel" required /><x-ui.input label="ICHA dimension key" wire:model="ichaDimensionKey" required /><x-ui.input label="ICHA dimension value" wire:model="ichaDimensionValue" required /><x-ui.input label="Split ratio" type="number" step="0.0001" wire:model="splitRatio" required /><x-ui.textarea label="Split basis" wire:model="splitBasis" /><x-ui.input label="Effective from" type="date" wire:model="effectiveFrom" /><x-ui.input label="Effective until" type="date" wire:model="effectiveUntil" /><div class="flex justify-end md:col-span-2"><x-ui.button type="submit">Create draft rule</x-ui.button></div></form></x-ui.panel>
    @elseif ($view === 'row')
        <x-layout.page-header eyebrow="Data ingestion" title="Add source row" description="Register a preserved source row in the unmatched review queue."><x-slot name="actions"><x-ui.button type="button" variant="secondary" wire:click="index"><x-ui.icon name="arrow-left" size="4" /> Back to cross-walks</x-ui.button></x-slot></x-layout.page-header>
        <x-ui.panel title="Source row details"><form wire:submit="createRow" class="grid gap-4 md:grid-cols-3"><x-ui.select label="Staged source" wire:model="stagedSourceId" required><option value="">Select staged source</option>@foreach ($stagedSources as $source)<option value="{{ $source->id }}">{{ $source->staged_source_id }}</option>@endforeach</x-ui.select><x-ui.input label="Source code" wire:model="sourceCode" /><x-ui.input label="Source label" wire:model="sourceLabel" required /><x-ui.input label="Value" type="number" step="0.00000001" wire:model="rowValue" required /><x-ui.input label="Unit" wire:model="rowUnit" required /><x-ui.input label="Period" wire:model="rowPeriod" required /><x-ui.input label="Geography" wire:model="rowGeography" required /><x-ui.input label="Grain" wire:model="rowGrain" required /><div class="flex items-end"><x-ui.button type="submit">Add unmatched row</x-ui.button></div></form></x-ui.panel>
    @else
        @php
            $titles = [
                'mapping-workspace' => ['Mapping workspace', 'Manage approved rules and inspect generated canonical facts.'],
                'review-queue' => ['Review queue', 'Resolve source rows that have not yet matched an approved mapping rule.'],
                'approved-mappings' => ['Approved mappings', 'Review mapping rules currently available for transformation.'],
                'retired-mappings' => ['Retired mappings', 'Review mapping rules that are no longer available for new transformations.'],
                'mapping-history' => ['Mapping history', 'Trace canonical facts back to source rows, staged sources, and mapping versions.'],
            ];
            $page = $titles[$view] ?? $titles['mapping-workspace'];
        @endphp
        <x-layout.page-header eyebrow="Data ingestion" :title="$page[0]" :description="$page[1]">
            @if ($view === 'mapping-workspace')
                <x-slot name="actions"><div class="flex flex-wrap gap-2"><x-ui.button type="button" wire:click="createRowView" variant="secondary">Add source row</x-ui.button><x-ui.button type="button" wire:click="create">New mapping rule</x-ui.button></div></x-slot>
            @endif
        </x-layout.page-header>
        @if ($message)<x-ui.alert variant="info" title="Cross-walk workspace">{{ $message }}</x-ui.alert>@endif

        @if ($view === 'mapping-workspace' || $view === 'approved-mappings' || $view === 'retired-mappings')
            <x-ui.panel :title="$view === 'mapping-workspace' ? 'Mapping rules' : $page[0]" description="Approve, retire, and time-bound source-to-ICHA rules.">
                <div class="space-y-3">@forelse ($rules->filter(fn ($rule): bool => $view === 'mapping-workspace' || ($view === 'approved-mappings' && $rule->status->value === 'APPROVED') || ($view === 'retired-mappings' && $rule->status->value === 'RETIRED')) as $rule)<article class="rounded-md border border-border p-4"><div class="flex justify-between gap-3"><div><p class="text-sm font-semibold text-foreground">{{ $rule->source_system }}{{ $rule->source_code ? ' · '.$rule->source_code : '' }} · {{ $rule->source_label }}</p><p class="mt-1 text-xs text-muted">{{ json_encode($rule->icha_dimensions) }} · v{{ $rule->version }}</p></div><x-ui.badge variant="info">{{ $rule->status->value }}</x-ui.badge></div><p class="mt-2 text-xs text-muted">Split ratio {{ $rule->split_ratio }}{{ $rule->split_basis ? ' · '.$rule->split_basis : '' }} · {{ $rule->canonical_facts_count }} fact(s)</p><div class="mt-3 flex gap-3 text-xs font-semibold">@if ($rule->status->value === 'DRAFT')<button type="button" wire:click="approveRule({{ $rule->id }})" class="text-success">Approve</button>@elseif ($rule->status->value === 'APPROVED')<button type="button" wire:click="retireRule({{ $rule->id }})" class="text-danger">Retire</button>@endif</div></article>@empty<x-ui.empty-state title="No mapping rules" description="No rules match this workspace." />@endforelse</div>
            </x-ui.panel>
        @endif

        @if ($view === 'mapping-workspace' || $view === 'review-queue')
            <x-ui.panel title="Unmatched row review queue" description="Rows without a matching approved rule remain visible for review.">
                <div class="space-y-3">@forelse ($rows->filter(fn ($row): bool => $view === 'mapping-workspace' || $row->status->value !== 'MAPPED') as $row)<article class="rounded-md border border-border p-4"><div class="flex justify-between gap-3"><div><p class="text-sm font-semibold text-foreground">{{ $row->source_label }} · {{ $row->value }} {{ $row->unit }}</p><p class="mt-1 text-xs text-muted">{{ $row->period }} · {{ $row->geography }} · {{ $row->grain }}</p></div><x-ui.badge :variant="$row->status->value === 'MAPPED' ? 'success' : 'warning'">{{ $row->status->value }}</x-ui.badge></div><p class="mt-2 text-xs text-muted">Staged {{ $row->stagedSource->staged_source_id }}</p><div class="mt-3 flex flex-wrap gap-2">@foreach ($rules as $rule)<button type="button" wire:click="mapRow({{ $row->id }}, {{ $rule->id }})" class="text-xs font-semibold text-primary">Map with {{ $rule->source_label }}</button>@endforeach</div>@if ($row->unmatched_reason)<p class="mt-2 text-xs text-warning">{{ $row->unmatched_reason }}</p>@endif</article>@empty<x-ui.empty-state title="No rows in this queue" description="Rows requiring review will appear here." />@endforelse</div>
            </x-ui.panel>
        @endif

        @if ($view === 'mapping-workspace' || $view === 'mapping-history')
            <x-ui.panel title="Canonical SHA facts" description="Facts preserve source row, staged source, mapping version, split, and source-decision lineage.">
                <x-data.table><table class="min-w-full divide-y divide-border text-left"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs uppercase text-muted">Fact</th><th class="px-5 py-3 text-xs uppercase text-muted">Value</th><th class="px-5 py-3 text-xs uppercase text-muted">Dimensions</th><th class="px-5 py-3 text-xs uppercase text-muted">Lineage</th></tr></thead><tbody class="divide-y divide-border">@forelse ($facts as $fact)<tr><td class="px-5 py-4 text-sm text-foreground">{{ $fact->fact_id }}<p class="mt-1 text-xs text-muted">{{ $fact->fact_type->value }}</p></td><td class="px-5 py-4 text-sm text-foreground">{{ $fact->value }} {{ $fact->unit }}<p class="mt-1 text-xs text-muted">Split {{ $fact->split_ratio }}</p></td><td class="px-5 py-4 text-xs text-muted">{{ json_encode($fact->icha_dimensions) }}</td><td class="px-5 py-4 text-xs text-muted">Source {{ $fact->lineage['staged_source_id'] ?? '' }} · Rule {{ $fact->lineage['mapping_rule_version'] ?? '' }}</td></tr>@empty<tr><td colspan="4" class="px-5 py-8 text-center text-sm text-muted">No canonical facts yet.</td></tr>@endforelse</tbody></table></x-data.table>
            </x-ui.panel>
        @endif
    @endif
</div>

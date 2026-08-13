<div class="space-y-6">
    @if ($view === 'create')
        <x-layout.page-header eyebrow="Health Accounts Engine" title="Assemble SHA account" description="Create a versioned national-by-default account from approved canonical SHA facts.">
            <x-slot name="actions"><x-ui.button type="button" variant="secondary" wire:click="index">Back to accounts</x-ui.button></x-slot>
        </x-layout.page-header>

        <x-ui.panel title="Account scope">
            <form wire:submit="assemble" class="grid gap-4 md:grid-cols-2">
                <x-ui.input label="Period" wire:model="period" required />
                <x-ui.input label="Geography" wire:model="geography" required />
                <x-ui.input label="Grain" wire:model="grain" required />
                <x-ui.input label="Account version" wire:model="version" required />
                <x-ui.input label="Expected total (optional)" type="number" step="0.00000001" wire:model="expectedTotal" />
                <div class="flex items-end justify-end"><x-ui.button type="submit" wire:loading.attr="disabled"><span wire:loading.remove wire:target="assemble">Assemble draft account</span><span wire:loading wire:target="assemble">Assembling...</span></x-ui.button></div>
                @if ($errors->any())
                    <x-ui.alert variant="danger" title="Account could not be assembled">
                        <ul class="list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                    </x-ui.alert>
                @endif
            </form>
        </x-ui.panel>
    @else
        @php
            $titles = ['sha-accounts' => ['SHA accounts', 'Review versioned Ethiopia SHA account outputs and immutable source lineage.'], 'account-releases' => ['Account releases', 'Review versioned account outputs and their release lineage.'], 'reconciliation-checks' => ['Reconciliation checks', 'Inspect read-only reconciliation results and quantified discrepancies.'], 'balancing-adjustments' => ['Balancing adjustments', 'Review approved and pending estimated adjustment rows.'], 'methodological-notes' => ['Methodological notes', 'Review the pinned SHA account method and value interpretation rules.']];
            $page = $titles[$view] ?? $titles['sha-accounts'];
        @endphp
        <x-layout.page-header eyebrow="Health Accounts Engine" :title="$page[0]" :description="$page[1]">
            @if ($view === 'sha-accounts')
                <x-slot name="actions"><x-ui.button type="button" wire:click="create">Assemble account</x-ui.button></x-slot>
            @endif
        </x-layout.page-header>

        @if ($message)<x-ui.alert variant="info" title="Account workspace">{{ $message }}</x-ui.alert>@endif

        @if ($view === 'methodological-notes')
            <x-ui.panel title="SHA account method" description="Pinned account rules used for the current implementation.">
                <dl class="grid gap-4 sm:grid-cols-2"><div><dt class="text-xs text-muted">Method version</dt><dd class="mt-1 text-sm font-semibold text-foreground">sha-account-method-v1</dd></div><div><dt class="text-xs text-muted">Value types</dt><dd class="mt-1 text-sm font-semibold text-foreground">Reported, estimated, interpolated, extrapolated, modeled, unknown</dd></div><div><dt class="text-xs text-muted">Coverage</dt><dd class="mt-1 text-sm font-semibold text-foreground">Complete, partial, and zero remain distinct</dd></div><div><dt class="text-xs text-muted">Lineage</dt><dd class="mt-1 text-sm font-semibold text-foreground">Source, staged source, mapping, and adjustment references are retained</dd></div></dl>
            </x-ui.panel>
        @else
            <x-ui.panel title="Account register" description="Current and capital expenditure remain distinct, as do partial coverage and zero values.">
                @forelse ($accounts as $account)
                    <article wire:key="sha-account-{{ $account->id }}" class="rounded-md border border-border p-5">
                        <div class="flex flex-wrap items-start justify-between gap-4"><div><h2 class="text-sm font-semibold text-foreground">{{ $account->period }} · {{ $account->geography }} · {{ $account->version }}</h2><p class="mt-1 text-xs text-muted">{{ $account->account_id }} · Method {{ $account->method_version }}</p></div><x-ui.badge variant="warning">{{ $account->status->value }}</x-ui.badge></div>
                        <div class="mt-4 grid gap-3 text-xs sm:grid-cols-4"><div><dt class="text-muted">Rows</dt><dd class="mt-1 font-semibold text-foreground">{{ $account->rows->count() }}</dd></div><div><dt class="text-muted">Current</dt><dd class="mt-1 font-semibold text-foreground">{{ number_format((float) $account->rows->where('expenditure_type', 'CURRENT')->sum('value'), 2) }}</dd></div><div><dt class="text-muted">Capital</dt><dd class="mt-1 font-semibold text-foreground">{{ number_format((float) $account->rows->where('expenditure_type', 'CAPITAL')->sum('value'), 2) }}</dd></div><div><dt class="text-muted">Reconciliation</dt><dd class="mt-1 font-semibold text-foreground">{{ $account->reconciliationChecks->last()?->status->value ?? 'Not run' }}</dd></div></div>
                        @if ($account->qualityFindings->isNotEmpty())<details class="mt-4 border-t border-border pt-4"><summary class="cursor-pointer text-xs font-semibold text-warning">{{ $account->qualityFindings->count() }} quality finding(s)</summary><ul class="mt-2 list-disc space-y-1 pl-5 text-xs text-warning">@foreach ($account->qualityFindings as $finding)<li>{{ $finding->message }}</li>@endforeach</ul></details>@endif
                        <div class="mt-4 flex flex-wrap justify-end gap-2">@if ($account->status->value === 'DRAFT')<x-ui.button size="sm" variant="secondary" type="button" wire:click="submitForReview({{ $account->id }})">Submit for review</x-ui.button>@elseif ($account->status->value === 'REVIEW')<x-ui.button size="sm" type="button" wire:click="approve({{ $account->id }})">Approve</x-ui.button><x-ui.input aria-label="Rejection reason" placeholder="Rejection reason" wire:model="rejectionReason" /><x-ui.button size="sm" variant="danger" type="button" wire:click="reject({{ $account->id }})">Reject</x-ui.button>@endif<x-ui.button size="sm" variant="secondary" type="button" wire:click="reconcile({{ $account->id }})">Refresh reconciliation</x-ui.button></div>
                        <details class="mt-4 border-t border-border pt-4"><summary class="cursor-pointer text-xs font-semibold text-primary">View account rows and lineage</summary><div class="mt-3 overflow-x-auto"><table class="min-w-full text-left text-xs"><thead><tr class="border-b border-border"><th class="px-2 py-2 text-muted">HC</th><th class="px-2 py-2 text-muted">HP</th><th class="px-2 py-2 text-muted">HF</th><th class="px-2 py-2 text-muted">FS</th><th class="px-2 py-2 text-muted">Type</th><th class="px-2 py-2 text-muted">Value</th><th class="px-2 py-2 text-muted">Coverage</th></tr></thead><tbody>@foreach ($account->rows as $row)<tr class="border-b border-border"><td class="px-2 py-2">{{ $row->hc ?? '—' }}</td><td class="px-2 py-2">{{ $row->hp ?? '—' }}</td><td class="px-2 py-2">{{ $row->hf ?? '—' }}</td><td class="px-2 py-2">{{ $row->fs ?? '—' }}</td><td class="px-2 py-2">{{ $row->expenditure_type }} · {{ $row->value_type->value }}</td><td class="px-2 py-2">{{ $row->value ?? '—' }} {{ $row->unit }}</td><td class="px-2 py-2">{{ $row->coverage_status->value }}</td></tr>@endforeach</tbody></table></div></details>
                    </article>
                @empty
                    <x-ui.empty-state title="No SHA accounts yet" description="Assemble an account after canonical SHA facts have been produced." />
                @endforelse
            </x-ui.panel>
        @endif
    @endif
</div>

<div class="space-y-6">
    <x-layout.page-header eyebrow="Analytics &amp; Publication" title="Indicator contracts" description="Define the evidence, formula, denominator, quality rules, and pinned dependencies before Issue #33 calculates any derived value.">
        <x-slot name="actions">
            @if (in_array($view, ['catalogue', 'contracts', 'reference-inputs'], true))
                <div class="flex flex-wrap gap-2">
                    <x-ui.button wire:click="createContractView" wire:loading.attr="disabled" variant="primary">New contract</x-ui.button>
                    <x-ui.button wire:click="createReferenceView" wire:loading.attr="disabled" variant="secondary">Register reference</x-ui.button>
                </div>
            @endif
        </x-slot>
    </x-layout.page-header>

    @if ($message)<x-ui.alert variant="success">{{ $message }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert variant="danger">{{ $errors->first() }}</x-ui.alert>@endif

    @if ($view === 'catalogue')
        <x-ui.panel>
            <div class="mb-5 flex items-start justify-between gap-4"><div><h2 class="text-base font-semibold text-foreground">First-release candidate definitions</h2><p class="mt-1 text-sm text-muted">Candidates remain unavailable until a contract and eligible evidence path are approved.</p></div><x-ui.badge variant="info">Evidence gated</x-ui.badge></div>
            <div class="grid gap-3 md:grid-cols-2">
                @foreach ($candidates as $candidateCode => $candidate)
                    <div class="rounded-md border border-border bg-surface-muted p-4"><div class="flex items-start justify-between gap-3"><h3 class="text-sm font-semibold text-foreground">{{ $candidate['title'] }}</h3><span class="font-mono text-[11px] text-muted">{{ $candidateCode }}</span></div><div class="mt-3 flex gap-2 text-xs text-muted"><span>{{ $candidate['domain'] }}</span><span class="text-border">|</span><span>{{ $candidate['unit'] }}</span></div>@if ($candidateCode === 'PREPAREDNESS_SPENDING')<p class="mt-3 text-xs leading-5 text-warning">Requires an authorized preparedness evidence path. No proxy will be admitted.</p>@endif</div>
                @endforeach
            </div>
        </x-ui.panel>
    @elseif ($view === 'domain-gaps')
        <x-ui.panel>
            <div class="mb-4"><h2 class="text-base font-semibold text-foreground">Domain gaps and limitations</h2><p class="mt-1 text-sm text-muted">These candidates are unavailable until an authorized source, defensible denominator, and approved evidence path exist. They are not zeroes or proxy values.</p></div>
            <div class="grid gap-3 md:grid-cols-2">@foreach ($candidates as $candidateCode => $candidate)<div class="rounded-md border border-border bg-surface-muted p-4"><div class="flex items-start justify-between gap-3"><h3 class="text-sm font-semibold text-foreground">{{ $candidate['title'] }}</h3><x-ui.badge variant="warning">Unavailable</x-ui.badge></div><p class="mt-2 text-xs leading-5 text-muted">{{ $candidate['domain'] }}. Evidence contract is not yet satisfied for the Ethiopia first release.</p><p class="mt-2 font-mono text-[11px] text-muted">{{ $candidateCode }}</p></div>@endforeach</div>
        </x-ui.panel>
    @elseif ($view === 'create-reference')
        <x-ui.panel>
            <div class="mb-5"><h2 class="text-base font-semibold text-foreground">Register reference input</h2><p class="mt-1 text-sm text-muted">Every input is versioned, checksummed, and reviewed before a contract can use it.</p></div>
            <form wire:submit="createReference" class="grid gap-4 md:grid-cols-2">
                <x-ui.input wire:model="seriesKey" label="Series key" placeholder="GDP_CURRENT_ETB" required /><x-ui.input wire:model="referenceLabel" label="Label" placeholder="Gross domestic product" required />
                <x-ui.input wire:model="sourceName" label="Source institution" placeholder="Ethiopian Statistics Service" required /><x-ui.input wire:model="referenceSourcePath" label="Source path" placeholder="Document or URL" required />
                <x-ui.input wire:model="vintage" label="Vintage" placeholder="2026-01" required /><x-ui.input wire:model="referencePeriod" label="Reference period" placeholder="2024" required />
                <x-ui.input wire:model="referenceValue" label="Value" type="number" step="any" required /><x-ui.input wire:model="referenceUnit" label="Unit" placeholder="ETB, persons, or ratio" required />
                <x-ui.input wire:model="currencyBasis" label="Currency basis" placeholder="Current prices" /><x-ui.select wire:model="dataType" label="Data type" required><option value="">Select type</option>@foreach ($dataTypes as $type)<option value="{{ $type->value }}">{{ $type->value }}</option>@endforeach</x-ui.select>
                <x-ui.input wire:model="checksum" label="Checksum" placeholder="SHA-256" required /><x-ui.input wire:model="referenceVersion" label="Version" required />
                <x-ui.textarea wire:model="lineage" label="Lineage statement" placeholder="Source document, extraction context, and transformation note" required class="md:col-span-2" /><x-ui.textarea wire:model="approvalContext" label="Approval context" placeholder="Why this source is eligible for this release context" required class="md:col-span-2" />
                <div class="flex items-end justify-end gap-2 md:col-span-2"><x-ui.button type="button" wire:click="index" wire:loading.attr="disabled" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" variant="primary">Create draft</x-ui.button></div>
            </form>
        </x-ui.panel>
    @elseif ($view === 'create-contract')
        <x-ui.panel>
            <div class="mb-5"><h2 class="text-base font-semibold text-foreground">Define indicator contract</h2><p class="mt-1 text-sm text-muted">Pin dependencies now; approval will verify their final status and version.</p></div>
            <form wire:submit="createContract" class="grid gap-4 md:grid-cols-2">
                <x-ui.input wire:model="code" label="Indicator code" placeholder="CHE_GDP" required /><x-ui.input wire:model="version" label="Contract version" required />
                <x-ui.input wire:model="title" label="Title" placeholder="Current health expenditure as % of GDP" required class="md:col-span-2" /><x-ui.input wire:model="domain" label="Domain" required />
                <x-ui.input wire:model="unit" label="Unit" required /><x-ui.input wire:model="period" label="Period" placeholder="Annual" required /><x-ui.input wire:model="sourcePath" label="Source-of-record path" required />
                <x-ui.textarea wire:model="definition" label="Definition" required class="md:col-span-2" /><x-ui.textarea wire:model="numerator" label="Numerator" required /><x-ui.textarea wire:model="denominator" label="Denominator" required /><x-ui.textarea wire:model="calculationMethod" label="Calculation method" required class="md:col-span-2" /><x-ui.textarea wire:model="limitations" label="Limitations and evidence status" class="md:col-span-2" />
                <x-ui.select wire:model="selectedShaAccountId" label="SHA account dependency"><option value="">No SHA account selected</option>@foreach ($approvedAccounts as $account)<option value="{{ $account->id }}">{{ $account->period }} / {{ $account->version }} / {{ $account->account_id }}</option>@endforeach</x-ui.select>
                <x-ui.select wire:model="selectedReferenceInputId" label="Reference input dependency"><option value="">No reference selected</option>@foreach ($references as $input)<option value="{{ $input->id }}">{{ $input->series_key }} / {{ $input->version }} / {{ $input->status->value }}</option>@endforeach</x-ui.select>
                <x-ui.select wire:model="supersedesContractId" label="Supersedes version"><option value="">New indicator family</option>@foreach ($contracts as $prior)<option value="{{ $prior->id }}">{{ $prior->code }} / {{ $prior->version }}</option>@endforeach</x-ui.select>
                <div class="flex items-end justify-end gap-2 md:col-span-2"><x-ui.button type="button" wire:click="index" wire:loading.attr="disabled" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" variant="primary">Create draft</x-ui.button></div>
            </form>
        </x-ui.panel>
    @elseif ($view === 'reference-inputs')
        <x-ui.panel><div class="mb-4"><h2 class="text-base font-semibold text-foreground">Reference input registry</h2><p class="mt-1 text-sm text-muted">Approved inputs retain their vintage, checksum, lineage, and approval context.</p></div><x-data.table><table class="min-w-full text-left text-sm"><thead class="border-b border-border text-xs uppercase tracking-wide text-muted"><tr><th class="px-3 py-3">Series</th><th class="px-3 py-3">Period</th><th class="px-3 py-3">Value</th><th class="px-3 py-3">Status</th><th class="px-3 py-3">Action</th></tr></thead><tbody class="divide-y divide-border">@forelse ($references as $input)<tr><td class="px-3 py-3"><p class="font-medium text-foreground">{{ $input->label }}</p><p class="text-xs text-muted">{{ $input->source_name }} / {{ $input->version }}</p></td><td class="px-3 py-3 text-muted">{{ $input->period }}</td><td class="px-3 py-3 text-foreground">{{ $input->value }} {{ $input->unit }}</td><td class="px-3 py-3"><x-ui.badge :variant="$input->status->value === 'APPROVED' ? 'success' : ($input->status->value === 'REVIEW' ? 'warning' : 'neutral')">{{ $input->status->value }}</x-ui.badge></td><td class="px-3 py-3">@if ($input->status->value === 'DRAFT')<x-ui.button wire:click="submitReference({{ $input->id }})" wire:loading.attr="disabled" variant="secondary" size="sm">Submit</x-ui.button>@elseif ($input->status->value === 'REVIEW')<x-ui.button wire:click="approveReference({{ $input->id }})" wire:loading.attr="disabled" variant="primary" size="sm">Approve</x-ui.button>@endif</td></tr>@empty<tr><td colspan="5" class="px-3 py-8 text-center text-muted">No reference inputs registered.</td></tr>@endforelse</tbody></table></x-data.table></x-ui.panel>
    @else
        <x-ui.panel><div class="mb-4 flex items-start justify-between gap-4"><div><h2 class="text-base font-semibold text-foreground">Contract versions</h2><p class="mt-1 text-sm text-muted">Approved versions are the only definitions that Issue #33 may consume.</p></div><x-ui.badge variant="info">Pinned dependencies</x-ui.badge></div><x-data.table><table class="min-w-full text-left text-sm"><thead class="border-b border-border text-xs uppercase tracking-wide text-muted"><tr><th class="px-3 py-3">Indicator</th><th class="px-3 py-3">Definition</th><th class="px-3 py-3">Dependencies</th><th class="px-3 py-3">Status</th><th class="px-3 py-3">Action</th></tr></thead><tbody class="divide-y divide-border">@forelse ($contracts as $contract)<tr><td class="px-3 py-3"><p class="font-medium text-foreground">{{ $contract->title }}</p><p class="font-mono text-xs text-muted">{{ $contract->code }} / {{ $contract->version }}</p></td><td class="max-w-sm px-3 py-3 text-muted">{{ $contract->definition }}</td><td class="px-3 py-3 text-muted">{{ $contract->dependencies->count() }} pinned</td><td class="px-3 py-3"><x-ui.badge :variant="$contract->status->value === 'APPROVED' ? 'success' : ($contract->status->value === 'REVIEW' ? 'warning' : 'neutral')">{{ $contract->status->value }}</x-ui.badge></td><td class="px-3 py-3"><div class="flex flex-wrap gap-2">@if ($contract->status->value === 'DRAFT')<x-ui.button wire:click="submitContract({{ $contract->id }})" wire:loading.attr="disabled" variant="secondary" size="sm">Submit</x-ui.button>@elseif ($contract->status->value === 'REVIEW')<x-ui.button wire:click="approveContract({{ $contract->id }})" wire:loading.attr="disabled" variant="primary" size="sm">Approve</x-ui.button>@elseif ($contract->status->value === 'APPROVED')<x-ui.button wire:click="retireContract({{ $contract->id }})" wire:loading.attr="disabled" variant="secondary" size="sm">Retire</x-ui.button>@endif</div></td></tr>@empty<tr><td colspan="5" class="px-3 py-8 text-center text-muted">No indicator contracts registered.</td></tr>@endforelse</tbody></table></x-data.table></x-ui.panel>
    @endif
</div>

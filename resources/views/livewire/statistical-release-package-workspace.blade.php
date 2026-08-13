<div class="space-y-6">
    <x-layout.page-header eyebrow="Analytics &amp; Publication" title="Statistical release packages" description="Assemble an immutable Ethiopia country-period release unit from approved accounts and derived indicators.">
        <x-slot name="actions"><x-ui.button wire:click="create" wire:loading.attr="disabled" variant="primary">New package</x-ui.button></x-slot>
    </x-layout.page-header>

    @if ($message)
        <x-ui.alert variant="success">{{ $message }}</x-ui.alert>
    @endif
    @if ($errors->any())
        <x-ui.alert variant="danger">{{ $errors->first() }}</x-ui.alert>
    @endif

    @if ($view === 'create')
        <x-ui.panel>
            <div class="mb-5"><h2 class="text-base font-semibold text-foreground">Assemble release package</h2><p class="mt-1 text-sm text-muted">Select only approved outputs. Partial packages must document exclusions, domain gaps, and accepted limitations.</p></div>
            <form wire:submit="assemble" class="space-y-6">
                <div class="grid gap-4 md:grid-cols-3"><x-ui.textarea wire:model="referencePeriods" label="Declared period(s)" hint="One period per line" required /><x-ui.input wire:model="version" label="Release version" required /><x-ui.input wire:model="geography" label="Geography" required /></div>
                <div class="grid gap-4 md:grid-cols-2">
                    <x-ui.panel title="Approved SHA accounts">
                        <div class="space-y-3">
                            @if ($accounts->isEmpty())
                                <p class="text-sm text-muted">No approved SHA accounts match this scope.</p>
                            @else
                                @foreach ($accounts as $account)
                                    <div class="flex items-start gap-3 rounded-md border border-border bg-surface-muted p-3 text-sm"><x-ui.checkbox wire:model="selectedAccounts" value="{{ $account->id }}" /><span><span class="block font-medium text-foreground">{{ $account->account_id }}</span><span class="block text-xs text-muted">{{ $account->period }} / {{ $account->version }} / {{ $account->geography }}</span></span></div>
                                @endforeach
                            @endif
                        </div>
                    </x-ui.panel>
                    <x-ui.panel title="Derived indicators">
                        <div class="space-y-3">
                            @if ($indicators->isEmpty())
                                <p class="text-sm text-muted">No derived indicators match this scope.</p>
                            @else
                                @foreach ($indicators as $indicator)
                                    <div class="flex items-start gap-3 rounded-md border border-border bg-surface-muted p-3 text-sm"><x-ui.checkbox wire:model="selectedIndicators" value="{{ $indicator->id }}" /><span><span class="block font-medium text-foreground">{{ $indicator->code }}</span><span class="block text-xs text-muted">{{ $indicator->result_version }} / {{ $indicator->quality_status->value }} / {{ $indicator->data_type }}</span></span></div>
                                @endforeach
                            @endif
                        </div>
                    </x-ui.panel>
                </div>
                <label class="flex items-center gap-3 text-sm font-medium text-foreground"><input type="checkbox" wire:model="isPartial" class="rounded border-border text-primary focus:ring-primary">This is an explicitly scoped partial package</label>
                <div class="grid gap-4 md:grid-cols-3"><x-ui.textarea wire:model="excludedOutputs" label="Excluded outputs" hint="One output per line" /><x-ui.textarea wire:model="domainGaps" label="Domain gaps" hint="One gap per line" /><x-ui.textarea wire:model="limitations" label="Accepted limitations" hint="One limitation per line" /></div>
                <div class="flex justify-end gap-2"><x-ui.button type="button" wire:click="index" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" variant="primary">Assemble draft</x-ui.button></div>
            </form>
        </x-ui.panel>
    @else
        <x-ui.panel><div class="mb-4"><h2 class="text-base font-semibold text-foreground">Release governance</h2><p class="mt-1 text-sm text-muted">Withdrawals and supersessions preserve the original manifest and dependencies.</p></div><div class="grid gap-4 md:grid-cols-3"><x-ui.textarea wire:model="governanceReason" label="Reason" required /><x-ui.select wire:model="replacementPackageId" label="Replacement package"><option value="">Select approved replacement</option>@foreach ($packages as $candidate)<option value="{{ $candidate->id }}">{{ $candidate->version }} / {{ $candidate->reference_period }} / {{ $candidate->status->value }}</option>@endforeach</x-ui.select><p class="self-end text-xs leading-5 text-muted">Choose a package row below to apply the selected governance action.</p></div></x-ui.panel>
        <x-ui.panel>
            <div class="mb-4 flex items-start justify-between gap-4"><div><h2 class="text-base font-semibold text-foreground">Package register</h2><p class="mt-1 text-sm text-muted">Current status is explicit; the catalogue never resolves a mutable latest package.</p></div><x-ui.badge variant="info">Manifest governed</x-ui.badge></div>
            <x-data.table>
                <table class="min-w-full text-left text-sm">
                    <thead class="border-b border-border text-xs uppercase tracking-wide text-muted"><tr><th class="px-3 py-3">Package</th><th class="px-3 py-3">Scope</th><th class="px-3 py-3">Outputs</th><th class="px-3 py-3">Status</th><th class="px-3 py-3">Action</th></tr></thead>
                    <tbody class="divide-y divide-border">
                        @if ($packages->isEmpty())
                            <tr><td colspan="5" class="px-3 py-8 text-center text-muted">No release packages in this view.</td></tr>
                        @else
                            @foreach ($packages as $package)
                                <tr>
                                    <td class="px-3 py-3"><p class="font-medium text-foreground">{{ $package->version }}</p><p class="text-xs text-muted">{{ $package->reference_period }} / {{ $package->package_id }}</p></td>
                                    <td class="px-3 py-3 text-muted">{{ $package->scope['geography'] ?? '—' }} @if ($package->is_partial)<span class="text-warning">/ partial</span>@endif</td>
                                    <td class="px-3 py-3 text-muted">{{ $package->items->count() }} included</td>
                                    <td class="px-3 py-3"><x-ui.badge :variant="$package->status->value === 'APPROVED' ? 'success' : ($package->status->value === 'REVIEW' ? 'warning' : 'neutral')">{{ $package->status->value }}{{ $package->is_current ? ' / current' : '' }}</x-ui.badge></td>
                                    <td class="px-3 py-3"><div class="flex flex-wrap gap-2">@if ($package->status->value === 'DRAFT')<x-ui.button wire:click="submit({{ $package->id }})" wire:loading.attr="disabled" variant="secondary" size="sm">Submit</x-ui.button>@elseif ($package->status->value === 'REVIEW')<x-ui.button wire:click="approve({{ $package->id }})" wire:loading.attr="disabled" variant="primary" size="sm">Approve</x-ui.button><x-ui.button wire:click="reject({{ $package->id }})" wire:loading.attr="disabled" variant="secondary" size="sm">Reject</x-ui.button>@elseif ($package->status->value === 'APPROVED')<x-ui.button wire:click="withdraw({{ $package->id }})" wire:loading.attr="disabled" variant="danger" size="sm">Withdraw</x-ui.button>@if ($replacementPackageId)<x-ui.button wire:click="supersede({{ $package->id }})" wire:loading.attr="disabled" variant="secondary" size="sm">Supersede</x-ui.button>@endif @endif</div></td>
                                </tr>
                            @endforeach
                        @endif
                    </tbody>
                </table>
            </x-data.table>
        </x-ui.panel>
    @endif
</div>

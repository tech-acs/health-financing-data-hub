<div class="space-y-6">
    @if ($errors->any())
        <x-ui.alert variant="danger" title="Grant requires attention">
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif

    <x-ui.panel title="Register source owner" description="Keep MoF, MoH, ESS, and labelled external-reference ownership distinct.">
        <form wire:submit="createOwner" class="grid gap-4 md:grid-cols-2">
            <x-ui.select id="owner-type" label="Owner type" wire:model="ownerType">
                @foreach (config('health_financing.source_authorization.owner_types') as $ownerTypeOption)
                    <option value="{{ $ownerTypeOption }}">{{ $ownerTypeOption }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.input id="owner-name" label="Owner name" wire:model="ownerName" required />
            <x-ui.input id="owner-contact" label="Contact" wire:model="ownerContact" />
            <x-ui.input id="owner-provenance" label="Provenance URI" type="url" wire:model="ownerProvenanceUri" />
            <x-ui.input id="owner-evidence" label="Evidence reference" wire:model="ownerEvidenceReference" />
            <div class="flex items-end justify-end"><x-ui.button type="submit">Register owner</x-ui.button></div>
        </form>
    </x-ui.panel>

    <x-ui.panel title="Create draft grant" description="Record source-owner terms before review and activation.">
        <form wire:submit="createGrant" class="grid gap-4 md:grid-cols-2">
            <x-ui.select id="source-owner" label="Source owner" wire:model="sourceOwnerId" required>
                <option value="">Select owner</option>
                @foreach ($owners as $owner)
                    <option value="{{ $owner->id }}">{{ $owner->name }} ({{ $owner->owner_type }})</option>
                @endforeach
            </x-ui.select>
            <x-ui.input id="source-name" label="Source name" wire:model="sourceName" required />
            <x-ui.input id="source-family" label="Source family" wire:model="sourceFamily" placeholder="treasury, HMIS, survey" required />
            <x-ui.input id="grant-periods" label="Periods" wire:model="periods" hint="Comma-separated values." />
            <x-ui.textarea id="grant-concepts" label="Concepts" wire:model="concepts" hint="One concept per line or comma-separated." />
            <x-ui.textarea id="grant-geographies" label="Geographies or grain" wire:model="geographies" />
            <fieldset class="md:col-span-2">
                <legend class="text-sm font-medium text-foreground">Permitted operations</legend>
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach (config('health_financing.source_authorization.operations') as $operation)
                        <label class="inline-flex items-center gap-2 text-sm text-muted"><input type="checkbox" wire:model="operations" value="{{ $operation }}" class="rounded border-border text-primary focus:ring-primary" />{{ str($operation)->title() }}</label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset class="md:col-span-2">
                <legend class="text-sm font-medium text-foreground">Authorized users</legend>
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach ($users as $user)
                        <label class="inline-flex items-center gap-2 text-sm text-muted"><input type="checkbox" wire:model="authorizedUserIds" value="{{ $user->id }}" class="rounded border-border text-primary focus:ring-primary" />{{ $user->name }}</label>
                    @endforeach
                </div>
            </fieldset>
            <x-ui.textarea id="retention-terms" label="Retention terms" wire:model="retentionTerms" required />
            <x-ui.textarea id="reuse-terms" label="Reuse terms" wire:model="reuseTerms" required />
            <x-ui.textarea id="publication-terms" label="Publication terms" wire:model="publicationTerms" required />
            <x-ui.input id="grant-effective-from" label="Effective from" type="date" wire:model="effectiveFrom" required />
            <x-ui.input id="grant-effective-until" label="Effective until" type="date" wire:model="effectiveUntil" />
            <x-ui.input id="evidence-uri" label="Source-owner evidence URI" type="url" wire:model="evidenceUri" />
            <x-ui.input id="evidence-reference" label="Evidence reference" wire:model="evidenceReference" />
            <x-ui.textarea id="grant-reason" label="Reason" wire:model="reason" required />
            <div class="flex items-end justify-end"><x-ui.button type="submit">Create draft grant</x-ui.button></div>
        </form>
    </x-ui.panel>

    <x-ui.panel title="Grant register" padding="false">
        <x-data.table class="rounded-none border-0">
            <table class="min-w-full divide-y divide-border text-left">
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Source</th><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Owner</th><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Validity</th><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Status</th><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Actions</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @forelse ($grants as $grant)
                        <tr wire:key="source-grant-{{ $grant->id }}">
                            <td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $grant->source_name }}</p><p class="mt-1 text-xs text-muted">{{ $grant->source_family }}</p></td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->sourceOwner->name }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->effective_from?->toDateString() }}{{ $grant->effective_until ? ' - '.$grant->effective_until->toDateString() : '' }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $grant->status->value }}</td>
                            <td class="space-y-2 px-5 py-4 text-sm">
                                <div class="flex flex-wrap gap-2">
                                    @if ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Draft)
                                        <button type="button" wire:click="submitForReview({{ $grant->id }})" class="font-semibold text-primary">Review</button>
                                    @elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Review)
                                        <button type="button" wire:click="activateGrant({{ $grant->id }})" class="font-semibold text-success">Activate</button>
                                        <input aria-label="Revocation reason for {{ $grant->source_name }}" wire:model="revocationReasons.{{ $grant->id }}" placeholder="Revocation reason" class="w-40 rounded-md border-border bg-surface px-2 py-1 text-xs focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary" />
                                        <button type="button" wire:click="revokeGrant({{ $grant->id }})" class="font-semibold text-danger">Revoke</button>
                                    @elseif ($grant->status === \App\Enums\SourceAuthorizationGrantStatus::Active)
                                        <button type="button" wire:click="expireGrant({{ $grant->id }})" class="font-semibold text-warning">Expire</button>
                                        <input aria-label="Revocation reason for {{ $grant->source_name }}" wire:model="revocationReasons.{{ $grant->id }}" placeholder="Revocation reason" class="w-40 rounded-md border-border bg-surface px-2 py-1 text-xs focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary" />
                                        <button type="button" wire:click="revokeGrant({{ $grant->id }})" class="font-semibold text-danger">Revoke</button>
                                    @endif
                                </div>
                                @if (in_array($grant->status, [\App\Enums\SourceAuthorizationGrantStatus::Active, \App\Enums\SourceAuthorizationGrantStatus::Expired], true))
                                    <div class="flex flex-wrap gap-2">
                                        <select aria-label="Replacement grant for {{ $grant->source_name }}" wire:model="supersedeReplacementIds.{{ $grant->id }}" class="rounded-md border-border bg-surface px-2 py-1 text-xs"><option value="">Supersede with...</option>@foreach ($grants as $replacement)<option value="{{ $replacement->id }}" @disabled($replacement->id === $grant->id || $replacement->source_owner_id !== $grant->source_owner_id)>{{ $replacement->source_name }}</option>@endforeach</select>
                                        <input aria-label="Supersession reason for {{ $grant->source_name }}" wire:model="supersedeReasons.{{ $grant->id }}" placeholder="Supersession reason" class="w-40 rounded-md border-border bg-surface px-2 py-1 text-xs" />
                                        <button type="button" wire:click="supersedeGrant({{ $grant->id }})" class="font-semibold text-primary">Supersede</button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-5 py-8 text-center text-sm text-muted">No source authorization grants yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </x-data.table>
    </x-ui.panel>
</div>

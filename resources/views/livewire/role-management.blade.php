<div class="space-y-6">
    <x-ui.panel title="Assign application role" description="Manage Ethiopia-scoped roles and their approval actions.">
        <form wire:submit="assignRole" class="grid gap-4 md:grid-cols-2">
            <x-ui.select id="role-target" label="User" wire:model="targetUserId" required>
                <option value="">Select a user</option>
                @foreach ($users as $user)
                    <option value="{{ $user->id }}">{{ $user->name }} ({{ $user->email }})</option>
                @endforeach
            </x-ui.select>
            <x-ui.select id="role-name" label="Role" wire:model="role">
                <option value="approver">Approver</option>
            </x-ui.select>
            <div class="md:col-span-2">
                <fieldset>
                    <legend class="text-sm font-medium text-foreground">Permitted actions</legend>
                    <div class="mt-2 flex flex-wrap gap-3">
                    @foreach (config('health_financing.roles.approver.actions') as $action)
                        <label class="inline-flex items-center gap-2 text-sm text-muted">
                            <input type="checkbox" wire:model="actions" value="{{ $action }}" class="rounded border-border text-primary focus:ring-primary" />
                            {{ str($action)->after(':')->title() }}
                        </label>
                    @endforeach
                    </div>
                </fieldset>
            </div>
            <x-ui.input id="effective-from" label="Effective from" type="date" wire:model="effectiveFrom" required />
            <x-ui.input id="effective-until" label="Effective until" type="date" wire:model="effectiveUntil" />
            <x-ui.textarea id="role-reason" label="Reason" wire:model="reason" class="md:col-span-2" required />
            <x-ui.input id="release-context" label="Release context" wire:model="releaseContext" placeholder="2026.2" />
            <div class="flex items-end justify-end">
                <x-ui.button type="submit" wire:loading.attr="disabled">Assign role</x-ui.button>
            </div>
            @error('*')<p class="text-sm text-danger md:col-span-2">{{ $message }}</p>@enderror
        </form>
    </x-ui.panel>

    <x-ui.panel title="Current Ethiopia role assignments" padding="false">
        <x-data.table class="rounded-none border-0">
            <table class="min-w-full divide-y divide-border text-left">
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">User</th><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Role</th><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Validity</th><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Status</th><th scope="col" class="px-5 py-3 text-xs uppercase tracking-wider text-muted">Actions</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @forelse ($assignments as $assignment)
                        <tr wire:key="role-assignment-{{ $assignment->id }}"><td class="px-5 py-4 text-sm font-medium text-foreground">{{ $assignment->user->name }}</td><td class="px-5 py-4 text-sm text-muted">{{ str($assignment->role)->headline() }}</td><td class="px-5 py-4 text-sm text-muted">{{ $assignment->effective_from?->toDateString() }}{{ $assignment->effective_until ? ' - '.$assignment->effective_until->toDateString() : '' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $assignment->revoked_at ? 'Revoked' : 'Active' }}</td><td class="space-y-2 px-5 py-4 text-sm"><div class="flex flex-wrap gap-2"><select aria-label="Delegation target for {{ $assignment->user->name }}" wire:model="delegationTargets.{{ $assignment->id }}" class="rounded-md border-border bg-surface px-2 py-1 text-xs"><option value="">Delegate to...</option>@foreach ($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</select><button type="button" wire:click="delegateRole({{ $assignment->id }})" class="font-semibold text-primary">Delegate</button><button type="button" wire:click="expireRole({{ $assignment->id }})" class="font-semibold text-warning">Expire</button><button type="button" wire:click="revokeRole({{ $assignment->id }})" class="font-semibold text-danger">Revoke</button></div><input aria-label="Reason for assignment {{ $assignment->id }}" wire:model="delegationReasons.{{ $assignment->id }}" placeholder="Reason for change" class="w-full rounded-md border-border bg-surface px-2 py-1 text-xs" /></td></tr>
                    @empty
                        <tr><td colspan="5" class="px-5 py-8 text-center text-sm text-muted">No role assignments yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </x-data.table>
    </x-ui.panel>
</div>

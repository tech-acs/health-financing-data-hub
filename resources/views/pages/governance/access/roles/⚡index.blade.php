<?php

use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Spatie\Permission\Models\Role;

new class extends Component
{
    public ?int $targetUserId = null;

    public string $role = 'approver';

    public array $actions = [];

    public string $effectiveFrom = '';

    public ?string $effectiveUntil = null;

    public string $reason = '';

    public array $delegationTargets = [];

    public array $delegationReasons = [];

    public array $revocationReasons = [];

    public ?int $manageAssignmentId = null;

    public string $manageAction = 'delegate';

    public ?int $manageTargetUserId = null;

    public string $manageReason = '';

    public ?string $message = null;

    public function boot(RoleService $roleService): void
    {
        $this->roleService = $roleService;
    }

    public function mount(): void
    {
        $assignable = $this->assignableRoleNames;

        $this->role = in_array('approver', $assignable, true) ? 'approver' : ($assignable[0] ?? 'approver');
        $this->actions = $this->approveActionsFor($this->role);
        $this->effectiveFrom = now()->toDateString();
    }

    public function updatedRole(string $value): void
    {
        $this->actions = $this->approveActionsFor($value);
    }

    public function assignRole(): void
    {
        $this->ensureAdministrator();

        $validated = $this->validate([
            'targetUserId' => [
                'required',
                Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code')),
            ],
            'role' => ['required', Rule::in($this->assignableRoleNames)],
            'actions' => ['array'],
            'actions.*' => ['string', Rule::in($this->approveActionsFor($this->role))],
            'effectiveFrom' => ['required', 'date'],
            'effectiveUntil' => ['nullable', 'date', 'after:effectiveFrom'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $this->roleService->assign(auth()->user(), [
            'target_user_id' => $validated['targetUserId'],
            'role' => $validated['role'],
            'actions' => $validated['actions'],
            'effective_from' => $validated['effectiveFrom'],
            'effective_until' => $validated['effectiveUntil'],
            'reason' => $validated['reason'],
        ]);

        $this->reset('targetUserId', 'reason', 'effectiveUntil');
        $this->message = 'Role assignment created.';
        $this->dispatch('role-assigned');
    }

    public function delegateRole(int $assignmentId, ?int $targetUserId = null, ?string $reason = null): void
    {
        $this->ensureAdministrator();

        $targetUserId ??= $this->delegationTargets[$assignmentId] ?? null;
        $reason ??= $this->delegationReasons[$assignmentId]
            ?? $this->revocationReasons[$assignmentId]
            ?? null;

        $validated = Validator::make([
            'assignmentId' => $assignmentId,
            'targetUserId' => $targetUserId ?? ($this->delegationTargets[$assignmentId] ?? null),
            'reason' => $reason,
        ], [
            'assignmentId' => ['required', 'integer', Rule::exists('role_assignments', 'id')],
            'targetUserId' => ['required', 'integer', Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        $assignment = RoleAssignment::query()->findOrFail($validated['assignmentId']);
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);

        $target = User::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($validated['targetUserId']);

        $this->roleService->delegate(auth()->user(), $assignment, $target, $validated['reason']);
        $this->message = 'Role delegated to the selected user.';
        $this->dispatch('role-delegated');
    }

    public function expireRole(int $assignmentId): void
    {
        $this->ensureAdministrator();

        $validated = Validator::make(['assignmentId' => $assignmentId], [
            'assignmentId' => ['required', 'integer', Rule::exists('role_assignments', 'id')],
        ])->validate();

        $assignment = RoleAssignment::query()->findOrFail($validated['assignmentId']);
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);

        $this->roleService->expire(auth()->user(), $assignment);
        $this->message = 'Role assignment expired.';
        $this->dispatch('role-expired');
    }

    public function revokeRole(int $assignmentId, ?string $reason = null): void
    {
        $this->ensureAdministrator();

        $reason ??= $this->revocationReasons[$assignmentId]
            ?? $this->delegationReasons[$assignmentId]
            ?? null;

        $validated = Validator::make([
            'assignmentId' => $assignmentId,
            'reason' => $reason,
        ], [
            'assignmentId' => ['required', 'integer', Rule::exists('role_assignments', 'id')],
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();

        $assignment = RoleAssignment::query()->findOrFail($validated['assignmentId']);
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);

        $this->roleService->revoke(auth()->user(), $assignment, $validated['reason']);
        $this->message = 'Role assignment revoked and recorded in the authorization history.';
        $this->dispatch('role-revoked');
    }

    public function openManage(int $assignmentId): void
    {
        $this->ensureAdministrator();
        $assignment = RoleAssignment::query()->findOrFail($assignmentId);
        abort_if($assignment->revoked_at !== null || $assignment->country_code !== config('health_financing.instance.country_code'), 403);

        $this->manageAssignmentId = $assignmentId;
        $this->manageAction = 'delegate';
        $this->manageTargetUserId = null;
        $this->manageReason = '';
        $this->resetValidation();
    }

    public function closeManage(): void
    {
        $this->manageAssignmentId = null;
        $this->manageTargetUserId = null;
        $this->manageReason = '';
        $this->resetValidation();
    }

    public function executeManage(): void
    {
        if ($this->manageAssignmentId === null) {
            return;
        }

        match ($this->manageAction) {
            'delegate' => $this->delegateRole($this->manageAssignmentId, $this->manageTargetUserId, $this->manageReason),
            'expire' => $this->expireRole($this->manageAssignmentId),
            'revoke' => $this->revokeRole($this->manageAssignmentId, $this->manageReason),
            default => throw ValidationException::withMessages(['manageAction' => 'The access action is invalid.']),
        };

        $this->closeManage();
    }


    #[Computed]
    public function assignments()
    {
        if (! $this->isAdministrator()) {
            return collect();
        }

        return RoleAssignment::query()
            ->with('user')
            ->where('country_code', config('health_financing.instance.country_code'))
            ->latest()
            ->get();
    }

    #[Computed]
    public function users()
    {
        if (! $this->isAdministrator()) {
            return collect();
        }

        return User::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function canManage(): bool
    {
        return $this->isAdministrator();
    }

    #[Computed]
    public function assignableRoles()
    {
        return Role::query()->where('name', '!=', 'instance-administrator')->orderBy('name')->get();
    }

    #[Computed]
    public function assignableRoleNames(): array
    {
        return $this->assignableRoles->pluck('name')->all();
    }

    /** @return list<string> */
    private function approveActionsFor(string $role): array
    {
        $role = Role::query()->where('name', $role)->first();

        if ($role === null) {
            return [];
        }

        return $role->permissions
            ->pluck('name')
            ->filter(fn (string $name): bool => str_starts_with($name, 'approve:'))
            ->values()
            ->all();
    }

    public function render(): mixed
    {
        return $this->view();
    }

    private RoleService $roleService;

    private function ensureAdministrator(): void
    {
        abort_unless($this->isAdministrator(), 403);
    }

    private function isAdministrator(): bool
    {
        $user = auth()->user();

        return $user?->hasRole('instance-administrator') === true
            && $user->hasPermissionTo('manage roles');
    }
}

?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Access control', 'url' => route('administration.roles')], ['label' => 'Role assignment']]" />
    <x-layout.page-header eyebrow="System" title="Role assignment" description="Assign, delegate, expire, and revoke application roles without changing statistical authority." />
    @if (! $this->canManage)
<x-ui.empty-state title="Role management is restricted" description="You need instance administrator permission to manage roles and access assignments." icon="governance" />
    @else
    @if ($message)<x-ui.alert variant="success" title="Access updated">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary title="Role change requires attention" />
    <x-ui.panel title="Assign application role" description="Manage roles and their approval actions.">
        <form wire:submit="assignRole" class="grid gap-4 md:grid-cols-2">
            <x-ui.select id="role-target" label="User" wire:model="targetUserId" required>
                <option value="">Select a user</option>
                @foreach ($this->users as $user)
                    <option value="{{ $user->id }}">{{ $user->name }} ({{ $user->email }})</option>
                @endforeach
            </x-ui.select>
            <x-ui.select id="role-name" label="Role" wire:model="role" required>
                @foreach ($this->assignableRoles as $assignableRole)
                    <option value="{{ $assignableRole->name }}">{{ str($assignableRole->name)->headline() }}</option>
                @endforeach
            </x-ui.select>
            <div class="md:col-span-2">
                <fieldset>
                    <legend class="text-sm font-medium text-foreground">Permitted actions</legend>
                    <div class="mt-2 flex flex-wrap gap-3">
                    @forelse ($this->approveActionsFor($this->role) as $action)
                        <label class="inline-flex items-center gap-2 text-sm text-muted">
                            <input type="checkbox" wire:model="actions" value="{{ $action }}" class="rounded border-border text-primary focus:ring-primary" />
                            {{ str($action)->after(':')->title() }}
                        </label>
                    @empty
                        <p class="text-sm text-muted">This role has no approval actions.</p>
                    @endforelse
                    </div>
                </fieldset>
            </div>
            <x-ui.input id="effective-from" label="Effective from" type="date" wire:model="effectiveFrom" required />
            <x-ui.input id="effective-until" label="Effective until" type="date" wire:model="effectiveUntil" />
            <x-ui.textarea id="role-reason" label="Reason" wire:model="reason" class="md:col-span-2" required />
            <div class="flex items-end justify-end">
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="assignRole"><span wire:loading.remove wire:target="assignRole">Assign role</span><span wire:loading wire:target="assignRole">Assigning role...</span></x-ui.button>
            </div>
            @error('*')<p class="text-sm text-danger md:col-span-2">{{ $message }}</p>@enderror
        </form>
    </x-ui.panel>

    <x-ui.panel title="Current role assignments" description="Active, expired, and revoked assignments with their validity windows.">
        <x-data.table>
            <table class="min-w-full divide-y divide-border text-left">
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">User</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Role</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Validity</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->assignments as $assignment)
                        <tr wire:key="role-assignment-{{ $assignment->id }}"><td class="px-5 py-4 text-sm font-medium text-foreground">{{ $assignment->user->name }}</td><td class="px-5 py-4 text-sm text-muted">{{ str($assignment->role)->headline() }}</td><td class="px-5 py-4 text-sm text-muted">{{ $assignment->effective_from?->toDateString() }}{{ $assignment->effective_until ? ' - '.$assignment->effective_until->toDateString() : '' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $assignment->revoked_at ? 'Revoked' : 'Active' }}</td><td class="whitespace-nowrap px-5 py-4 text-right text-sm">@if (! $assignment->revoked_at)<x-ui.button type="button" size="compact" variant="secondary" wire:click="openManage({{ $assignment->id }})">Manage</x-ui.button>@else<span class="text-xs text-muted">No actions</span>@endif</td></tr>
                    @empty
    <x-data.empty-row :colspan="5" title="No role assignments yet" description="Assign a role to begin managing access." icon="governance" />
                    @endforelse
                </tbody>
            </table>
        </x-data.table>
    </x-ui.panel>
    @endif
    @if ($manageAssignmentId)
        <x-ui.modal id="manage-role-assignment" title="Manage role assignment" description="Delegate access or end this assignment with an auditable reason." :close-url="route('administration.roles.assign')">
            <form wire:submit="executeManage" class="space-y-4">
                <x-ui.select label="Action" wire:model.live="manageAction"><option value="delegate">Delegate</option><option value="expire">Expire</option><option value="revoke">Revoke</option></x-ui.select>
                @if ($manageAction === 'delegate')<x-ui.select label="Delegate to" wire:model="manageTargetUserId" required><option value="">Select a user</option>@foreach ($this->users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</x-ui.select>@endif
                @if ($manageAction !== 'expire')<x-ui.textarea label="Reason" wire:model="manageReason" required />@else<p class="text-sm text-muted">Expiring ends this assignment without revoking its history.</p>@endif
                @if ($manageAction === 'revoke')<p class="text-sm text-danger">Revocation is irreversible and removes this assignment from current authorization.</p>@endif
                <div class="flex flex-wrap justify-end gap-2"><x-ui.button type="button" variant="secondary" wire:click="closeManage">Cancel</x-ui.button><x-ui.button type="submit" variant="{{ $manageAction === 'revoke' ? 'danger' : 'primary' }}" wire:confirm="Confirm this role assignment change?">Confirm {{ ucfirst($manageAction) }}</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>

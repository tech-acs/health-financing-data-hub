<?php

use App\Models\User;
use App\Models\RoleAssignment;
use App\Services\RoleService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $view = 'index';

    public string $newUserName = '';

    public string $newUserEmail = '';

    public string $newUserPassword = '';

    public string $newUserPasswordConfirmation = '';

    public array $delegationTargets = [];

    public array $delegationReasons = [];

    public array $revocationReasons = [];

    public ?int $manageAssignmentId = null;

    public string $manageAction = 'delegate';

    public ?int $manageTargetUserId = null;

    public string $manageReason = '';

    public ?string $message = null;

    private RoleService $roleService;

    public function boot(RoleService $roleService): void
    {
        $this->roleService = $roleService;
    }

    public function mount(): void
    {
        $this->view = request()->routeIs('administration.users.create') ? 'create' : 'index';
    }

    public function createUser(): void
    {
        $this->ensureAdministrator();

        $validated = $this->validate([
            'newUserName' => ['required', 'string', 'max:255'],
            'newUserEmail' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'newUserPassword' => ['required', 'string', 'min:12', 'same:newUserPasswordConfirmation'],
        ]);

        User::query()->create([
            'name' => $validated['newUserName'],
            'email' => $validated['newUserEmail'],
            'password' => Hash::make($validated['newUserPassword']),
            'country_code' => config('health_financing.instance.country_code'),
        ]);

        $this->redirectRoute('administration.users', ['created' => '1']);
    }

    public function openManage(int $assignmentId, string $action): void
    {
        $this->ensureAdministrator();
        $assignment = RoleAssignment::query()->findOrFail($assignmentId);
        abort_if($assignment->revoked_at !== null || $assignment->country_code !== config('health_financing.instance.country_code'), 403);
        abort_unless(in_array($action, ['delegate', 'expire', 'revoke'], true), 422);

        $this->manageAssignmentId = $assignmentId;
        $this->manageAction = $action;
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

    public function delegateRole(int $assignmentId, ?int $targetUserId = null, ?string $reason = null): void
    {
        $this->ensureAdministrator();
        $validated = Validator::make([
            'assignmentId' => $assignmentId,
            'targetUserId' => $targetUserId,
            'reason' => $reason,
        ], [
            'assignmentId' => ['required', 'integer', Rule::exists('role_assignments', 'id')],
            'targetUserId' => ['required', 'integer', Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();
        $assignment = RoleAssignment::query()->findOrFail($validated['assignmentId']);
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);
        $target = User::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($validated['targetUserId']);
        $this->roleService->delegate(auth()->user(), $assignment, $target, $validated['reason']);
        $this->message = 'Role delegated to the selected user.';
    }

    public function expireRole(int $assignmentId): void
    {
        $this->ensureAdministrator();
        $assignment = RoleAssignment::query()->findOrFail($assignmentId);
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);
        $this->roleService->expire(auth()->user(), $assignment);
        $this->message = 'Role assignment expired.';
    }

    public function revokeRole(int $assignmentId, ?string $reason = null): void
    {
        $this->ensureAdministrator();
        $validated = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:2000']])->validate();
        $assignment = RoleAssignment::query()->findOrFail($assignmentId);
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);
        $this->roleService->revoke(auth()->user(), $assignment, $validated['reason']);
        $this->message = 'Role assignment revoked and recorded in the authorization history.';
    }

    public function assignmentStatus(RoleAssignment $assignment): string
    {
        if ($assignment->revoked_at !== null) {
            return 'Revoked';
        }
        if ($assignment->effective_until !== null && $assignment->effective_until->lt(now())) {
            return 'Expired';
        }
        if ($assignment->effective_from->isFuture()) {
            return 'Scheduled';
        }
        return 'Active';
    }

    #[Computed]
    public function users()
    {
        if (! $this->isAdministrator()) {
            return collect();
        }

        return User::query()
            ->with([
                'roles',
                'roleAssignments' => fn ($query) => $query->where('country_code', config('health_financing.instance.country_code'))->latest('effective_from'),
            ])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->orderBy('name')
            ->get();
    }

    public function render(): mixed
    {
        return $this->view();
    }

    private function ensureAdministrator(): void
    {
        abort_unless($this->isAdministrator(), 403);
    }

    private function isAdministrator(): bool
    {
        $user = auth()->user();

        return $user?->hasRole('administrator') === true
            && $user->hasPermissionTo('manage:roles');
    }
}

?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Access control', 'url' => route('administration.roles')], ['label' => 'Users']]" />
    @if ($view === 'create')
        <x-layout.page-header eyebrow="System" title="Create user" description="Add a user to this instance before assigning governed roles."><x-slot name="actions"><x-ui.button :href="route('administration.users')" variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to users</x-ui.button></x-slot></x-layout.page-header>
        <x-ui.validation-summary title="User creation requires attention" />
        <x-ui.panel title="New user" description="The user can be assigned an application role after creation."><form wire:submit="createUser" class="grid gap-4 md:grid-cols-2"><x-ui.input id="new-user-name" label="Name" wire:model="newUserName" required /><x-ui.input id="new-user-email" label="Email" type="email" wire:model="newUserEmail" required /><x-ui.input id="new-user-password" label="Password" type="password" wire:model="newUserPassword" required hint="Use at least 12 characters." /><x-ui.input id="new-user-password-confirmation" label="Confirm password" type="password" wire:model="newUserPasswordConfirmation" required /><div class="flex justify-end gap-2 md:col-span-2"><x-ui.button :href="route('administration.users')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">Create user</x-ui.button></div></form></x-ui.panel>
    @else
        <x-layout.page-header eyebrow="System" title="Users" description="Review users in this instance and open the dedicated role-assignment workflow."><x-slot name="actions"><x-ui.button :href="route('administration.users.create')"><x-ui.icon name="plus" size="4" /> Add user</x-ui.button></x-slot></x-layout.page-header>
        @if (request()->query('created'))<x-ui.alert variant="success" title="User created">The user can now receive an application role.</x-ui.alert>@endif
        @if ($message)<x-ui.alert variant="success" title="Access updated">{{ $message }}</x-ui.alert>@endif
        <x-ui.validation-summary title="Role change requires attention" />
        @if (! $this->isAdministrator())
            <x-ui.empty-state title="User management is restricted" description="You need administrator permission to manage users and access assignments." icon="users" />
        @else
            <x-ui.panel title="Users" description="Assign new roles or manage existing assignments directly from each user row.">
                <x-data.table><table class="min-w-full divide-y divide-border text-left"><thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">User</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Role assignments</th><th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->users as $user)<tr wire:key="user-{{ $user->id }}"><td class="px-5 py-4 align-top"><div class="text-sm font-medium text-foreground">{{ $user->name }}</div><div class="text-xs text-muted">{{ $user->email }}</div></td><td class="px-5 py-4 align-top"><div class="grid gap-3">@forelse ($user->roleAssignments as $assignment)<div wire:key="user-{{ $user->id }}-assignment-{{ $assignment->id }}" class="rounded-md border border-border p-3"><div class="flex flex-wrap items-center gap-2"><span class="text-sm font-medium text-foreground">{{ str($assignment->role)->headline() }}</span><x-ui.badge variant="{{ $this->assignmentStatus($assignment) === 'Active' ? 'success' : 'neutral' }}">{{ $this->assignmentStatus($assignment) }}</x-ui.badge><x-ui.badge variant="neutral">From {{ $assignment->effective_from?->toDateString() }} to {{ $assignment->effective_until?->toDateString() ?? 'Open-ended' }}</x-ui.badge></div>@if (! $assignment->revoked_at && $this->assignmentStatus($assignment) !== 'Expired')<div class="mt-3 grid gap-2 sm:flex sm:flex-wrap"><x-ui.button type="button" size="compact" variant="secondary" wire:click="openManage({{ $assignment->id }}, 'delegate')">Delegate</x-ui.button><x-ui.button type="button" size="compact" variant="secondary" wire:click="openManage({{ $assignment->id }}, 'expire')">Expire</x-ui.button><x-ui.button type="button" size="compact" variant="danger" wire:click="openManage({{ $assignment->id }}, 'revoke')">Revoke</x-ui.button></div>@endif</div>@empty @forelse ($user->roles as $role)<div wire:key="user-{{ $user->id }}-role-{{ $role->id }}" class="rounded-md border border-border p-3"><div class="flex flex-wrap items-center gap-2"><span class="text-sm font-medium text-foreground">{{ str($role->name)->headline() }}</span><x-ui.badge variant="info">System role</x-ui.badge></div></div>@empty<span class="text-sm text-muted">No role assignments</span>@endforelse @endforelse</div></td><td class="whitespace-nowrap px-5 py-4 text-right align-top"><x-ui.button :href="route('administration.roles.assign', ['user' => $user->id])" size="compact" variant="secondary">Assign role</x-ui.button></td></tr>@empty<x-data.empty-row :colspan="3" title="No users in this instance" description="Users available for role assignment will appear here." icon="users" />@endforelse</tbody></table></x-data.table>
            </x-ui.panel>
        @endif
    @endif
    @if ($manageAssignmentId)
        <x-ui.modal id="manage-role-assignment" title="{{ ucfirst($manageAction) }} role assignment" description="{{ $manageAction === 'delegate' ? 'Delegate this role to another user with an auditable reason.' : ($manageAction === 'expire' ? 'End this assignment without removing its history.' : 'Revoke this assignment and preserve the decision in the audit history.') }}" :close-url="route('administration.users')">
            <form wire:submit="executeManage" class="space-y-4">
                @if ($manageAction === 'delegate')<x-ui.select label="Delegate to" wire:model="manageTargetUserId" required><option value="">Select a user</option>@foreach ($this->users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</x-ui.select>@endif
                @if ($manageAction !== 'expire')<x-ui.textarea label="Reason" wire:model="manageReason" required />@else<p class="text-sm text-muted">Expiring ends this assignment without revoking its history.</p>@endif
                @if ($manageAction === 'revoke')<p class="text-sm text-danger">Revocation is irreversible and removes this assignment from current authorization.</p>@endif
                <div class="grid gap-2 sm:flex sm:flex-wrap sm:justify-end"><x-ui.button type="button" variant="secondary" wire:click="closeManage">Cancel</x-ui.button><x-ui.button type="submit" variant="{{ $manageAction === 'revoke' ? 'danger' : 'primary' }}" wire:confirm="Confirm this role assignment change?">Confirm {{ ucfirst($manageAction) }}</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>

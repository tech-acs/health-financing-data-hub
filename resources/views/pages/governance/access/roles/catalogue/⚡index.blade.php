<?php

use App\Models\Role;
use App\Services\RoleDefinitionService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Spatie\Permission\Models\Permission;

new class extends Component
{
    public string $view = 'index';

    public ?int $roleId = null;

    public string $roleName = '';

    public string $roleDescription = '';

    public array $selectedPermissions = [];

    public ?int $deleteRoleId = null;

    public ?int $expandedRoleId = null;

    private RoleDefinitionService $roleDefinitionService;

    public function boot(RoleDefinitionService $roleDefinitionService): void
    {
        $this->roleDefinitionService = $roleDefinitionService;
    }

    public function mount(): void
    {
        $this->view = match (true) {
            request()->routeIs('administration.roles.create') => 'create',
            request()->routeIs('administration.roles.edit') => 'edit',
            default => 'index',
        };

        if ($this->view !== 'edit') {
            return;
        }

        $routeRole = request()->route('role');
        $role = $routeRole instanceof Role ? $routeRole : Role::query()->findOrFail($routeRole);
        $this->roleId = $role->id;
        $this->roleName = $role->name;
        $this->roleDescription = $role->description ?? '';
        $this->selectedPermissions = $role->permissions->pluck('name')->all();
    }

    public function createRole(): void
    {
        $this->ensureAdministrator();
        $validated = $this->validate($this->roleRules());

        $this->roleDefinitionService->create([
            'name' => $validated['roleName'],
            'description' => $validated['roleDescription'],
            'permissions' => $validated['selectedPermissions'],
        ]);

        $this->redirectRoute('administration.roles', ['created' => '1']);
    }

    public function updateRole(): void
    {
        $this->ensureAdministrator();
        $role = Role::query()->findOrFail($this->roleId);
        $validated = $this->validate($this->roleRules($role));

        $this->roleDefinitionService->update($role, [
            'name' => $validated['roleName'],
            'description' => $validated['roleDescription'],
            'permissions' => $validated['selectedPermissions'],
        ]);

        $this->redirectRoute('administration.roles', ['updated' => '1']);
    }

    public function requestDelete(int $roleId): void
    {
        $this->deleteRoleId = $roleId;
    }

    public function cancelDelete(): void
    {
        $this->deleteRoleId = null;
    }

    public function deleteRole(): void
    {
        $this->ensureAdministrator();
        $role = Role::query()->findOrFail($this->deleteRoleId);
        $this->roleDefinitionService->delete($role);
        $this->redirectRoute('administration.roles', ['deleted' => '1']);
    }

    public function toggleRoleDetails(int $roleId): void
    {
        $this->expandedRoleId = $this->expandedRoleId === $roleId ? null : $roleId;
    }

    #[Computed]
    public function roles()
    {
        return Role::query()->with('permissions')->orderBy('name')->get();
    }

    #[Computed]
    public function allPermissions()
    {
        return Permission::query()->orderBy('name')->get();
    }

    #[Computed]
    public function permissionGroups()
    {
        return $this->allPermissions->groupBy(fn (Permission $permission): string => str($permission->name)->before(':')->headline());
    }

    public function rolePermissionGroups(Role $role)
    {
        return $role->permissions->groupBy(fn (Permission $permission): string => str($permission->name)->before(':')->headline());
    }

    public function groupHasHighImpact($permissions): bool
    {
        return $permissions->contains(fn (Permission $permission): bool => str_starts_with($permission->name, 'approve:'));
    }

    public function togglePermissionGroup(string $group): void
    {
        $permissions = $this->permissionGroups->get($group, collect());
        $permissionNames = $permissions->pluck('name')->all();

        if (count(array_intersect($permissionNames, $this->selectedPermissions)) === count($permissionNames)) {
            $this->selectedPermissions = array_values(array_diff($this->selectedPermissions, $permissionNames));

            return;
        }

        $this->selectedPermissions = array_values(array_unique([...$this->selectedPermissions, ...$permissionNames]));
    }

    public function selectedPermissionCount($permissions): int
    {
        return count(array_intersect($permissions->pluck('name')->all(), $this->selectedPermissions));
    }

    public function render(): mixed
    {
        return $this->view();
    }

    /** @return array<string, array<int, string|Rule>> */
    private function roleRules(?Role $role = null): array
    {
        return [
            'roleName' => ['required', 'string', 'max:255', Rule::unique('roles', 'name')->ignore($role?->id)->where('guard_name', 'web')],
            'roleDescription' => ['nullable', 'string', 'max:2000'],
            'selectedPermissions' => ['array'],
            'selectedPermissions.*' => ['string', Rule::exists('permissions', 'name')],
        ];
    }

    private function ensureAdministrator(): void
    {
        abort_unless(auth()->user()?->hasRole('administrator') === true && auth()->user()->hasPermissionTo('manage:roles'), 403);
    }
}

?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Access control']]" />
    @if ($view === 'index')
        <x-layout.page-header eyebrow="System" title="Access control" description="Manage application roles and the permissions they carry within this instance.">
            <x-slot name="actions"><x-ui.button :href="route('administration.roles.create')"><x-ui.icon name="plus" size="4" /> Add role</x-ui.button></x-slot>
        </x-layout.page-header>
        @if (request()->query('created'))<x-ui.alert variant="success" title="Role created">The role is now available for assignment.</x-ui.alert>@endif
        @if (request()->query('updated'))<x-ui.alert variant="success" title="Role updated">The role definition is up to date.</x-ui.alert>@endif
        @if (request()->query('deleted'))<x-ui.alert variant="success" title="Role deleted">The role was removed.</x-ui.alert>@endif
        <x-ui.validation-summary title="Role definition requires attention" />
        <x-ui.panel title="Application roles" description="Permission coverage is summarized by section. Open a role to inspect its complete permission set.">
            <x-data.table><table class="min-w-full divide-y divide-border text-left">
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Role</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Permission sections</th><th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->roles as $role)
                        <tr wire:key="role-{{ $role->id }}"><td class="px-5 py-4"><div class="text-sm font-medium text-foreground">{{ str($role->name)->headline() }}</div><div class="mt-1 text-xs text-muted">{{ $role->description ?: 'No description provided' }}</div></td><td class="px-5 py-4"><div class="grid gap-2 sm:flex sm:flex-wrap">@forelse ($this->rolePermissionGroups($role) as $group => $permissions)<x-ui.badge variant="{{ $this->groupHasHighImpact($permissions) ? 'warning' : 'info' }}">{{ $group }}: {{ $permissions->count() }}{{ $this->groupHasHighImpact($permissions) ? ' · High impact' : '' }}</x-ui.badge>@empty<span class="text-xs text-muted">No permissions</span>@endforelse</div></td><td class="whitespace-nowrap px-5 py-4 text-right"><div class="inline-flex items-center justify-end gap-2"><x-ui.button type="button" size="compact" variant="secondary" wire:click="toggleRoleDetails({{ $role->id }})">{{ $expandedRoleId === $role->id ? 'Hide permissions' : 'View permissions' }}</x-ui.button>@if ($role->name !== 'administrator')<x-ui.button :href="route('administration.roles.edit', ['role' => $role->id])" size="compact" variant="secondary">Edit</x-ui.button><x-ui.action-menu label="More actions for {{ $role->name }}"><button type="button" role="menuitem" wire:click="requestDelete({{ $role->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-danger">Delete</button></x-ui.action-menu>@endif</div></td></tr>
                        @if ($expandedRoleId === $role->id)<tr wire:key="role-details-{{ $role->id }}"><td colspan="3" class="bg-surface-muted px-5 py-5"><div class="grid gap-4 md:grid-cols-2">@foreach ($this->rolePermissionGroups($role) as $group => $permissions)<div><div class="flex items-center gap-2"><h3 class="text-sm font-semibold text-foreground">{{ $group }}</h3>@if ($this->groupHasHighImpact($permissions))<x-ui.badge variant="warning">High impact</x-ui.badge>@endif</div><ul class="mt-2 grid gap-1 text-sm text-muted">@foreach ($permissions as $permission)<li>{{ $permission->name }}</li>@endforeach</ul></div>@endforeach</div></td></tr>@endif
                    @empty<x-data.empty-row :colspan="3" title="No application roles defined" description="Create an application role to group permissions." icon="governance" />@endforelse
                </tbody>
            </table></x-data.table>
        </x-ui.panel>
        @if ($deleteRoleId)
            <x-ui.modal title="Delete role" description="Deleting a role is allowed only when it has no assignments. This action is recorded in the governance history." :close-url="route('administration.roles')">
                <div class="flex justify-end gap-2"><x-ui.button type="button" variant="secondary" wire:click="cancelDelete">Cancel</x-ui.button><x-ui.button type="button" variant="danger" wire:click="deleteRole" wire:confirm="Delete this role?">Delete role</x-ui.button></div>
            </x-ui.modal>
        @endif
    @elseif ($view === 'create' || $view === 'edit')
        <x-layout.page-header eyebrow="System" title="{{ $view === 'create' ? 'Create role' : 'Edit role' }}" description="Define a role and the permissions it carries."><x-slot name="actions"><x-ui.button :href="route('administration.roles')" variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to roles</x-ui.button></x-slot></x-layout.page-header>
        <x-ui.validation-summary title="Role definition requires attention" />
        <x-ui.panel title="{{ $view === 'create' ? 'New role' : 'Role definition' }}" description="Approval permissions are marked once at the section level as high impact.">
            <form wire:submit="{{ $view === 'create' ? 'createRole' : 'updateRole' }}" class="grid gap-4 md:grid-cols-2"><x-ui.input id="role-name" label="Role name" wire:model="roleName" required /><x-ui.textarea id="role-description" label="Description" wire:model="roleDescription" class="md:col-span-2" /><fieldset class="md:col-span-2"><legend class="text-sm font-medium text-foreground">Permissions</legend><div class="mt-2 columns-1 gap-4 md:columns-2 xl:columns-3">@foreach ($this->permissionGroups as $group => $permissions)<div class="mb-4 break-inside-avoid rounded-md border border-border p-4"><div class="flex items-start justify-between gap-3"><div><div class="flex items-center gap-2"><h3 class="text-sm font-semibold text-foreground">{{ $group }}</h3>@if ($this->groupHasHighImpact($permissions))<x-ui.badge variant="warning">High impact</x-ui.badge>@endif</div><p class="mt-1 text-xs text-muted">{{ $this->selectedPermissionCount($permissions) }} of {{ $permissions->count() }} selected</p></div><x-ui.checkbox label="Select all" wire:click="togglePermissionGroup('{{ $group }}')" :checked="$this->selectedPermissionCount($permissions) === $permissions->count()" /></div><div class="mt-3 grid gap-2">@foreach ($permissions as $permission)<x-ui.checkbox id="permission-{{ $permission->id }}" label="{{ $permission->name }}" wire:model.live="selectedPermissions" value="{{ $permission->name }}" />@endforeach</div></div>@endforeach</div></fieldset><div class="flex justify-end gap-2 md:col-span-2"><x-ui.button :href="route('administration.roles')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">{{ $view === 'create' ? 'Create role' : 'Save changes' }}</x-ui.button></div></form>
        </x-ui.panel>
    @endif
</div>

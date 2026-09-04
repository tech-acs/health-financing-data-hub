<?php

use App\Services\RoleDefinitionService;
use App\Models\Role;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Spatie\Permission\Models\Permission;

new class extends Component
{
    public ?string $modal = null;

    public ?int $roleId = null;

    public string $roleName = '';

    public string $roleDescription = '';

    public array $selectedPermissions = [];

    public ?int $deleteRoleId = null;

    public function boot(RoleDefinitionService $roleDefinitionService): void
    {
        $this->roleDefinitionService = $roleDefinitionService;
    }

    public function mount(): void
    {
        $this->modal = match (request()->route()?->getName()) {
            'administration.roles.create' => 'create',
            'administration.roles.edit' => 'edit',
            default => request()->query('modal'),
        };

        $routeRole = request()->route('role');
        $roleId = $routeRole instanceof Role ? $routeRole->id : ($routeRole ?? request()->query('role'));

        if ($this->modal === 'edit' && $roleId !== null && ($role = Role::query()->find($roleId)) === null) {
            abort(404);
        }

        if ($this->modal === 'edit' && $role = Role::query()->find($roleId)) {
            $this->roleId = $role->id;
            $this->roleName = $role->name;
            $this->roleDescription = $role->description ?? '';
            $this->selectedPermissions = $role->permissions->pluck('name')->all();
        }
    }

    public function openCreate(): void
    {
        $this->redirectRoute('administration.roles.create');
    }

    public function openEdit(int $roleId): void
    {
        $this->redirectRoute('administration.roles.edit', ['role' => $roleId]);
    }

    public function createRole(): void
    {
        $this->ensureAdministrator();

        $validated = $this->validate([
            'roleName' => ['required', 'string', 'max:255', Rule::unique('roles', 'name')->where('guard_name', 'web')],
            'roleDescription' => ['nullable', 'string', 'max:2000'],
            'selectedPermissions' => ['array'],
            'selectedPermissions.*' => ['string', Rule::exists('permissions', 'name')],
        ]);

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

        $validated = $this->validate([
            'roleName' => ['required', 'string', 'max:255', Rule::unique('roles', 'name')->ignore($role->id)->where('guard_name', 'web')],
            'roleDescription' => ['nullable', 'string', 'max:2000'],
            'selectedPermissions' => ['array'],
            'selectedPermissions.*' => ['string', Rule::exists('permissions', 'name')],
        ]);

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

    #[Computed]
    public function roles()
    {
        return Role::query()->with('permissions')->orderBy('name')->get();
    }

    #[Computed]
    public function allPermissions()
    {
        return Permission::query()->with('roles')->orderBy('name')->get();
    }

    #[Computed]
    public function permissionGroups()
    {
        return $this->allPermissions->groupBy(fn (Permission $permission): string => str($permission->name)->before(':')->headline());
    }

    public function permissionRisk(string $permission): string
    {
        return str_starts_with($permission, 'approve:') ? 'High impact' : 'Standard';
    }

    #[Computed]
    public function pendingDeleteRole()
    {
        if ($this->deleteRoleId === null) {
            return null;
        }

        return Role::query()->find($this->deleteRoleId);
    }

    public function render(): mixed
    {
        return $this->view();
    }

    private RoleDefinitionService $roleDefinitionService;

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
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Access control']]" />
        <x-layout.page-header eyebrow="System" title="Access control" description="Manage application roles and the permissions they carry within this instance.">
        <x-slot name="actions"><x-ui.button :href="route('administration.roles.create')"><x-ui.icon name="plus" size="4" /> Add role</x-ui.button></x-slot>
    </x-layout.page-header>

    @if (request()->query('created'))<x-ui.alert variant="success" title="Role created">The role is now available for assignment.</x-ui.alert>@endif
    @if (request()->query('updated'))<x-ui.alert variant="success" title="Role updated">The role name and permission set are up to date.</x-ui.alert>@endif
    @if (request()->query('deleted'))<x-ui.alert variant="success" title="Role deleted">The role was removed.</x-ui.alert>@endif

    <x-ui.validation-summary title="Role definition requires attention" />

    <x-ui.panel title="Application roles" description="Named roles that group permissions for assignment.">
        <x-data.table>
            <table class="min-w-full divide-y divide-border text-left">
                <thead class="bg-surface-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Role</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Permissions</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->roles as $role)
                        <tr wire:key="role-{{ $role->id }}">
                            <td class="px-5 py-4"><div class="text-sm font-medium text-foreground">{{ str($role->name)->headline() }}</div><div class="mt-1 text-xs text-muted">{{ $role->description ?: 'No description provided' }}</div></td>
                            <td class="px-5 py-4">
                                <div class="flex flex-wrap gap-1.5">
                                    @forelse ($role->permissions->sortBy('name') as $permission)
                                        <x-ui.badge variant="info">{{ $permission->name }}</x-ui.badge>
                                    @empty
                                        <span class="text-xs text-muted">No permissions</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-5 py-4 text-right">
                                <div class="inline-flex items-center justify-end gap-2">
                                    @if ($role->name !== 'administrator')
                                        <x-ui.button type="button" size="compact" variant="secondary" wire:click="openEdit({{ $role->id }})">Edit</x-ui.button>
                                    @endif
                                    @if ($role->name !== 'administrator')
                                        <x-ui.action-menu label="More actions for {{ $role->name }}">
                                            <button type="button" role="menuitem" wire:click="requestDelete({{ $role->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-danger hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Delete</button>
                                        </x-ui.action-menu>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
<x-data.empty-row :colspan="3" title="No application roles defined" description="Create an application role to group permissions." icon="governance" />
                    @endforelse
                </tbody>
            </table>
        </x-data.table>
    </x-ui.panel>

    <x-ui.panel title="Permissions" description="Permissions carried by application roles.">
        <x-data.table>
            <table class="min-w-full divide-y divide-border text-left">
                <thead class="bg-surface-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Permission</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Assigned to roles</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->allPermissions as $permission)
                        <tr>
                            <td class="px-5 py-4 text-sm text-foreground">{{ $permission->name }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $permission->roles->pluck('name')->map(fn ($name) => str($name)->headline())->join(', ') ?: 'Not assigned' }}</td>
                        </tr>
                    @empty
<x-data.empty-row :colspan="2" title="No permissions defined" description="Available permissions will appear here when the access catalogue is configured." icon="governance" />
                    @endforelse
                </tbody>
            </table>
        </x-data.table>
    </x-ui.panel>

    @if ($modal === 'create')
        <x-ui.modal title="New role" description="Define an application role and the permissions it carries." :close-url="route('administration.roles')">
            <form wire:submit="createRole" class="space-y-4">
                <x-ui.input id="new-role-name" label="Role name" wire:model="roleName" required />
                <x-ui.textarea id="new-role-description" label="Description" wire:model="roleDescription" />
                <fieldset>
                    <legend class="text-sm font-medium text-foreground">Permissions</legend>
                    <div class="mt-2 grid gap-1.5">
                        @foreach ($this->permissionGroups as $group => $permissions)
                            <div class="border-b border-border py-3 last:border-0">
                                <h3 class="text-sm font-semibold text-foreground">{{ $group }}</h3>
                                <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                    @foreach ($permissions as $permission)
                                        <label class="inline-flex items-start gap-2 text-sm text-muted">
                                            <input type="checkbox" wire:model="selectedPermissions" value="{{ $permission->name }}" class="mt-0.5 rounded border-border text-primary focus:ring-primary" />
                                            <span><span class="block">{{ $permission->name }}</span><span class="text-xs text-muted">{{ $this->permissionRisk($permission->name) }}</span></span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </fieldset>
                <div class="flex justify-end gap-2">
                    <x-ui.button href="{{ route('administration.roles') }}" variant="secondary">Cancel</x-ui.button>
                    <x-ui.button type="submit">Create role</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endif

    @if ($modal === 'edit' && $roleId)
        <x-ui.modal title="Edit role" description="Update the role name and the permissions it carries." :close-url="route('administration.roles')">
            <form wire:submit="updateRole" class="space-y-4">
                <x-ui.input id="edit-role-name" label="Role name" wire:model="roleName" required />
                <x-ui.textarea id="edit-role-description" label="Description" wire:model="roleDescription" />
                <fieldset>
                    <legend class="text-sm font-medium text-foreground">Permissions</legend>
                    <div class="mt-2 grid gap-1.5">
                        @foreach ($this->permissionGroups as $group => $permissions)
                            <div class="border-b border-border py-3 last:border-0">
                                <h3 class="text-sm font-semibold text-foreground">{{ $group }}</h3>
                                <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                    @foreach ($permissions as $permission)
                                        <label class="inline-flex items-start gap-2 text-sm text-muted">
                                            <input type="checkbox" wire:model="selectedPermissions" value="{{ $permission->name }}" class="mt-0.5 rounded border-border text-primary focus:ring-primary" />
                                            <span><span class="block">{{ $permission->name }}</span><span class="text-xs text-muted">{{ $this->permissionRisk($permission->name) }}</span></span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </fieldset>
                <div class="flex justify-end gap-2">
                    <x-ui.button href="{{ route('administration.roles') }}" variant="secondary">Cancel</x-ui.button>
                    <x-ui.button type="submit">Save changes</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endif

    @if ($this->pendingDeleteRole)
        <x-ui.modal title="Delete role" description="Deleting removes the role and its permission assignments." :close-url="route('administration.roles')">
            <p class="text-sm text-muted">Delete the <span class="font-semibold text-foreground">{{ $this->pendingDeleteRole->name }}</span> role? This cannot be undone.</p>
            <div class="mt-5 flex justify-end gap-2">
                <x-ui.button type="button" variant="secondary" wire:click="cancelDelete">Cancel</x-ui.button>
                <x-ui.button type="button" variant="danger" wire:click="deleteRole">Delete role</x-ui.button>
            </div>
        </x-ui.modal>
    @endif
</div>

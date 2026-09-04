<?php

use App\Models\User;
use App\Services\RoleService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Spatie\Permission\Models\Role;

new class extends Component
{
    public ?int $targetUserId = null;

    public string $role = 'approver';

    public string $effectiveFrom = '';

    public ?string $effectiveUntil = null;

    public string $reason = '';

    public ?string $message = null;

    public function boot(RoleService $roleService): void
    {
        $this->roleService = $roleService;
    }

    public function mount(): void
    {
        $assignable = $this->assignableRoleNames;

        $this->role = in_array('approver', $assignable, true) ? 'approver' : ($assignable[0] ?? 'approver');
        $this->effectiveFrom = now()->toDateString();
        $this->targetUserId = request()->integer('user') ?: null;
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
            'effectiveFrom' => ['required', 'date'],
            'effectiveUntil' => ['nullable', 'date', 'after:effectiveFrom'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $this->roleService->assign(auth()->user(), [
            'target_user_id' => $validated['targetUserId'],
            'role' => $validated['role'],
            'effective_from' => $validated['effectiveFrom'],
            'effective_until' => $validated['effectiveUntil'],
            'reason' => $validated['reason'],
        ]);

        $this->reset('targetUserId', 'reason', 'effectiveUntil');
        $this->message = 'Role assignment created.';
        $this->dispatch('role-assigned');
    }

    #[Computed]
    public function availableUsers()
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
        return Role::query()->where('name', '!=', 'administrator')->orderBy('name')->get();
    }

    #[Computed]
    public function assignableRoleNames(): array
    {
        return $this->assignableRoles->pluck('name')->all();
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

        return $user?->hasRole('administrator') === true
            && $user->hasPermissionTo('manage:roles');
    }
}

?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Access control', 'url' => route('administration.roles')], ['label' => 'Role assignments']]" />
    <x-layout.page-header eyebrow="System" title="Role assignments" description="Assign, delegate, expire, and revoke governed application roles."><x-slot name="actions"><x-ui.button :href="route('administration.users')" variant="secondary"><x-ui.icon name="arrow-left" size="4" /> Back to users</x-ui.button></x-slot></x-layout.page-header>
    @if (! $this->canManage)
        <x-ui.empty-state title="Role management is restricted" description="You need administrator permission to manage roles and access assignments." icon="governance" />
    @else
    @if ($message)<x-ui.alert variant="success" title="Access updated">{{ $message }}</x-ui.alert>@endif
    <x-ui.validation-summary title="Role change requires attention" />
    <x-ui.panel title="Assign application role" description="Assign the selected role and its governed permissions for a defined period.">
        <form wire:submit="assignRole" class="grid gap-4 md:grid-cols-2">
            <x-ui.select id="role-target" label="User" wire:model="targetUserId" required>
                <option value="">Select a user</option>
                @foreach ($this->availableUsers as $user)
                    <option value="{{ $user->id }}">{{ $user->name }} ({{ $user->email }})</option>
                @endforeach
            </x-ui.select>
            <x-ui.select id="role-name" label="Role" wire:model="role" required>
                @foreach ($this->assignableRoles as $assignableRole)
                    <option value="{{ $assignableRole->name }}">{{ str($assignableRole->name)->headline() }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.input id="effective-from" label="Effective from" type="date" wire:model="effectiveFrom" required />
            <x-ui.input id="effective-until" label="Effective until" type="date" wire:model="effectiveUntil" />
            <x-ui.textarea id="role-reason" label="Reason" wire:model="reason" class="md:col-span-2" required />
            <div class="flex items-end justify-end md:col-span-2">
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="assignRole"><span wire:loading.remove wire:target="assignRole">Assign role</span><span wire:loading wire:target="assignRole">Assigning role...</span></x-ui.button>
            </div>
            @error('*')<p class="text-sm text-danger md:col-span-2">{{ $message }}</p>@enderror
        </form>
    </x-ui.panel>

    @endif
</div>

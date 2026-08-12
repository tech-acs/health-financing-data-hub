<?php

namespace App\Livewire;

use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;

class RoleManagement extends Component
{
    public ?int $targetUserId = null;

    public string $role = 'approver';

    public array $actions = [];

    public string $effectiveFrom = '';

    public ?string $effectiveUntil = null;

    public string $reason = '';

    public ?string $releaseContext = null;

    public array $delegationTargets = [];

    public array $delegationReasons = [];

    public array $revocationReasons = [];

    public function boot(RoleService $roleService): void
    {
        $this->roleService = $roleService;
    }

    public function mount(): void
    {
        $this->actions = config('health_financing.roles.approver.actions');
        $this->effectiveFrom = now()->toDateString();
    }

    public function assignRole(): void
    {
        $this->ensureAdministrator();

        $validated = $this->validate([
            'targetUserId' => [
                'required',
                Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code')),
            ],
            'role' => ['required', Rule::in(array_keys(config('health_financing.roles')))],
            'actions' => ['required', 'array', 'min:1'],
            'actions.*' => ['string', Rule::in(config('health_financing.roles.approver.actions'))],
            'effectiveFrom' => ['required', 'date'],
            'effectiveUntil' => ['nullable', 'date', 'after:effectiveFrom'],
            'reason' => ['required', 'string', 'max:2000'],
            'releaseContext' => ['nullable', 'string', 'max:255'],
        ]);

        $this->roleService->assign(auth()->user(), [
            'target_user_id' => $validated['targetUserId'],
            'role' => $validated['role'],
            'actions' => $validated['actions'],
            'effective_from' => $validated['effectiveFrom'],
            'effective_until' => $validated['effectiveUntil'],
            'reason' => $validated['reason'],
            'release_context' => $validated['releaseContext'],
        ]);

        $this->reset('targetUserId', 'reason', 'releaseContext', 'effectiveUntil');
        $this->dispatch('role-assigned');
    }

    public function delegateRole(int $assignmentId, ?int $targetUserId = null, ?string $reason = null, ?string $releaseContext = null): void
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
            'releaseContext' => $releaseContext,
        ], [
            'assignmentId' => ['required', 'integer', Rule::exists('role_assignments', 'id')],
            'targetUserId' => ['required', 'integer', Rule::exists('users', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'reason' => ['required', 'string', 'max:2000'],
            'releaseContext' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $assignment = RoleAssignment::query()->findOrFail($validated['assignmentId']);
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);

        $target = User::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($validated['targetUserId']);

        $this->roleService->delegate(auth()->user(), $assignment, $target, $validated['reason'], $validated['releaseContext']);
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
        $this->dispatch('role-expired');
    }

    public function revokeRole(int $assignmentId, ?string $reason = null, ?string $releaseContext = null): void
    {
        $this->ensureAdministrator();

        $reason ??= $this->revocationReasons[$assignmentId]
            ?? $this->delegationReasons[$assignmentId]
            ?? null;

        $validated = Validator::make([
            'assignmentId' => $assignmentId,
            'reason' => $reason,
            'releaseContext' => $releaseContext,
        ], [
            'assignmentId' => ['required', 'integer', Rule::exists('role_assignments', 'id')],
            'reason' => ['required', 'string', 'max:2000'],
            'releaseContext' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $assignment = RoleAssignment::query()->findOrFail($validated['assignmentId']);
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);

        $this->roleService->revoke(auth()->user(), $assignment, $validated['reason'], $validated['releaseContext']);
        $this->dispatch('role-revoked');
    }

    public function render(): View
    {
        if (! $this->isAdministrator()) {
            return view('livewire.role-management', [
                'assignments' => collect(),
                'users' => collect(),
            ]);
        }

        return view('livewire.role-management', [
            'assignments' => RoleAssignment::query()
                ->with('user')
                ->where('country_code', config('health_financing.instance.country_code'))
                ->latest()
                ->get(),
            'users' => User::query()
                ->where('country_code', config('health_financing.instance.country_code'))
                ->orderBy('name')
                ->get(),
        ]);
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

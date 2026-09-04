<?php

declare(strict_types=1);

use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\ApprovalService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Spatie\Permission\Models\Role;

new class extends Component
{
    public ?int $reviewUserId = null;

    public ?int $workId = null;

    public string $action = 'approve:package';

    public ?array $verdict = null;

    private ApprovalService $approvalService;

    public function boot(ApprovalService $approvalService): void
    {
        $this->approvalService = $approvalService;
    }

    public function mount(): void
    {
        $this->reviewUserId = null;
    }

    public function updatedReviewUserId(): void
    {
        $this->verdict = null;
    }

    #[Computed]
    public function users()
    {
        return User::query()->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function works()
    {
        return ApprovalWork::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->with('owner:id,name')
            ->orderByDesc('id')
            ->get();
    }

    #[Computed]
    public function availableActions(): array
    {
        return Role::query()
            ->with('permissions')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->filter(fn (string $name): bool => str_starts_with($name, 'approve:'))
            ->unique()
            ->values()
            ->all();
    }

    #[Computed]
    public function reviewAssignments()
    {
        if (empty($this->reviewUserId)) {
            return collect();
        }

        return RoleAssignment::query()
            ->where('user_id', $this->reviewUserId)
            ->where('country_code', config('health_financing.instance.country_code'))
            ->orderByDesc('effective_from')
            ->get();
    }

    #[Computed]
    public function reviewRolePermissions(): array
    {
        if (empty($this->reviewUserId)) {
            return [];
        }

        $roleNames = $this->reviewAssignments
            ->pluck('role')
            ->unique()
            ->values();

        return Role::query()
            ->with('permissions')
            ->whereIn('name', $roleNames)
            ->get()
            ->mapWithKeys(fn (Role $role): array => [
                $role->name => $role->permissions
                    ->pluck('name')
                    ->filter(fn (string $permission): bool => str_starts_with($permission, 'approve:'))
                    ->sort()
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    #[Computed]
    public function currentApproveActions(): array
    {
        if (empty($this->reviewUserId)) {
            return [];
        }

        $user = User::query()->find($this->reviewUserId);

        if ($user === null) {
            return [];
        }

        return collect($this->availableActions)
            ->filter(fn (string $action): bool => $user->activeApprovalAssignmentFor($action) !== null)
            ->values()
            ->all();
    }

    #[Computed]
    public function events()
    {
        return AuthorizationEvent::query()
            ->with(['actor:id,name', 'target:id,name'])
            ->latest('id')
            ->limit(50)
            ->get();
    }

    public function runCheck(): void
    {
        $this->ensureAdministrator();

        $validated = $this->validate([
            'reviewUserId' => ['required', 'integer', Rule::exists('users', 'id')],
            'workId' => ['required', 'integer', Rule::exists('approval_works', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'action' => ['required', 'string', Rule::in($this->availableActions)],
        ], [], [
            'reviewUserId' => 'user',
            'workId' => 'work item',
            'action' => 'action',
        ]);

        $user = User::query()->findOrFail($validated['reviewUserId']);

        $this->verdict = $this->approvalService->verify($user, [
            'work_id' => $validated['workId'],
            'action' => $validated['action'],
        ]);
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

    public function reasonLabel(?string $reason): string
    {
        return match ($reason) {
            'country_owner_mismatch' => 'The work item owner is outside the configured country scope.',
            'action_work_mismatch' => 'The action does not match the work item type.',
            'self_approval' => 'The user cannot approve their own work item.',
            'role_not_authorized' => 'The user has no active role carrying this permission.',
            'self_approval_local' => 'Self-approval is enabled for this local gate.',
            default => 'No reason recorded.',
        };
    }

    public function eventReasonLabel(AuthorizationEvent $event): string
    {
        if ($event->reason === null) {
            return '—';
        }

        return str_starts_with($event->event_type, 'approval_')
            ? $this->reasonLabel($event->reason)
            : $event->reason;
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
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Access control', 'url' => route('administration.roles')], ['label' => 'Authorization & audit']]" />
    <x-layout.page-header eyebrow="System" title="Authorization & audit" description="Review application roles, approval assignments, and authorization history." />

    <x-ui.panel title="Authorization review" description="Inspect a user's role assignments and verify whether they may approve a selected work item.">
        <div class="max-w-sm">
            <x-ui.select id="review-user" label="User" wire:model.live="reviewUserId" required>
                <option value="">Select a user…</option>
                @foreach ($this->users as $user)
                    <option value="{{ $user->id }}">{{ $user->name }}</option>
                @endforeach
            </x-ui.select>
        </div>

        @if (empty($reviewUserId))
            <p class="mt-4 text-sm text-muted">Select a user to review their assignments and run an approval check.</p>
        @else
            <div class="mt-4 space-y-3">
                <h4 class="text-sm font-medium text-foreground">Role assignments</h4>
                @forelse ($this->reviewAssignments as $assignment)
                    <article wire:key="assignment-{{ $assignment->id }}" class="rounded-md border border-border p-4">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p class="text-sm font-semibold text-foreground">{{ str($assignment->role)->headline() }}</p>
                                <p class="mt-1 text-xs text-muted">
                                    From {{ $assignment->effective_from?->toDateString() }} to {{ $assignment->effective_until?->toDateString() ?? 'Open-ended' }}
                                </p>
                            </div>
                            @php $status = $this->assignmentStatus($assignment); @endphp
                            <x-ui.badge :variant="$status === 'Active' ? 'success' : ($status === 'Scheduled' ? 'info' : ($status === 'Expired' ? 'warning' : 'danger'))">{{ $status }}</x-ui.badge>
                        </div>
                        <div class="mt-2 flex flex-wrap gap-1.5">
                            <span class="w-full text-xs font-medium text-muted">Approval permissions</span>
                            @forelse (($this->reviewRolePermissions[$assignment->role] ?? []) as $assignmentAction)
                                <x-ui.badge variant="info">{{ $assignmentAction }}</x-ui.badge>
                            @empty
                                <span class="text-xs text-muted">No approval permissions</span>
                            @endforelse
                        </div>
                    </article>
                @empty
<x-ui.empty-state title="No role assignments" description="This user has no role assignments." icon="governance" />
                @endforelse
            </div>

            <div class="mt-5 border-t border-border pt-4">
                <h4 class="text-sm font-medium text-foreground">Currently holds</h4>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    @forelse ($this->currentApproveActions as $currentAction)
                        <x-ui.badge variant="success">{{ $currentAction }}</x-ui.badge>
                    @empty
                        <span class="text-sm text-muted">No current approval permissions.</span>
                    @endforelse
                </div>
            </div>
        @endif

        <div class="mt-6 border-t border-border pt-5">
            <h4 class="text-sm font-medium text-foreground">Approval check</h4>
            <p class="mt-1 text-sm text-muted">Verify whether the selected user may approve a work item. Checks are dry-run and do not write audit events.</p>
            <x-ui.validation-summary title="Approval check requires selection" />
            <div class="mt-4 grid gap-4 md:grid-cols-2">
                <x-ui.select id="check-work" label="Approval work" wire:model="workId" required>
                    <option value="">Select a work item…</option>
                    @foreach ($this->works as $work)
                        <option value="{{ $work->id }}">#{{ $work->id }} · {{ str($work->work_type)->headline() }} · {{ $work->owner?->name }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.select id="check-action" label="Action" wire:model="action" required>
                    @foreach ($this->availableActions as $availableAction)
                        <option value="{{ $availableAction }}">{{ str($availableAction)->after(':')->title() }}</option>
                    @endforeach
                </x-ui.select>
            </div>
            <div class="mt-4 flex flex-wrap items-center gap-3">
                <x-ui.button type="button" wire:click="runCheck">Run check</x-ui.button>
                @if ($verdict)
                    @if ($verdict['decision'] === 'allowed')
                        <x-ui.badge variant="success">Allowed</x-ui.badge>
                        <span class="text-sm text-muted">{{ $verdict['reason'] === 'self_approval_local' ? $this->reasonLabel($verdict['reason']) : 'The user is authorized for this action on this work item.' }}</span>
                    @else
                        <x-ui.badge variant="danger">Blocked</x-ui.badge>
                        <span class="text-sm text-muted">Reason: {{ $this->reasonLabel($verdict['reason'] ?? null) }}</span>
                    @endif
                @endif
            </div>
            @error('*')<p class="mt-3 text-sm text-danger">{{ $message }}</p>@enderror
        </div>
    </x-ui.panel>

    <x-ui.panel title="Audit ledger" description="Authorization events are immutable; this ledger reconstructs role and approval history.">
        <x-data.table>
            <table class="min-w-full divide-y divide-border text-left">
                <thead class="bg-surface-muted">
                    <tr>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Time</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Event</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actor</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Target</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Role</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Action</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Decision</th>
                        <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Reason</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($this->events as $event)
                        <tr wire:key="event-{{ $event->id }}">
                            <td class="px-5 py-4 text-sm text-muted">{{ $event->created_at->toDayDateTimeString() }}</td>
                            <td class="px-5 py-4 text-sm text-foreground">{{ str($event->event_type)->replace('_', ' ')->headline() }}</td>
                            <td class="px-5 py-4 text-sm text-foreground">{{ $event->actor?->name ?? '—' }}</td>
                            <td class="px-5 py-4 text-sm text-foreground">{{ $event->target?->name ?? '—' }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $event->role ? str($event->role)->headline() : '—' }}</td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $event->action ?? '—' }}</td>
                            <td class="px-5 py-4">
                                @if ($event->decision)
                                    <x-ui.badge :variant="$event->decision === 'allowed' ? 'success' : 'danger'">{{ $event->decision }}</x-ui.badge>
                                @else
                                    <span class="text-sm text-muted">—</span>
                                @endif
                            </td>
                            <td class="px-5 py-4 text-sm text-muted">{{ $this->eventReasonLabel($event) }}</td>
                        </tr>
                    @empty
<x-data.empty-row :colspan="8" title="No authorization events recorded yet" description="Role and approval decisions will appear here as immutable audit events." icon="governance" />
                    @endforelse
                </tbody>
            </table>
        </x-data.table>
    </x-ui.panel>
</div>

<?php

namespace App\Services;

use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class RoleService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function assign(User $administrator, array $attributes): RoleAssignment
    {
        $target = User::findOrFail($attributes['target_user_id']);
        abort_unless($target->country_code === config('health_financing.instance.country_code'), 422);
        $this->ensureNoOverlappingAssignment(
            (int) $attributes['target_user_id'],
            (string) $attributes['role'],
            (string) $attributes['effective_from'],
            $attributes['effective_until'] ?? null,
        );

        $assignment = RoleAssignment::create([
            'user_id' => $attributes['target_user_id'],
            'assigned_by_user_id' => $administrator->id,
            'country_code' => config('health_financing.instance.country_code'),
            'role' => $attributes['role'],
            'actions' => null,
            'effective_from' => $attributes['effective_from'],
            'effective_until' => $attributes['effective_until'],
            'reason' => $attributes['reason'],
        ]);

        $effectiveFrom = CarbonImmutable::parse((string) $assignment->getAttribute('effective_from'));
        $effectiveUntil = $assignment->getAttribute('effective_until');

        if (! $effectiveFrom->isFuture() && ($effectiveUntil === null || CarbonImmutable::parse((string) $effectiveUntil)->isFuture())) {
            $target->assignRole($assignment->role);
        }

        $this->recordRoleEvent($assignment, $administrator, 'role_assigned', $assignment->reason);

        return $assignment;
    }

    public function delegate(User $administrator, RoleAssignment $assignment, User $target, string $reason): RoleAssignment
    {
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);
        abort_unless($target->country_code === config('health_financing.instance.country_code'), 422);
        $effectiveFrom = $assignment->getAttribute('effective_from');
        $effectiveUntil = $assignment->getAttribute('effective_until');

        abort_if(
            $assignment->getAttribute('revoked_at') !== null
                || CarbonImmutable::parse((string) $effectiveFrom)->isFuture()
                || ($effectiveUntil !== null && CarbonImmutable::parse((string) $effectiveUntil)->isPast()),
            422,
            'Only active role assignments can be delegated.',
        );
        $this->ensureNoOverlappingAssignment(
            $target->id,
            $assignment->role,
            (string) now(),
            $effectiveUntil,
        );

        $delegatedAssignment = RoleAssignment::create([
            'user_id' => $target->id,
            'assigned_by_user_id' => $administrator->id,
            'delegated_from_id' => $assignment->id,
            'country_code' => $assignment->country_code,
            'role' => $assignment->role,
            'actions' => null,
            'effective_from' => now(),
            'effective_until' => $assignment->effective_until,
            'reason' => $reason,
        ]);

        $target->assignRole($delegatedAssignment->role);

        $this->recordRoleEvent($delegatedAssignment, $administrator, 'role_delegated', $reason, $target->id);

        return $delegatedAssignment;
    }

    private function ensureNoOverlappingAssignment(int $userId, string $role, string $effectiveFrom, mixed $effectiveUntil): void
    {
        $from = CarbonImmutable::parse($effectiveFrom);
        $until = $effectiveUntil === null ? null : CarbonImmutable::parse((string) $effectiveUntil);

        $query = RoleAssignment::query()
            ->where('user_id', $userId)
            ->where('role', $role)
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereNull('revoked_at')
            ->where(function ($query) use ($from): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', $from);
            });

        if ($until !== null) {
            $query->where('effective_from', '<=', $until);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'role' => 'This user already has an overlapping assignment for this role.',
            ]);
        }
    }

    public function expire(User $administrator, RoleAssignment $assignment): RoleAssignment
    {
        $assignment->update(['effective_until' => now()]);
        $this->syncSpatieRole($assignment);
        $this->expireDelegatedAssignments($administrator, $assignment);
        $this->recordRoleEvent($assignment, $administrator, 'role_expired', 'Role assignment expired by administrator.');

        return $assignment->refresh();
    }

    public function revoke(User $administrator, RoleAssignment $assignment, string $reason): RoleAssignment
    {
        $assignment->update(['revoked_at' => now()]);
        $this->syncSpatieRole($assignment);
        $this->revokeDelegatedAssignments($administrator, $assignment, $reason);
        $this->recordRoleEvent($assignment, $administrator, 'role_revoked', $reason);

        return $assignment->refresh();
    }

    private function recordRoleEvent(
        RoleAssignment $assignment,
        User $administrator,
        string $eventType,
        string $reason,
        ?int $targetUserId = null,
    ): void {
        AuthorizationEvent::create([
            'event_type' => $eventType,
            'actor_user_id' => $administrator->id,
            'target_user_id' => $targetUserId ?? $assignment->user_id,
            'role_assignment_id' => $assignment->id,
            'country_code' => $assignment->country_code,
            'role' => $assignment->role,
            'actions' => $assignment->actions,
            'effective_from' => $assignment->effective_from,
            'effective_until' => $assignment->effective_until,
            'reason' => $reason,
        ]);
    }

    private function syncSpatieRole(RoleAssignment $assignment): void
    {
        $user = User::findOrFail($assignment->user_id);
        $hasActiveAssignment = RoleAssignment::query()
            ->where('user_id', $assignment->user_id)
            ->where('role', $assignment->role)
            ->where('country_code', $assignment->country_code)
            ->whereNull('revoked_at')
            ->where('effective_from', '<=', now())
            ->where(function ($query) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', now());
            })
            ->exists();

        if ($hasActiveAssignment) {
            $user->assignRole($assignment->role);
        } else {
            $user->removeRole($assignment->role);
        }
    }

    private function expireDelegatedAssignments(User $administrator, RoleAssignment $assignment): void
    {
        RoleAssignment::query()
            ->where('delegated_from_id', $assignment->id)
            ->whereNull('revoked_at')
            ->where(function ($query) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', now());
            })
            ->get()
            ->each(function (RoleAssignment $delegatedAssignment) use ($administrator): void {
                $delegatedAssignment->update(['effective_until' => now()]);
                $this->syncSpatieRole($delegatedAssignment);
                $this->recordRoleEvent($delegatedAssignment, $administrator, 'role_expired', 'Parent role assignment expired.');
            });
    }

    private function revokeDelegatedAssignments(User $administrator, RoleAssignment $assignment, string $reason): void
    {
        RoleAssignment::query()
            ->where('delegated_from_id', $assignment->id)
            ->whereNull('revoked_at')
            ->get()
            ->each(function (RoleAssignment $delegatedAssignment) use ($administrator, $reason): void {
                $delegatedAssignment->update(['revoked_at' => now()]);
                $this->syncSpatieRole($delegatedAssignment);
                $this->recordRoleEvent($delegatedAssignment, $administrator, 'role_revoked', $reason);
            });
    }
}

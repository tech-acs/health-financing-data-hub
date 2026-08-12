<?php

namespace App\Services;

use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;

class RoleService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function assign(User $administrator, array $attributes): RoleAssignment
    {
        $assignment = RoleAssignment::create([
            'user_id' => $attributes['target_user_id'],
            'assigned_by_user_id' => $administrator->id,
            'country_code' => config('health_financing.instance.country_code'),
            'role' => $attributes['role'],
            'actions' => $attributes['actions'],
            'effective_from' => $attributes['effective_from'],
            'effective_until' => $attributes['effective_until'],
            'reason' => $attributes['reason'],
            'release_context' => $attributes['release_context'] ?? null,
        ]);

        $this->recordRoleEvent($assignment, $administrator, 'role_assigned', $assignment->reason, $assignment->release_context);

        return $assignment;
    }

    public function delegate(User $administrator, RoleAssignment $assignment, User $target, string $reason, ?string $releaseContext): RoleAssignment
    {
        $effectiveFrom = $assignment->getAttribute('effective_from');
        $effectiveUntil = $assignment->getAttribute('effective_until');

        abort_if(
            $assignment->getAttribute('revoked_at') !== null
                || CarbonImmutable::parse((string) $effectiveFrom)->isFuture()
                || ($effectiveUntil !== null && CarbonImmutable::parse((string) $effectiveUntil)->isPast()),
            422,
            'Only active role assignments can be delegated.',
        );

        $delegatedAssignment = RoleAssignment::create([
            'user_id' => $target->id,
            'assigned_by_user_id' => $administrator->id,
            'delegated_from_id' => $assignment->id,
            'country_code' => $assignment->country_code,
            'role' => $assignment->role,
            'actions' => $assignment->actions,
            'effective_from' => now(),
            'effective_until' => $assignment->effective_until,
            'reason' => $reason,
            'release_context' => $releaseContext,
        ]);

        $this->recordRoleEvent($delegatedAssignment, $administrator, 'role_delegated', $reason, $releaseContext, $target->id);

        return $delegatedAssignment;
    }

    public function expire(User $administrator, RoleAssignment $assignment): RoleAssignment
    {
        $assignment->update(['effective_until' => now()]);
        $this->recordRoleEvent($assignment, $administrator, 'role_expired', 'Role assignment expired by administrator.', $assignment->release_context);

        return $assignment->refresh();
    }

    public function revoke(User $administrator, RoleAssignment $assignment, string $reason, ?string $releaseContext): RoleAssignment
    {
        $assignment->update(['revoked_at' => now()]);
        $this->recordRoleEvent($assignment, $administrator, 'role_revoked', $reason, $releaseContext);

        return $assignment->refresh();
    }

    private function recordRoleEvent(
        RoleAssignment $assignment,
        User $administrator,
        string $eventType,
        string $reason,
        ?string $releaseContext,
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
            'release_context' => $releaseContext,
        ]);
    }
}

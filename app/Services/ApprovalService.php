<?php

namespace App\Services;

use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

class ApprovalService
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array{decision: string}
     */
    public function check(User $approver, array $attributes): array
    {
        $work = ApprovalWork::query()
            ->whereKey($attributes['work_id'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->firstOrFail();
        $subjectOwnerId = $work->owner_id;
        $action = $attributes['action'];

        if ($work->owner?->getAttribute('country_code') !== config('health_financing.instance.country_code')) {
            $this->record($approver, $work, $attributes, 'approval_blocked', 'country_owner_mismatch');

            throw new AuthorizationException('Approval work is outside the Ethiopia scope.');
        }

        if (! str_ends_with($action, ':'.$work->work_type)) {
            $this->record($approver, $work, $attributes, 'approval_blocked', 'action_work_mismatch');

            throw new AuthorizationException('The approval action does not match the work type.');
        }

        if ($approver->id === $subjectOwnerId) {
            $this->record($approver, $work, $attributes, 'approval_blocked', 'self_approval');

            throw new AuthorizationException('Self-approval is not permitted.');
        }

        $assignment = RoleAssignment::query()
            ->where('user_id', $approver->id)
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('role', 'approver')
            ->whereNull('revoked_at')
            ->where('effective_from', '<=', now())
            ->where(function ($query) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', now());
            })
            ->get()
            ->first(function (RoleAssignment $candidate) use ($action): bool {
                $actions = $candidate->getAttribute('actions');

                return is_array($actions) && in_array($action, $actions, true);
            });

        if ($assignment === null) {
            $this->record($approver, $work, $attributes, 'approval_blocked', 'role_not_authorized');

            throw new AuthorizationException('The approver role is not authorized for this action.');
        }

        if (! $approver->hasRole($assignment->role)) {
            $approver->assignRole($assignment->role);
        }

        if (! $approver->hasPermissionTo($action)) {
            $this->record($approver, $work, $attributes, 'approval_blocked', 'role_not_authorized');

            throw new AuthorizationException('The approver role is not authorized for this action.');
        }

        $this->record($approver, $work, $attributes, 'approval_allowed', null, $assignment);

        return ['decision' => 'allowed'];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function record(
        User $approver,
        ApprovalWork $work,
        array $attributes,
        string $eventType,
        ?string $reason,
        ?RoleAssignment $assignment = null,
    ): void {
        AuthorizationEvent::create([
            'event_type' => $eventType,
            'actor_user_id' => $approver->id,
            'target_user_id' => $work->owner_id,
            'role_assignment_id' => $assignment?->id,
            'approval_work_id' => $work->id,
            'country_code' => config('health_financing.instance.country_code'),
            'role' => 'approver',
            'actions' => $assignment?->actions,
            'effective_from' => $assignment?->effective_from,
            'effective_until' => $assignment?->effective_until,
            'reason' => $reason,
            'work_type' => $work->work_type,
            'action' => $attributes['action'],
            'subject_owner_id' => $work->owner_id,
            'decision' => $eventType === 'approval_allowed' ? 'allowed' : 'blocked',
            'release_context' => $work->release_context,
        ]);
    }
}

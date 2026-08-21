<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class ApprovalService
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array{decision: string}
     */
    public function check(User $approver, array $attributes): array
    {
        $result = $this->evaluate($approver, $attributes);

        if ($result['decision'] === 'blocked') {
            $this->record($approver, $result['work'], $attributes, 'approval_blocked', $result['reason']);

            throw new AuthorizationException($result['message']);
        }

        $this->record($approver, $result['work'], $attributes, 'approval_allowed', $result['reason'], $result['assignment']);

        return ['decision' => 'allowed'];
    }

    /**
     * Evaluate the approval gate without recording an audit event.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{decision: 'allowed'|'blocked', reason?: string|null}
     */
    public function verify(User $approver, array $attributes): array
    {
        $result = $this->evaluate($approver, $attributes);

        return [
            'decision' => $result['decision'],
            'reason' => $result['reason'],
        ];
    }

    public function complete(ApprovalWork $work, User $decider, ApprovalWorkStatus $status, ?string $reason = null): ApprovalWork
    {
        if ($work->getRawOriginal('status') !== ApprovalWorkStatus::Pending->value) {
            throw ValidationException::withMessages(['approval' => 'Only pending approval work can be completed.']);
        }

        if ($work->country_code !== config('health_financing.instance.country_code') || $decider->country_code !== $work->country_code) {
            throw new AuthorizationException('Approval work is outside the configured country scope.');
        }

        $work->update([
            'status' => $status,
            'decided_by_user_id' => $decider->id,
            'decided_at' => now(),
            'decision_reason' => $reason,
        ]);

        return $work->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{decision: 'allowed'|'blocked', reason?: string|null, message: string, work: ApprovalWork, assignment: ?RoleAssignment}
     */
    private function evaluate(User $approver, array $attributes): array
    {
        $work = ApprovalWork::query()
            ->whereKey($attributes['work_id'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->firstOrFail();
        $subjectOwnerId = $work->owner_id;
        $action = $attributes['action'];

        if ($work->owner?->getAttribute('country_code') !== config('health_financing.instance.country_code')) {
            return $this->blocked('country_owner_mismatch', 'Approval work is outside the Ethiopia scope.', $work);
        }

        if (! str_ends_with($action, ':'.$work->work_type)) {
            return $this->blocked('action_work_mismatch', 'The approval action does not match the work type.', $work);
        }

        $localSelfApproval = $approver->id === $subjectOwnerId && config('health_financing.governance.allow_self_approval') === true;

        if ($approver->id === $subjectOwnerId && ! $localSelfApproval) {
            return $this->blocked('self_approval', 'Self-approval is not permitted.', $work);
        }

        $assignment = $approver->activeApprovalAssignmentFor($action);

        if ($assignment === null) {
            return $this->blocked('role_not_authorized', 'The approver role is not authorized for this action.', $work);
        }

        return [
            'decision' => 'allowed',
            'reason' => $localSelfApproval ? 'self_approval_local' : null,
            'message' => 'Approval is permitted.',
            'work' => $work,
            'assignment' => $assignment,
        ];
    }

    /**
     * @return array{decision: 'blocked', reason: string, message: string, work: ApprovalWork, assignment: null}
     */
    private function blocked(string $reason, string $message, ApprovalWork $work): array
    {
        return [
            'decision' => 'blocked',
            'reason' => $reason,
            'message' => $message,
            'work' => $work,
            'assignment' => null,
        ];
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
            'role' => $assignment?->role,
            'actions' => $assignment?->actions,
            'effective_from' => $assignment?->effective_from,
            'effective_until' => $assignment?->effective_until,
            'reason' => $reason,
            'work_type' => $work->work_type,
            'action' => $attributes['action'],
            'subject_owner_id' => $work->owner_id,
            'decision' => $eventType === 'approval_allowed' ? 'allowed' : 'blocked',
        ]);
    }
}

<?php

namespace App\Policies;

use App\Models\SourceDecision;
use App\Models\User;

class SourceDecisionPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->canView($user);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, SourceDecision $sourceDecision): bool
    {
        return $this->canView($user) && $sourceDecision->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->canReview($user);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, SourceDecision $sourceDecision): bool
    {
        return $this->canReview($user)
            && $sourceDecision->country_code === config('health_financing.instance.country_code')
            && ($sourceDecision->created_by_user_id === $user->id || $user->activeApprovalAssignmentFor('approve:source') !== null);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, SourceDecision $sourceDecision): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, SourceDecision $sourceDecision): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, SourceDecision $sourceDecision): bool
    {
        return false;
    }

    private function canReview(User $user): bool
    {
        return $this->canView($user)
            && (
                ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review source decisions'))
                || $user->activeApprovalAssignmentFor('approve:source') !== null
            );
    }

    private function canView(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && ($user->hasPermissionTo('view source decisions')
                || ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review source decisions'))
                || $user->activeApprovalAssignmentFor('approve:source') !== null);
    }
}

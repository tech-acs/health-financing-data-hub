<?php

namespace App\Policies;

use App\Models\SourceMappingRule;
use App\Models\User;

class SourceMappingRulePolicy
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
    public function view(User $user, SourceMappingRule $sourceMappingRule): bool
    {
        return $this->canView($user) && $sourceMappingRule->country_code === config('health_financing.instance.country_code');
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
    public function update(User $user, SourceMappingRule $sourceMappingRule): bool
    {
        return $this->canReview($user)
            && $sourceMappingRule->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, SourceMappingRule $sourceMappingRule): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, SourceMappingRule $sourceMappingRule): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, SourceMappingRule $sourceMappingRule): bool
    {
        return false;
    }

    private function canReview(User $user): bool
    {
        return $this->canView($user)
            && (
                ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review cross-walks'))
                || $user->activeApprovalAssignmentFor('approve:mapping') !== null
            );
    }

    private function canView(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && ($user->hasPermissionTo('view crosswalks')
                || ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review cross-walks'))
                || $user->activeApprovalAssignmentFor('approve:mapping') !== null);
    }
}

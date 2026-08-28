<?php

namespace App\Policies;

use App\Models\DisclosureClearance;
use App\Models\User;

class DisclosureClearancePolicy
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
    public function view(User $user, DisclosureClearance $disclosureClearance): bool
    {
        return $this->canView($user) && $disclosureClearance->country_code === config('health_financing.instance.country_code');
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
    public function update(User $user, DisclosureClearance $disclosureClearance): bool
    {
        return $this->canReview($user) && $disclosureClearance->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, DisclosureClearance $disclosureClearance): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, DisclosureClearance $disclosureClearance): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, DisclosureClearance $disclosureClearance): bool
    {
        return false;
    }

    private function canReview(User $user): bool
    {
        return $this->canView($user)
            && (
                ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review disclosure clearances'))
                || $user->activeApprovalAssignmentFor('approve:disclosure') !== null
            );
    }

    private function canView(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && ($user->hasPermissionTo('view disclosure clearances')
                || ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review disclosure clearances'))
                || $user->activeApprovalAssignmentFor('approve:disclosure') !== null);
    }
}

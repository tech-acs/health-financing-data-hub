<?php

namespace App\Policies;

use App\Models\StatisticalReleasePackage;
use App\Models\User;

class StatisticalReleasePackagePolicy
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
    public function view(User $user, StatisticalReleasePackage $statisticalReleasePackage): bool
    {
        return $this->canView($user) && $statisticalReleasePackage->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, StatisticalReleasePackage $statisticalReleasePackage): bool
    {
        return $this->canManage($user)
            && $statisticalReleasePackage->country_code === config('health_financing.instance.country_code')
            && ($statisticalReleasePackage->created_by_user_id === $user->id || $user->activeApprovalAssignmentFor('approve:package') !== null);
    }

    public function supersede(User $user, StatisticalReleasePackage $statisticalReleasePackage): bool
    {
        return $this->canManage($user) && $statisticalReleasePackage->country_code === config('health_financing.instance.country_code');
    }

    public function withdraw(User $user, StatisticalReleasePackage $statisticalReleasePackage): bool
    {
        return $this->canManage($user) && $statisticalReleasePackage->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, StatisticalReleasePackage $statisticalReleasePackage): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, StatisticalReleasePackage $statisticalReleasePackage): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, StatisticalReleasePackage $statisticalReleasePackage): bool
    {
        return false;
    }

    private function canManage(User $user): bool
    {
        return $this->canView($user)
            && (
                ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review release packages'))
                || $user->activeApprovalAssignmentFor('approve:package') !== null
            );
    }

    private function canView(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && ($user->hasPermissionTo('view release packages')
                || ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review release packages'))
                || $user->activeApprovalAssignmentFor('approve:package') !== null);
    }
}

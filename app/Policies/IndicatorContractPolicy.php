<?php

namespace App\Policies;

use App\Models\IndicatorContract;
use App\Models\User;

class IndicatorContractPolicy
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
    public function view(User $user, IndicatorContract $indicatorContract): bool
    {
        return $this->canView($user) && $indicatorContract->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function registerReferenceInput(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && $user->hasPermissionTo('register reference inputs');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, IndicatorContract $indicatorContract): bool
    {
        return $this->canManage($user)
            && $indicatorContract->country_code === config('health_financing.instance.country_code')
            && ($indicatorContract->created_by_user_id === $user->id || $user->activeApprovalAssignmentFor('approve:indicator') !== null);
    }

    public function calculate(User $user, IndicatorContract $indicatorContract): bool
    {
        return $this->canManage($user)
            && $indicatorContract->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, IndicatorContract $indicatorContract): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, IndicatorContract $indicatorContract): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, IndicatorContract $indicatorContract): bool
    {
        return false;
    }

    private function canManage(User $user): bool
    {
        return $this->canView($user)
            && (
                ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review indicator contracts'))
                || $user->activeApprovalAssignmentFor('approve:indicator') !== null
                || $user->activeApprovalAssignmentFor('approve:reference') !== null
            );
    }

    private function canView(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && ($user->hasPermissionTo('view indicators')
                || ($user->hasRole('instance-administrator') && $user->hasPermissionTo('review indicator contracts'))
                || $user->activeApprovalAssignmentFor('approve:indicator') !== null
                || $user->activeApprovalAssignmentFor('approve:reference') !== null);
    }
}

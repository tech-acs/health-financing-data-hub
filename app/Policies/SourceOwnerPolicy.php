<?php

namespace App\Policies;

use App\Models\SourceOwner;
use App\Models\User;

class SourceOwnerPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, SourceOwner $sourceOwner): bool
    {
        return $this->canManage($user) && $sourceOwner->country_code === config('health_financing.instance.country_code');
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
    public function update(User $user, SourceOwner $sourceOwner): bool
    {
        return $this->canManage($user) && $sourceOwner->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, SourceOwner $sourceOwner): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, SourceOwner $sourceOwner): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, SourceOwner $sourceOwner): bool
    {
        return false;
    }

    private function canManage(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && $user->hasRole('instance-administrator')
            && $user->hasPermissionTo('manage data providers');
    }
}

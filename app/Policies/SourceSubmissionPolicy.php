<?php

namespace App\Policies;

use App\Models\SourceSubmission;
use App\Models\User;

class SourceSubmissionPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, SourceSubmission $sourceSubmission): bool
    {
        return $this->canViewAll($user) || ($sourceSubmission->country_code === $user->country_code && $sourceSubmission->submitted_by_user_id === $user->id);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, SourceSubmission $sourceSubmission): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, SourceSubmission $sourceSubmission): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, SourceSubmission $sourceSubmission): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, SourceSubmission $sourceSubmission): bool
    {
        return false;
    }

    private function canViewAll(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && $user->hasRole('instance-administrator')
            && $user->hasPermissionTo('manage source grants');
    }
}

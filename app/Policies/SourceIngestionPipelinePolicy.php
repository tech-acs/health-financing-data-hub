<?php

namespace App\Policies;

use App\Models\SourceIngestionPipeline;
use App\Models\User;

class SourceIngestionPipelinePolicy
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
    public function view(User $user, SourceIngestionPipeline $sourceIngestionPipeline): bool
    {
        return $this->canManage($user) && $sourceIngestionPipeline->country_code === config('health_financing.instance.country_code');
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
    public function update(User $user, SourceIngestionPipeline $sourceIngestionPipeline): bool
    {
        return $this->canManage($user) && $sourceIngestionPipeline->country_code === config('health_financing.instance.country_code');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, SourceIngestionPipeline $sourceIngestionPipeline): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, SourceIngestionPipeline $sourceIngestionPipeline): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, SourceIngestionPipeline $sourceIngestionPipeline): bool
    {
        return false;
    }

    private function canManage(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && $user->hasRole('instance-administrator')
            && $user->hasPermissionTo('manage ingestion pipelines');
    }
}

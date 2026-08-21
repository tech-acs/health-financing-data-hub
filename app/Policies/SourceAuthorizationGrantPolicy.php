<?php

namespace App\Policies;

use App\Models\DataSource;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceOwner;
use App\Models\User;

class SourceAuthorizationGrantPolicy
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
    public function view(User $user, SourceAuthorizationGrant $sourceAuthorizationGrant): bool
    {
        return $this->canManage($user) && $this->isEthiopiaGrant($sourceAuthorizationGrant);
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
    public function update(User $user, SourceAuthorizationGrant $sourceAuthorizationGrant): bool
    {
        return $this->canManage($user) && $this->isEthiopiaGrant($sourceAuthorizationGrant);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, SourceAuthorizationGrant $sourceAuthorizationGrant): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, SourceAuthorizationGrant $sourceAuthorizationGrant): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, SourceAuthorizationGrant $sourceAuthorizationGrant): bool
    {
        return false;
    }

    private function canManage(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && $user->hasRole('instance-administrator')
            && $user->hasPermissionTo('manage source grants');
    }

    private function isEthiopiaGrant(SourceAuthorizationGrant $grant): bool
    {
        $providerId = DataSource::query()->whereKey($grant->getAttribute('data_source_id'))->value('source_owner_id')
            ?? $grant->getAttribute('source_owner_id');
        $providerCountry = SourceOwner::query()->whereKey($providerId)->value('country_code');

        return $grant->country_code === config('health_financing.instance.country_code')
            && $providerCountry === config('health_financing.instance.country_code');
    }
}

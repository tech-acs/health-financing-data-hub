<?php

namespace App\Policies;

use App\Models\DomainConcept;
use App\Models\User;

class DomainConceptPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, DomainConcept $concept): bool
    {
        return $this->canManage($user) && $concept->country_code === config('health_financing.instance.country_code');
    }

    private function canManage(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && $user->hasRole('instance-administrator')
            && $user->hasPermissionTo('manage domain concepts');
    }
}

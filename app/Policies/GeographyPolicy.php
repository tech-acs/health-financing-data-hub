<?php

namespace App\Policies;

use App\Models\Geography;
use App\Models\User;

class GeographyPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, Geography $geography): bool
    {
        return $this->canManage($user) && $geography->country_code === config('health_financing.instance.country_code');
    }

    private function canManage(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && $user->hasRole('administrator')
            && $user->hasPermissionTo('manage:geographies');
    }
}

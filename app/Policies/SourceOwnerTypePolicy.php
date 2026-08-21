<?php

namespace App\Policies;

use App\Models\SourceOwnerType;
use App\Models\User;

class SourceOwnerTypePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function view(User $user, SourceOwnerType $sourceOwnerType): bool
    {
        return $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, SourceOwnerType $sourceOwnerType): bool
    {
        return $this->canManage($user);
    }

    public function delete(User $user, SourceOwnerType $sourceOwnerType): bool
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

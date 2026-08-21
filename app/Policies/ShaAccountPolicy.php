<?php

namespace App\Policies;

use App\Models\ShaAccount;
use App\Models\User;

class ShaAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canReview($user);
    }

    public function create(User $user): bool
    {
        return $this->canReview($user);
    }

    public function update(User $user, ShaAccount $account): bool
    {
        return $this->canReview($user) && $account->country_code === config('health_financing.instance.country_code');
    }

    private function canReview(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code')
            && (($user->hasRole('instance-administrator') && $user->hasPermissionTo('review source decisions'))
                || $user->activeApprovalAssignmentFor('approve:review') !== null);
    }
}

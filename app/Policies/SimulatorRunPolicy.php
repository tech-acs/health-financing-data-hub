<?php

namespace App\Policies;

use App\Enums\SimulatorRunStatus;
use App\Models\SimulatorRun;
use App\Models\User;

class SimulatorRunPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->inScope($user) && ($this->isAdministrator($user) || $user->hasPermissionTo('view simulator'));
    }

    public function view(User $user, SimulatorRun $run): bool
    {
        return $this->viewAny($user)
            && $run->country_code === config('health_financing.instance.country_code')
            && ($this->isAdministrator($user) || $run->submitted_by_user_id === $user->id);
    }

    public function create(User $user): bool
    {
        return $this->inScope($user) && ($this->isAdministrator($user) || $user->hasPermissionTo('create simulator runs'));
    }

    public function viewResults(User $user): bool
    {
        return $this->inScope($user) && ($this->isAdministrator($user) || $user->hasPermissionTo('view modeled results'));
    }

    public function cancel(User $user, SimulatorRun $run): bool
    {
        return $this->inScope($user)
            && ($this->isAdministrator($user) || $user->hasPermissionTo('cancel simulator runs'))
            && $run->country_code === config('health_financing.instance.country_code')
            && in_array($run->getRawOriginal('status'), [SimulatorRunStatus::Queued->value, SimulatorRunStatus::Running->value], true)
            && ($this->isAdministrator($user) || $run->submitted_by_user_id === $user->id);
    }

    public function delete(User $user, SimulatorRun $run): bool
    {
        return false;
    }

    public function restore(User $user, SimulatorRun $run): bool
    {
        return false;
    }

    public function forceDelete(User $user, SimulatorRun $run): bool
    {
        return false;
    }

    private function inScope(User $user): bool
    {
        return $user->country_code === config('health_financing.instance.country_code');
    }

    private function isAdministrator(User $user): bool
    {
        return $user->hasRole('instance-administrator');
    }
}

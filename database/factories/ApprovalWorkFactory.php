<?php

namespace Database\Factories;

use App\Models\ApprovalWork;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApprovalWork>
 */
class ApprovalWorkFactory extends Factory
{
    protected $model = ApprovalWork::class;

    public function definition(): array
    {
        return [
            'work_type' => 'package',
            'owner_id' => User::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'action' => 'approve:package',
            'status' => 'PENDING',
            'submitted_by_user_id' => null,
        ];
    }
}

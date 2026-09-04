<?php

namespace Database\Factories;

use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RoleAssignment>
 */
class RoleAssignmentFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterCreating(function (RoleAssignment $assignment): void {
            $assignment->user->assignRole($assignment->role);
        });
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $user = User::factory();

        return [
            'user_id' => $user,
            'assigned_by_user_id' => User::factory()->administrator(),
            'delegated_from_id' => null,
            'country_code' => config('health_financing.instance.country_code'),
            'role' => 'approver',
            'actions' => ['approve:package'],
            'effective_from' => now()->subDay(),
            'effective_until' => now()->addMonth(),
            'revoked_at' => null,
            'reason' => 'Test role assignment',
        ];
    }
}

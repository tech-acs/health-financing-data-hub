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
            'assigned_by_user_id' => User::factory()->instanceAdministrator(),
            'delegated_from_id' => null,
            'country_code' => config('health_financing.instance.country_code'),
            'role' => 'approver',
            'actions' => config('health_financing.roles.approver.actions'),
            'effective_from' => now()->subDay(),
            'effective_until' => now()->addMonth(),
            'revoked_at' => null,
            'reason' => 'Test role assignment',
            'release_context' => '2026.2',
        ];
    }
}

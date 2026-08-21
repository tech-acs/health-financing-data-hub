<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DevelopmentUserSeeder extends Seeder
{
    /**
     * Seed the local development administrator.
     */
    public function run(): void
    {
        if (! app()->environment('local')) {
            return;
        }

        $user = User::factory()->create([
            'name' => 'Test User',
            'email' => 'admin@example.com',
        ]);

        $user->assignRole('instance-administrator');
    }
}

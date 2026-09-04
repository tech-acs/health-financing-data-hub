<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DemoAdministratorSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $administrator = User::query()->firstOrCreate(
            ['email' => 'admin@example.com'],
            [
                'name' => 'Demo Administrator',
                'password' => 'password',
                'email_verified_at' => now(),
                'country_code' => config('health_financing.instance.country_code'),
            ],
        );

        $administrator->assignRole('administrator');
    }
}

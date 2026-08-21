<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentUserSeeder;

test('normal database seeding does not create the development administrator', function () {
    expect(User::query()->where('email', 'admin@example.com')->exists())->toBeFalse();

    $this->seed(DatabaseSeeder::class);
    $this->seed(DevelopmentUserSeeder::class);

    expect(User::query()->where('email', 'admin@example.com')->exists())->toBeFalse();
});

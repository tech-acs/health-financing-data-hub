<?php

use App\Enums\ReferenceInputStatus;
use App\Models\ReferenceInput;
use App\Models\User;
use Database\Seeders\ReferenceInputSeeder;

test('reference data seeder creates approved country-scoped inputs idempotently', function () {
    $administrator = User::factory()->create();

    app(ReferenceInputSeeder::class)->run($administrator);
    app(ReferenceInputSeeder::class)->run($administrator);

    expect(ReferenceInput::query()->count())->toBe(3)
        ->and(ReferenceInput::query()->where('status', ReferenceInputStatus::Approved)->count())->toBe(3)
        ->and(ReferenceInput::query()->where('country_code', 'ETH')->pluck('series_key')->all())
        ->toEqualCanonicalizing(['GDP_CURRENT_ETB', 'GOVERNMENT_EXPENDITURE_ETB', 'POPULATION_PERSONS']);
});

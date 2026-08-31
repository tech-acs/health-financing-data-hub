<?php

use App\Models\DataSource;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Database\Seeders\SourceIngestionPipelineSeeder;

test('normal database seeding does not create the development administrator', function () {
    expect(User::query()->where('email', 'admin@example.com')->exists())->toBeFalse();

    $this->seed(DatabaseSeeder::class);
    $this->seed(DevelopmentUserSeeder::class);

    expect(User::query()->where('email', 'admin@example.com')->exists())->toBeFalse();
});

test('source seeders create the researched Ethiopian catalogue and active executable pipelines', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->seed(SourceIngestionPipelineSeeder::class);
    $this->seed(SourceIngestionPipelineSeeder::class);

    expect(DataSource::query()->pluck('code')->sort()->values()->all())
        ->toBe(['DHIS2', 'ESS', 'ETH_NHA', 'IBEX', 'IFMIS']);

    $pipelines = DataSource::query()->with('ingestionPipelines.steps')->get()->flatMap->ingestionPipelines;
    expect($pipelines)->toHaveCount(5)
        ->and($pipelines->every(fn ($pipeline): bool => $pipeline->status->value === 'ACTIVE'))->toBeTrue()
        ->and($pipelines->every(fn ($pipeline): bool => $pipeline->steps->sole()->adapter_key === 'file_parser'))->toBeTrue()
        ->and($pipelines->every(fn ($pipeline): bool => $pipeline->created_by_user_id === $administrator->id))->toBeTrue();
});

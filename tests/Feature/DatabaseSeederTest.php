<?php

use App\Enums\NationalReportArtifactStatus;
use App\Enums\PresentationModule;
use App\Models\DataSource;
use App\Models\NationalReportArtifact;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\SimulatorResult;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoPresentationSeeder;
use Database\Seeders\SourceIngestionPipelineSeeder;

test('normal database seeding does not create the development administrator', function () {
    expect(User::query()->where('email', 'admin@example.com')->exists())->toBeFalse();

    $this->seed(DatabaseSeeder::class);

    expect(User::query()->where('email', 'admin@example.com')->exists())->toBeFalse();
});

test('source seeders create the researched Ethiopian catalogue and active executable pipelines', function () {
    $administrator = User::factory()->administrator()->create();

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

test('local seed data makes every presentation module and simulator feature viewable', function () {
    $this->seed(DemoPresentationSeeder::class);
    $this->seed(DemoPresentationSeeder::class);

    $packageId = StatisticalReleasePackage::query()->where('version', 'demo-release-2024-v1')->value('id');

    expect(PresentationModuleFeature::query()->where('statistical_release_package_id', $packageId)->pluck('module')->map(fn (PresentationModule $module): string => $module->value)->sort()->values()->all())
        ->toBe(collect(PresentationModule::cases())->map(fn (PresentationModule $module): string => $module->value)->sort()->values()->all())
        ->and(PresentationIndicatorFeature::query()->exists())->toBeTrue()
        ->and(NationalReportArtifact::query()->where('status', NationalReportArtifactStatus::Draft)->exists())->toBeTrue()
        ->and(SimulatorResult::query()->exists())->toBeTrue()
        ->and(PresentationModuleFeature::query()->count())->toBe(4)
        ->and(User::query()->where('email', 'demo@example.com')->exists())->toBeTrue();
});

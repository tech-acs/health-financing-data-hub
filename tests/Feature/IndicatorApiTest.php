<?php

use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\PresentationModuleSetting;
use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;

function apiFeaturedIndicator(): array
{
    $package = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Approved,
        'is_current' => true,
        'version' => 'release-api-v1',
    ]);
    $indicator = DerivedIndicator::factory()->create([
        'code' => 'API_CHE_GDP',
        'period' => '2024',
        'geography' => 'national',
        'limitations' => ['limited coverage'],
        'lineage' => ['source' => 'governed-source'],
    ]);
    ReleasePackageItem::factory()->create([
        'statistical_release_package_id' => $package->id,
        'output_type' => 'derived_indicator',
        'derived_indicator_id' => $indicator->id,
        'sha_account_id' => null,
    ]);
    PresentationModuleFeature::factory()->create([
        'module' => PresentationModule::IndicatorExplorer,
        'statistical_release_package_id' => $package->id,
    ]);
    PresentationIndicatorFeature::factory()->create([
        'statistical_release_package_id' => $package->id,
        'derived_indicator_id' => $indicator->id,
    ]);

    return [$package, $indicator];
}

test('the indicator API returns governed paginated metadata', function () {
    [$package, $indicator] = apiFeaturedIndicator();

    $this->getJson('/api/v1/indicators?per_page=1')
        ->assertSuccessful()
        ->assertJsonPath('data.0.code', $indicator->code)
        ->assertJsonPath('data.0.data_type', $indicator->data_type)
        ->assertJsonPath('data.0.release.version', $package->version)
        ->assertJsonPath('data.0.lineage.source', 'governed-source')
        ->assertJsonPath('meta.releases.0.reference_period', $package->reference_period)
        ->assertJsonPath('meta.per_page', 1);
});

test('the indicator API applies explorer filters and supports CSV', function () {
    [, $indicator] = apiFeaturedIndicator();

    $this->getJson('/api/v1/indicators?domain=not-this-domain')
        ->assertSuccessful()
        ->assertJsonCount(0, 'data');

    $response = $this->get('/api/v1/indicators.csv?period=2024');

    $response
        ->assertSuccessful()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8')
        ->assertStreamed();

    expect($response->streamedContent())->toContain($indicator->code);
});

test('the indicator API validates pagination and query filters', function () {
    $this->getJson('/api/v1/indicators?per_page=101')->assertUnprocessable();
    $this->getJson('/api/v1/indicators?indicators=invalid')->assertUnprocessable();
});

test('the indicator API requires authentication when the explorer is private', function () {
    apiFeaturedIndicator();
    PresentationModuleSetting::query()->where('module', PresentationModule::IndicatorExplorer)->update([
        'access_level' => PresentationAccessLevel::Authenticated,
    ]);

    $this->getJson('/api/v1/indicators')->assertUnauthorized();
});

<?php

use App\Enums\PresentationModule;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\IndicatorExplorerService;
use App\Services\PresentationEvidenceService;

function featuredIndicator(): array
{
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'version' => 'release-v1']);
    $indicator = DerivedIndicator::factory()->create(['code' => 'CHE_GDP', 'period' => '2024', 'geography' => 'national']);
    $indicator->contract->update(['domain' => 'fiscal-space']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::IndicatorExplorer, 'statistical_release_package_id' => $package->id]);
    PresentationIndicatorFeature::factory()->create(['statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicator->id]);

    return [$package, $indicator];
}

test('the explorer returns only administrator-discoverable released indicators', function () {
    [$package, $indicator] = featuredIndicator();
    $result = app(IndicatorExplorerService::class)->query(null, ['indicators' => [$indicator->code]]);

    expect($result->available)->toBeTrue()
        ->and($result->rows)->toHaveCount(1)
        ->and($result->rows[0]['release'])->toBe($package->version)
        ->and($result->rows[0]['lineage'])->toBeArray();
});

test('the explorer reports unavailable evidence instead of implying zero', function () {
    $result = app(IndicatorExplorerService::class)->query(null);

    expect($result->available)->toBeFalse()
        ->and($result->reason)->toBe('No featured evidence is available for this module.');
});

test('the explorer supports filtered query exports', function () {
    [, $indicator] = featuredIndicator();
    $service = app(IndicatorExplorerService::class);
    $user = User::factory()->create();

    expect($service->query($user, ['period' => '2024', 'geography' => 'national', 'domain' => 'fiscal-space'])->rows[0]['code'])->toBe($indicator->code)
        ->and($service->export($user, ['format' => 'json'])->getStatusCode())->toBe(200)
        ->and($service->export($user, ['format' => 'csv'])->getStatusCode())->toBe(200);
});

test('an administrator controls which released indicators are discoverable', function () {
    [$package, $indicator] = featuredIndicator();
    $administrator = User::factory()->administrator()->create();
    PresentationIndicatorFeature::query()->delete();

    expect(app(IndicatorExplorerService::class)->query(null)->available)->toBeFalse();

    app(PresentationEvidenceService::class)->featureIndicators($administrator, [$package->id => [$indicator->id]]);

    expect(app(IndicatorExplorerService::class)->query(null)->rows)->toHaveCount(1);
});

test('the explorer page and export preserve active query state', function () {
    [, $indicator] = featuredIndicator();
    $this->actingAs(User::factory()->create());

    $this->get('/data-explorer?period=2024&geography=national&indicators[]='.$indicator->code)
        ->assertSuccessful()
        ->assertSee($indicator->code);

    $this->get('/data-explorer/export?format=json&period=2024')
        ->assertSuccessful()
        ->assertStreamed();
});

test('presentation matrix and explorer pages use the public layout for guests', function () {
    $this->get('/matrices')->assertSuccessful()->assertSee('Interactive Matrix Tables');
    $this->get('/data-explorer')->assertSuccessful()->assertSee('Indicator Data Explorer');
});

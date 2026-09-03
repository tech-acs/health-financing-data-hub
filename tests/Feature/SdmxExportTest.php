<?php

use App\Enums\PresentationModule;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Models\SdmxMappingProfile;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\SdmxMappingProfileService;
use Illuminate\Validation\ValidationException;

function sdmxProfileFixture(): SdmxMappingProfile
{
    return SdmxMappingProfile::factory()->create([
        'status' => 'ACTIVE',
        'mapping' => [
            'dimensions' => ['REF_AREA' => 'geography', 'INDICATOR' => 'code', 'TIME_PERIOD' => 'period'],
            'attributes' => ['UNIT_MEASURE' => 'unit', 'OBS_STATUS' => 'quality'],
        ],
        'codelists' => ['OBS_STATUS' => ['PASS', 'PARTIAL']],
    ]);
}

function sdmxIndicatorFixture(): array
{
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'version' => 'release-sdmx-v1']);
    $indicator = DerivedIndicator::factory()->create(['code' => 'SDMX_CHE_GDP', 'period' => '2024', 'geography' => 'national', 'quality_status' => 'PASS']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::IndicatorExplorer, 'statistical_release_package_id' => $package->id]);
    PresentationIndicatorFeature::factory()->create(['statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicator->id]);

    return [$package, $indicator];
}

test('an administrator can create and activate a validated SDMX mapping profile', function () {
    $administrator = User::factory()->administrator()->create();
    $service = app(SdmxMappingProfileService::class);

    $profile = $service->create($administrator, [
        'name' => 'SDMX standard', 'version' => 'sdmx-v1', 'mapping' => [
            'dimensions' => ['REF_AREA' => 'geography', 'INDICATOR' => 'code', 'TIME_PERIOD' => 'period'],
            'attributes' => ['UNIT_MEASURE' => 'unit', 'OBS_STATUS' => 'quality'],
        ], 'codelists' => ['OBS_STATUS' => ['PASS', 'PARTIAL']],
    ]);

    expect($profile->status)->toBe('DRAFT')
        ->and($service->validateMapping($profile->mapping, $profile->codelists))->toBe([]);

    $service->activate($administrator, $profile);

    expect($profile->fresh()->status)->toBe('ACTIVE');
});

test('mapping validation rejects missing required dimensions and incompatible fields', function () {
    expect(fn () => app(SdmxMappingProfileService::class)->validateMapping([
        'dimensions' => ['INDICATOR' => 'not_an_indicator_field'],
        'attributes' => [],
    ], []))->toThrow(ValidationException::class);
});

test('eligible indicator evidence can be exported as SDMX CSV with release and profile metadata', function () {
    [$package, $indicator] = sdmxIndicatorFixture();
    sdmxProfileFixture();

    $response = $this->get('/api/v1/indicators.sdmx-csv?period=2024');

    $response->assertSuccessful()->assertHeader('content-type', 'text/csv; charset=UTF-8')->assertStreamed();
    $content = $response->streamedContent();

    expect($content)->toContain('REF_AREA,INDICATOR,TIME_PERIOD')
        ->and($content)->toContain($indicator->code)
        ->and($content)->toContain($package->version)
        ->and($content)->toContain('sdmx-v1');
});

test('SDMX export does not silently omit incompatible observations', function () {
    [$package, $indicator] = sdmxIndicatorFixture();
    SdmxMappingProfile::factory()->create([
        'status' => 'ACTIVE',
        'mapping' => ['dimensions' => ['REF_AREA' => 'geography', 'INDICATOR' => 'code', 'TIME_PERIOD' => 'period'], 'attributes' => ['UNIT_MEASURE' => 'unit', 'OBS_STATUS' => 'quality']],
        'codelists' => ['OBS_STATUS' => ['ESTIMATED']],
    ]);

    $this->get('/api/v1/indicators.sdmx-csv')->assertUnprocessable()->assertJsonPath('message', 'The indicator result contains a value outside the configured codelist.');
});

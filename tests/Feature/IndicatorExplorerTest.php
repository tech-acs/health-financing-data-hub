<?php

use App\Enums\DerivedIndicatorQualityStatus;
use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\PresentationModuleSetting;
use App\Models\ReleasePackageItem;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\IndicatorExplorerService;
use App\Services\PresentationEvidenceService;
use Spatie\SimpleExcel\SimpleExcelReader;

function featuredIndicator(): array
{
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'version' => 'release-v1']);
    $indicator = DerivedIndicator::factory()->create(['code' => 'CHE_GDP', 'period' => '2024', 'geography' => 'national', 'display_precision' => 2, 'value' => 4.25, 'unrounded_value' => '4.25', 'display_value' => 4.3]);
    $indicator->contract->update(['domain' => 'fiscal-space']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'output_code' => 'CHE_PARTIAL', 'output_version' => 'derived-v2', 'sha_account_id' => null]);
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

test('the explorer exports an Excel workbook with governed metadata and active filters', function () {
    [$package, $indicator] = featuredIndicator();
    $response = $this->get('/data-explorer/export?format=xlsx&period=2024&geography=national');

    expect($response->headers->get('content-type'))->toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('content-disposition'))->toContain('.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'indicator-explorer-test-').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $rows = SimpleExcelReader::create($path)->getRows()->toArray();
    unlink($path);

    expect($rows[0]['row_type'])->toBe('metadata')
        ->and($rows[0]['filters'])->toContain('period')
        ->and($rows[0]['sorting'])->toContain('ascending')
        ->and($rows[1]['code'])->toBe($indicator->code)
        ->and($rows[1]['value'])->toBe('4.300000')
        ->and($rows[1]['underlying_value'])->toBe('4.25')
        ->and($rows[1]['display_precision'])->toBe(2)
        ->and($rows[1]['release'])->toBe($package->version);
});

test('the Excel export preserves partial observation semantics', function () {
    [$package, $featured] = featuredIndicator();
    $indicator = DerivedIndicator::factory()->create([
        'indicator_contract_id' => $featured->indicator_contract_id,
        'code' => 'CHE_PARTIAL',
        'period' => '2025',
        'result_version' => 'derived-v2',
        'quality_status' => DerivedIndicatorQualityStatus::Partial,
        'value' => 0,
        'unrounded_value' => '0',
        'display_value' => 0,
    ]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    PresentationIndicatorFeature::factory()->create(['statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicator->id]);

    $response = $this->get('/data-explorer/export?format=xlsx');
    $path = tempnam(sys_get_temp_dir(), 'indicator-explorer-partial-').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $rows = SimpleExcelReader::create($path)->getRows()->toArray();
    unlink($path);

    expect(collect($rows)->firstWhere('code', 'CHE_PARTIAL')['availability'])->toBe('partial');
});

test('the Excel export uses the explorer module access policy', function () {
    featuredIndicator();
    PresentationModuleSetting::query()->where('module', PresentationModule::IndicatorExplorer)->update(['access_level' => PresentationAccessLevel::Authenticated]);

    $this->get('/data-explorer/export?format=xlsx')->assertRedirect(route('login'));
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
        ->assertSee($indicator->code)
        ->assertSee('Excel')
        ->assertSee('id="indicator-results" class="w-full min-w-[60rem]', false);

    $this->get('/data-explorer/export?format=json&period=2024')
        ->assertSuccessful()
        ->assertStreamed();
});

test('presentation matrix and explorer pages use the public layout for guests', function () {
    $this->get('/matrices')
        ->assertSuccessful()
        ->assertSee('SHA Matrices')
        ->assertSee('class="mx-auto max-w-7xl space-y-6 px-5 py-12', false)
        ->assertDontSee('Last Mile / Analytics &amp; Publication', false);

    $this->get('/data-explorer')
        ->assertSuccessful()
        ->assertSee('Indicators')
        ->assertSee('class="mx-auto max-w-7xl space-y-6 px-5 py-12', false)
        ->assertDontSee('Analytics &amp; Publication', false);
});

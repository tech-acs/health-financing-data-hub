<?php

use App\Enums\PresentationModule;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DisclosureClearance;
use App\Models\IchaClassification;
use App\Models\PresentationModuleFeature;
use App\Models\ReferenceInput;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\MatrixTableService;
use App\Services\PresentationModuleService;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

function featuredMatrixPackage(array $manifest = []): StatisticalReleasePackage
{
    $package = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Approved,
        'is_current' => true,
        'dependency_manifest' => $manifest,
    ]);
    $account = ShaAccount::factory()->create([
        'status' => ShaAccountStatus::Approved,
        'period' => '2024',
        'geography' => 'national',
    ]);
    ReleasePackageItem::factory()->create([
        'statistical_release_package_id' => $package->id,
        'output_type' => 'sha_account',
        'sha_account_id' => $account->id,
        'derived_indicator_id' => null,
    ]);
    ShaAccountRow::factory()->withCoordinates(['HC' => 'HC.1', 'HP' => 'HP.1', 'HF' => 'HF.1', 'FS' => 'FS.1'])->create([
        'sha_account_id' => $account->id,
        'value' => 12.5,
        'value_type' => ShaValueType::Reported,
        'coverage_status' => ShaCoverageStatus::Complete,
    ]);
    ShaAccountRow::factory()->withCoordinates(['HC' => 'HC.1', 'HP' => 'HP.1', 'HF' => 'HF.1', 'FS' => 'FS.1'])->create([
        'sha_account_id' => $account->id,
        'value' => 7.5,
        'value_type' => ShaValueType::Estimated,
        'coverage_status' => ShaCoverageStatus::Complete,
    ]);
    PresentationModuleFeature::factory()->create([
        'module' => PresentationModule::MatrixTables,
        'statistical_release_package_id' => $package->id,
    ]);
    DisclosureClearance::factory()->create([
        'statistical_release_package_id' => $package->id,
        'output_type' => 'sha_account',
        'output_id' => $account->id,
        'audience' => 'public',
        'decision' => 'CLEARED',
    ]);

    return $package;
}

test('the public matrix aggregates released HC by HP values without exposing source rows', function () {
    featuredMatrixPackage();

    $result = app(MatrixTableService::class)->grid(null);

    expect($result->available)->toBeTrue()
        ->and($result->cells['HC.1']['HP.1']['value'])->toBe('20.00')
        ->and($result->cells['HC.1']['HP.1']['value_type'])->toBe('MIXED')
        ->and($result->cells['HC.1']['HP.1']['coverage'])->toBe('COMPLETE')
        ->and($result->cells['HC.1']['HP.1'])->not->toHaveKey('source_rows');
});

test('the matrix shares the presentation release decision and reports unavailable evidence', function () {
    $administrator = User::factory()->administrator()->create();

    $result = app(MatrixTableService::class)->grid($administrator);

    expect($result->available)->toBeFalse()
        ->and($result->reason)->toBe('No featured evidence is available for this module.');
});

test('matrix export uses the same unavailable result as the page', function () {
    expect(fn () => app(MatrixTableService::class)->export(null))
        ->toThrow(NotFoundHttpException::class);
});

test('standard matrix views aggregate the same released rows on each axis', function () {
    featuredMatrixPackage();

    $service = app(MatrixTableService::class);

    expect($service->grid(null, 'hp_hf')->cells['HP.1']['HF.1']['value'])->toBe('20.00')
        ->and($service->grid(null, 'hc_hf')->cells['HC.1']['HF.1']['value'])->toBe('20.00')
        ->and($service->grid(null, 'fs_hf')->cells['FS.1']['HF.1']['value'])->toBe('20.00')
        ->and($service->grid(null, 'fs_hf')->rowLabel)->toBe('Revenues of financing schemes')
        ->and($service->grid(null, 'fs_hf')->columnLabel)->toBe('Health care financing schemes');
});

test('extended matrices aggregate normalized row coordinates', function () {
    featuredMatrixPackage();
    $row = ShaAccountRow::query()->firstOrFail();
    $financingAgent = IchaClassification::query()->where('dimension', 'FA')->firstOrFail();

    $row->dimensions()->create(['icha_classification_id' => $financingAgent->id, 'icha_code_id' => $financingAgent->codes()->where('code', 'FA.1')->firstOrFail()->id]);

    $result = app(MatrixTableService::class)->grid(null, 'fa_hf');

    expect($result->available)->toBeTrue()
        ->and($result->cells['FA.1']['HF.1']['value'])->toBe('12.50')
        ->and(collect($result->rows)->firstWhere('code', 'FA.1')['label'])->toBe('General government')
        ->and($result->columnLabels['HF.1'])->toBe('Governmental schemes and compulsory contributory health financing schemes');
});

test('matrix axes derive from normalized released coordinates instead of a fixed catalogue', function () {
    featuredMatrixPackage();

    $service = app(MatrixTableService::class);

    expect($service->availableAxes(null))->toHaveKeys(['hc', 'hp', 'hf', 'fs'])
        ->and($service->grid(null, 'hf_hc')->cells['HF.1']['HC.1']['value'])->toBe('20.00');
});

test('matrix view configuration persists administrator choices', function () {
    $administrator = User::factory()->administrator()->create();
    $setting = app(PresentationModuleService::class)->setting(PresentationModule::MatrixTables);

    $setting->update(['matrix_views' => ['hc_hp' => true, 'hp_hf' => false, 'hc_hf' => true, 'fs_hf' => false]]);

    expect($setting->fresh()->matrix_views)->toBe(['hc_hp' => true, 'hp_hf' => false, 'hc_hf' => true, 'fs_hf' => false]);
});

test('administrators can disable an individual matrix view from presentation settings', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.presentation-modules.index')
        ->set('matrixViews.hp_hf', false)
        ->call('save')
        ->assertHasNoErrors();

    expect(app(PresentationModuleService::class)->matrixViews()['hp_hf'])->toBeFalse();
});

test('matrix preserves null coordinate breakdowns and audits them as null rows', function () {
    $package = featuredMatrixPackage();
    $administrator = User::factory()->administrator()->create();
    $accountId = $package->items()->where('output_type', 'sha_account')->value('sha_account_id');
    ShaAccountRow::factory()->withCoordinates(['HP' => 'HP.2'])->create(['sha_account_id' => $accountId, 'value' => 3.25]);

    $service = app(MatrixTableService::class);
    $grid = $service->grid($administrator);
    $audit = $service->audit($administrator, 'UNAVAILABLE', 'HP.2');

    expect($grid->cells['UNAVAILABLE']['HP.2']['value'])->toBe('3.25')
        ->and($audit['coordinates']['hc'])->toBe('UNAVAILABLE')
        ->and($audit['value'])->toBe('3.25');
});

test('invalid matrix views are unavailable rather than server errors', function () {
    expect(fn () => app(MatrixTableService::class)->grid(null, 'unknown'))
        ->toThrow(NotFoundHttpException::class);
});

test('matrix valuation modes calculate from governed released dependencies', function () {
    $fx = ReferenceInput::factory()->create(['series_key' => 'FX_USD_ETB', 'unit' => 'ETB_PER_USD', 'value' => 50, 'period' => '2024', 'status' => ReferenceInputStatus::Approved, 'version' => 'reference-fx-v1']);
    $gdp = ReferenceInput::factory()->create(['series_key' => 'GDP_CURRENT_ETB', 'unit' => 'ETB', 'value' => 1000, 'period' => '2024', 'status' => ReferenceInputStatus::Approved, 'version' => 'reference-gdp-v1']);
    $package = featuredMatrixPackage([
        ['type' => 'reference_input', 'id' => $fx->id, 'series_key' => $fx->series_key, 'version' => $fx->version, 'period' => $fx->period],
        ['type' => 'reference_input', 'id' => $gdp->id, 'series_key' => $gdp->series_key, 'version' => $gdp->version, 'period' => $gdp->period],
    ]);

    $service = app(MatrixTableService::class);

    expect($service->grid(null, 'hc_hp', 'local')->cells['HC.1']['HP.1']['value'])->toBe('20.00')
        ->and($service->grid(null, 'hc_hp', 'usd')->cells['HC.1']['HP.1']['value'])->toBe('0.40')
        ->and($service->grid(null, 'hc_hp', 'che_percent')->cells['HC.1']['HP.1']['value'])->toBe('100.000')
        ->and($service->grid(null, 'hc_hp', 'gdp_percent')->cells['HC.1']['HP.1']['value'])->toBe('2.000')
        ->and($service->grid(null, 'hc_hp', 'usd')->dependencies[0]['version'])->toBe($fx->version)
        ->and($package->version)->not->toBeEmpty();
});

test('matrix valuation reports unavailable dependencies instead of falling back', function () {
    featuredMatrixPackage();

    $result = app(MatrixTableService::class)->grid(null, 'hc_hp', 'usd');

    expect($result->available)->toBeTrue()
        ->and($result->cells['HC.1']['HP.1']['value'])->toBeNull()
        ->and($result->unavailableReasons)->toContain('An approved release-linked USD exchange rate is unavailable for period 2024.');
});

test('matrix valuation rejects an incompatible approved dependency unit', function () {
    $fx = ReferenceInput::factory()->create(['series_key' => 'FX_USD_ETB', 'unit' => 'USD', 'value' => 50, 'period' => '2024', 'status' => ReferenceInputStatus::Approved, 'version' => 'reference-fx-v1']);
    featuredMatrixPackage([['type' => 'reference_input', 'id' => $fx->id, 'series_key' => $fx->series_key, 'version' => $fx->version, 'period' => $fx->period]]);

    $result = app(MatrixTableService::class)->grid(null, 'hc_hp', 'usd');

    expect($result->cells['HC.1']['HP.1']['value'])->toBeNull()
        ->and($result->unavailableReasons)->toContain('The approved release-linked FX_USD_ETB input has an incompatible unit for period 2024.');
});

test('matrix page restores navigable matrix, valuation, hierarchy, and cell state from the URL', function () {
    featuredMatrixPackage();

    $this->get('/matrices')
        ->assertSuccessful()
        ->assertSee('matrix-print-page', false)
        ->assertSee('@page { size: landscape;', false)
        ->assertSee('overflow: visible !important', false)
        ->assertSee('table-layout: fixed', false)
        ->assertSee('Balance status', false)
        ->assertSee('Geography: national', false)
        ->assertDontSee('{&quot;geography&quot;', false)
        ->assertDontSee('assessed_at', false)
        ->assertSee('download="download"', false);

    Livewire::withQueryParams(['matrix' => 'hc_hp', 'valuation' => 'local', 'depth' => '1', 'row' => 'HC.1', 'column' => 'HP.1'])
        ->test('pages::presentation.matrices.index')
        ->assertSet('selectedMatrix', 'hc_hp')
        ->assertSet('selectedValuation', 'local')
        ->assertSet('hierarchyDepth', 1)
        ->assertSet('selectedRow', 'HC.1')
        ->assertSet('selectedColumn', 'HP.1')
        ->assertSee('Expand rows and columns')
        ->assertSee('Hierarchy depth: 1');
});

test('matrix cell audit can be dismissed', function () {
    featuredMatrixPackage();

    Livewire::withQueryParams(['matrix' => 'hc_hp', 'valuation' => 'local'])
        ->test('pages::presentation.matrices.index')
        ->call('selectCell', 'HC.1', 'HP.1')
        ->assertSet('selectedRow', 'HC.1')
        ->assertSet('selectedColumn', 'HP.1')
        ->call('closeCell')
        ->assertSet('selectedRow', null)
        ->assertSet('selectedColumn', null)
        ->assertSet('audit', null)
        ->assertDontSee('Cell audit');
});

test('matrix cell audit renders valuation dependencies as readable metadata', function () {
    $fx = ReferenceInput::factory()->create(['series_key' => 'FX_USD_ETB', 'unit' => 'ETB_PER_USD', 'value' => 50, 'period' => '2024', 'status' => ReferenceInputStatus::Approved, 'version' => 'reference-fx-v1']);
    featuredMatrixPackage([
        ['type' => 'reference_input', 'id' => $fx->id, 'series_key' => $fx->series_key, 'version' => $fx->version, 'period' => $fx->period],
    ]);

    Livewire::withQueryParams(['matrix' => 'hc_hp', 'valuation' => 'usd'])
        ->test('pages::presentation.matrices.index')
        ->call('selectCell', 'HC.1', 'HP.1')
        ->assertSee('Reference Input')
        ->assertSee('Series Key')
        ->assertSee('FX_USD_ETB')
        ->assertSee('reference-fx-v1')
        ->assertDontSee('{&quot;type&quot;', false);
});

test('matrix export is an Excel workbook with governed metadata', function () {
    featuredMatrixPackage();

    $response = $this->get('/matrices/export?matrix=hc_hp&valuation=local&depth=99');
    $path = tempnam(sys_get_temp_dir(), 'matrix-export-test-').'.xlsx';
    file_put_contents($path, $response->streamedContent());
    $rows = SimpleExcelReader::create($path)->getRows()->toArray();
    unlink($path);

    expect($response->headers->get('content-type'))->toContain('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('content-disposition'))->toContain('.xlsx')
        ->and(array_values($rows[1])[0])->toBe('METADATA')
        ->and(array_values($rows[1])[1])->toContain('Matrix: Health care functions by Health care providers')
        ->and(array_values($rows[2])[4])->toBe('20.00');
});

test('matrix generates usable parent totals when column classifications are hierarchical', function () {
    $package = featuredMatrixPackage();
    $accountId = $package->items()->where('output_type', 'sha_account')->value('sha_account_id');
    ShaAccountRow::factory()->withCoordinates(['HC' => 'HC.1', 'HP' => 'HP.1.1'])->create(['sha_account_id' => $accountId, 'value' => 4]);

    $grid = app(MatrixTableService::class)->grid(null);

    expect($grid->columns)->toContain('HP.1')
        ->and($grid->cells['HC.1']['HP.1']['value'])->toBe('24.00');
});

<?php

use App\Enums\GeographyLevel;
use App\Enums\IndicatorContractStatus;
use App\Enums\PresentationModule;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Models\DerivedIndicator;
use App\Models\Geography;
use App\Models\IndicatorContract;
use App\Models\IndicatorContractDependency;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\ReferenceInput;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\DerivedIndicatorService;
use App\Services\IndicatorExplorerService;
use App\Services\StatisticalReleasePackageService;
use Illuminate\Validation\ValidationException;

function regionalGeography(): Geography
{
    return Geography::factory()->create(['code' => 'amhara', 'name' => 'Amhara', 'level' => GeographyLevel::Region, 'parent_id' => Geography::query()->where('level', GeographyLevel::National)->value('id')]);
}

function regionalContract(): IndicatorContract
{
    return IndicatorContract::factory()->create([
        'code' => 'CHE_GDP',
        'status' => IndicatorContractStatus::Approved,
        'geography_applicability' => 'regional',
        'geography_levels' => ['region'],
        'geography_aggregation' => 'sum',
    ]);
}

test('regional calculation records the governed geography identity', function () {
    $analyst = User::factory()->administrator()->create();
    $region = regionalGeography();
    $contract = regionalContract();
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved, 'period' => '2024', 'geography' => $region->code]);
    ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'canonical_sha_fact_id' => null, 'value' => 100, 'unit' => 'ETB', 'value_type' => ShaValueType::Reported, 'coverage_status' => ShaCoverageStatus::Complete]);
    $reference = ReferenceInput::factory()->create(['status' => ReferenceInputStatus::Approved, 'period' => '2024', 'value' => 3, 'unit' => 'ETB']);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'sha_account_id' => $account->id, 'dependency_type' => 'sha_account', 'dependency_role' => 'numerator', 'version_snapshot' => $account->version, 'required' => true, 'lineage' => ['pinned' => true]]);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'reference_input_id' => $reference->id, 'dependency_type' => 'reference_input', 'dependency_role' => 'denominator', 'version_snapshot' => $reference->version, 'required' => true, 'lineage' => ['pinned' => true]]);

    $round = testActiveAccountingRound($analyst, 'Regional indicator round');
    $account->update(['accounting_round_id' => $round->id]);
    $result = app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', $region->code, $round);

    expect($result->geography)->toBe($region->code)
        ->and($result->geography_id)->toBe($region->id)
        ->and($result->lineage['geography_id'])->toBe($region->id);
});

test('regional contracts require an active geography in an allowed level', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = regionalContract();

    $round = testActiveAccountingRound($analyst, 'Regional validation round');
    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'not-a-geography', $round))
        ->toThrow(ValidationException::class);

    $national = Geography::query()->where('level', GeographyLevel::National)->value('code');
    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', $national, $round))
        ->toThrow(ValidationException::class);
});

test('national contracts reject regional calculation requests', function () {
    $analyst = User::factory()->administrator()->create();
    $region = regionalGeography();
    $contract = IndicatorContract::factory()->create(['code' => 'CHE_GDP', 'status' => IndicatorContractStatus::Approved]);

    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', $region->code, testActiveAccountingRound($analyst, 'National indicator round')))
        ->toThrow(ValidationException::class);
});

test('the explorer exposes regional identity and filters only eligible evidence', function () {
    $region = regionalGeography();
    $package = StatisticalReleasePackage::factory()->create(['status' => 'APPROVED', 'is_current' => true]);
    $indicator = DerivedIndicator::factory()->create(['code' => 'CHE_REGION', 'geography' => $region->code, 'geography_id' => $region->id]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::IndicatorExplorer, 'statistical_release_package_id' => $package->id]);
    PresentationIndicatorFeature::factory()->create(['statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicator->id]);

    $result = app(IndicatorExplorerService::class)->query(null, ['geography' => $region->code]);

    expect($result->geographies)->toBe([$region->code])
        ->and($result->rows[0]['geography_id'])->toBe($region->id)
        ->and($result->rows[0]['geography_name'])->toBe($region->name)
        ->and($result->rows[0]['geography_level'])->toBe('region')
        ->and($this->get('/data-explorer/export?format=csv&geography='.$region->code)->streamedContent())->toContain('geography_id');
});

test('release manifests retain the regional geography identity and lineage', function () {
    $administrator = User::factory()->administrator()->create();
    $region = regionalGeography();
    $contract = regionalContract();
    $round = testActiveAccountingRound($administrator, 'Regional release round');
    $indicator = DerivedIndicator::factory()->create(['accounting_round_id' => $round->id, 'indicator_contract_id' => $contract->id, 'geography' => $region->code, 'geography_id' => $region->id, 'period' => '2024']);

    $package = app(StatisticalReleasePackageService::class)->assemble($administrator, [
        'reference_period' => '2024', 'version' => 'regional-v1',
        'scope' => ['geography' => $region->code], 'quality_assessment' => ['status' => 'PASS'],
        'accounting_round_id' => $round->id,
    ], [['type' => 'derived_indicator', 'id' => $indicator->id]]);

    expect($package->dependency_manifest[0]['geography_id'])->toBe($region->id)
        ->and($package->dependency_manifest[0]['lineage']['geography_id'])->toBe($region->id);
});

<?php

use App\Enums\IndicatorContractStatus;
use App\Enums\PresentationModule;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\IchaClassification;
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
use App\Services\IndicatorContractService;
use App\Services\IndicatorExplorerService;
use Database\Seeders\IndicatorContractPresetSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(IndicatorContractPresetSeeder::class);
});

function governedDisease(): array
{
    $classification = IchaClassification::query()->create([
        'dimension' => 'DIS', 'version' => 'GBD-DIS-TEST', 'title' => 'Adapted GBD disease classification',
        'source_name' => 'IHME', 'source_uri' => 'https://www.healthdata.org/', 'source_published_year' => 2021,
        'verification_status' => 'VERIFIED', 'verified_at' => now(), 'framework_role' => 'EXTENDED',
        'classification_group' => 'BENEFICIARY', 'sort_order' => 90,
    ]);
    $code = $classification->codes()->create(['code' => 'DIS.MALARIA', 'title' => 'Malaria', 'level' => 1, 'is_selectable' => true]);

    return [$classification, $code];
}

test('disease classifications provide verified hierarchical selectable codes', function () {
    [$classification, $code] = governedDisease();

    expect($classification->isVerified())->toBeTrue()
        ->and($classification->codes)->toHaveCount(1)
        ->and($code->classification->version)->toBe('GBD-DIS-TEST')
        ->and($code->is_selectable)->toBeTrue();
});

test('indicator contracts validate and retain governed disease scope', function () {
    [$classification, $code] = governedDisease();
    $steward = User::factory()->administrator()->create();
    $reference = ReferenceInput::factory()->create(['status' => ReferenceInputStatus::Approved]);
    $contract = app(IndicatorContractService::class)->createContract($steward, [
        'code' => 'CHE_GDP', 'version' => 'indicator-disease-v1', 'title' => 'Disease expenditure', 'domain' => 'disease',
        'definition' => 'Disease expenditure.', 'numerator' => 'Approved account.', 'denominator' => 'Approved reference.', 'unit' => 'ETB',
        'period' => 'annual', 'source_path' => 'governed source', 'calculation_method' => 'Sum approved disease facts.', 'quality_rules' => ['approved' => true],
        'disease_applicability' => 'specific', 'disease_classification_version' => $classification->version, 'disease_aggregation' => 'sum', 'disease_scope' => [$code->code],
    ], [['type' => 'reference_input', 'id' => $reference->id, 'role' => 'denominator']]);

    expect($contract->disease_applicability)->toBe('specific')
        ->and($contract->disease_scope)->toBe([$code->code]);
});

test('disease-specific calculations pin disease identity and reject ungoverned codes', function () {
    [$classification, $code] = governedDisease();
    $analyst = User::factory()->administrator()->create();
    $contract = IndicatorContract::factory()->create(['status' => IndicatorContractStatus::Approved, 'disease_applicability' => 'specific', 'disease_classification_version' => $classification->version, 'disease_aggregation' => 'sum', 'disease_scope' => [$code->code]]);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved, 'period' => '2024', 'geography' => 'national']);
    $row = ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'canonical_sha_fact_id' => null, 'value' => 100, 'value_type' => ShaValueType::Reported, 'coverage_status' => ShaCoverageStatus::Complete]);
    $row->dimensions()->create(['icha_classification_id' => $classification->id, 'icha_code_id' => $code->id]);
    $reference = ReferenceInput::factory()->create(['status' => ReferenceInputStatus::Approved, 'period' => '2024', 'value' => 1]);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'sha_account_id' => $account->id, 'dependency_type' => 'sha_account', 'dependency_role' => 'numerator', 'version_snapshot' => $account->version, 'required' => true, 'lineage' => ['pinned' => true]]);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'reference_input_id' => $reference->id, 'dependency_type' => 'reference_input', 'dependency_role' => 'denominator', 'version_snapshot' => $reference->version, 'required' => true, 'lineage' => ['pinned' => true]]);
    $round = testActiveAccountingRound($analyst, 'Disease indicator round');
    $account->update(['accounting_round_id' => $round->id]);

    $result = app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round, $code->code);

    expect($result->disease_code)->toBe($code->code)
        ->and($result->disease_classification_version)->toBe($classification->version)
        ->and($result->lineage['disease_code'])->toBe($code->code)
        ->and(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round, 'DIS.UNKNOWN'))->toThrow(ValidationException::class);
});

test('unscoped calculations exclude disease-coded account rows', function () {
    [$classification, $code] = governedDisease();
    $analyst = User::factory()->administrator()->create();
    $contract = IndicatorContract::factory()->create(['status' => IndicatorContractStatus::Approved]);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved, 'period' => '2024', 'geography' => 'national']);
    $row = ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'canonical_sha_fact_id' => null, 'value' => 100, 'value_type' => ShaValueType::Reported, 'coverage_status' => ShaCoverageStatus::Complete]);
    $row->dimensions()->create(['icha_classification_id' => $classification->id, 'icha_code_id' => $code->id]);
    $reference = ReferenceInput::factory()->create(['status' => ReferenceInputStatus::Approved, 'period' => '2024', 'value' => 1]);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'sha_account_id' => $account->id, 'dependency_type' => 'sha_account', 'dependency_role' => 'numerator', 'version_snapshot' => $account->version, 'required' => true, 'lineage' => ['pinned' => true]]);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'reference_input_id' => $reference->id, 'dependency_type' => 'reference_input', 'dependency_role' => 'denominator', 'version_snapshot' => $reference->version, 'required' => true, 'lineage' => ['pinned' => true]]);

    $round = testActiveAccountingRound($analyst, 'Unscoped disease indicator round');
    $account->update(['accounting_round_id' => $round->id]);

    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round))->toThrow(ValidationException::class);
});

test('non-disease indicators remain explicitly unscoped', function () {
    $indicator = DerivedIndicator::factory()->create();

    expect($indicator->disease_code)->toBeNull()
        ->and($indicator->disease_classification_version)->toBeNull();
});

test('the explorer exposes disease filters only for eligible disease evidence', function () {
    [$classification, $code] = governedDisease();
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $contract = IndicatorContract::factory()->create(['status' => IndicatorContractStatus::Approved, 'disease_applicability' => 'specific', 'disease_classification_version' => $classification->version, 'disease_aggregation' => 'sum', 'disease_scope' => [$code->code]]);
    $indicator = DerivedIndicator::factory()->create(['indicator_contract_id' => $contract->id, 'code' => $contract->code, 'disease_code' => $code->code, 'disease_classification_version' => $classification->version]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'output_code' => $indicator->code, 'output_version' => $indicator->result_version, 'sha_account_id' => null]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::IndicatorExplorer, 'statistical_release_package_id' => $package->id]);
    PresentationIndicatorFeature::factory()->create(['statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicator->id]);

    $result = app(IndicatorExplorerService::class)->query(null, ['disease' => $code->code]);

    expect($result->diseases)->toContain($code->code)
        ->and($result->rows)->toHaveCount(1)
        ->and($result->rows[0]['disease_classification_version'])->toBe($classification->version);
});

<?php

namespace Database\Seeders;

use App\Enums\DerivedIndicatorQualityStatus;
use App\Enums\DisclosureClearanceDecision;
use App\Enums\IndicatorContractStatus;
use App\Enums\NationalReportArtifactStatus;
use App\Enums\PresentationModule;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Enums\SimulatorRunStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\IchaClassification;
use App\Models\IndicatorContract;
use App\Models\NationalReportArtifact;
use App\Models\PresentationDashboardKpi;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\SimulatorResult;
use App\Models\SimulatorRun;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DemoPresentationSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $demoUser = User::query()->firstOrCreate(
            ['email' => 'demo@example.com'],
            ['name' => 'Demo Analyst', 'password' => 'password', 'email_verified_at' => now(), 'country_code' => config('health_financing.instance.country_code')],
        );
        $demoUser->givePermissionTo(['view:simulator', 'create:simulator-runs', 'view:modeled-results']);
        $package = StatisticalReleasePackage::query()->firstOrCreate(
            ['version' => 'demo-release-2024-v1'],
            [
                'package_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'reference_period' => '2024',
                'reference_periods' => ['2024'],
                'scope' => ['geography' => 'national', 'audience' => 'public'],
                'is_partial' => false,
                'included_outputs' => [['code' => 'DEMO_CHE_GDP'], ['code' => 'CHE_TOTAL']],
                'excluded_outputs' => [],
                'domain_gaps' => [],
                'quality_assessment' => ['status' => 'PASS', 'balance_status' => 'Balanced within approved tolerance'],
                'limitations' => ['statement' => 'Demonstration data for local exploration only.'],
                'methods' => ['sha_method' => 'sha-account-method-v1'],
                'adjustments' => [],
                'provenance' => ['source' => 'Health Financing Data Hub demonstration dataset'],
                'dependency_manifest' => ['package_version' => 'demo-release-2024-v1'],
                'status' => StatisticalReleasePackageStatus::Approved,
                'is_current' => true,
                'created_by_user_id' => $demoUser->id,
            ],
        );

        $account = ShaAccount::query()->firstOrCreate(
            ['version' => 'demo-sha-account-2024-v1'],
            ['account_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'period' => '2024', 'geography' => 'national', 'status' => ShaAccountStatus::Approved, 'method_version' => 'sha-account-method-v1', 'created_by_user_id' => $demoUser->id, 'source_lineage' => ['source' => 'demo'], 'mapping_lineage' => ['method' => 'demo']],
        );
        foreach ([['HC.1', 'HP.1', 'HF.1', 'FS.1', 720000000], ['HC.1.1', 'HP.1', 'HF.1', 'FS.1', 180000000], ['HC.2', 'HP.2', 'HF.2', 'FS.2', 250000000], ['HC.1', 'HP.2', 'HF.1', 'FS.1', 150000000]] as $row) {
            $accountRow = ShaAccountRow::query()->firstOrCreate(
                ['sha_account_id' => $account->id, 'value' => $row[4], 'unit' => 'ETB', 'expenditure_type' => 'CURRENT'],
                ['value_type' => ShaValueType::Reported, 'coverage_status' => ShaCoverageStatus::Complete, 'lineage' => ['source' => 'demo']],
            );
            foreach (array_combine(['HC', 'HP', 'HF', 'FS'], array_slice($row, 0, 4)) as $dimension => $code) {
                $classification = IchaClassification::query()->where('dimension', $dimension)->where('verification_status', 'VERIFIED')->firstOrFail();
                $accountRow->dimensions()->updateOrCreate(
                    ['icha_classification_id' => $classification->id],
                    ['icha_code_id' => $classification->codes()->where('code', $code)->firstOrFail()->id],
                );
            }
        }

        $contract = IndicatorContract::query()->firstOrCreate(
            ['code' => 'DEMO_CHE_GDP', 'version' => 'demo-contract-v1'],
            ['contract_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'title' => 'Current health expenditure as % of GDP', 'domain' => 'fiscal-space', 'definition' => 'Current health expenditure divided by gross domestic product.', 'numerator' => 'Approved SHA account total.', 'denominator' => 'Approved GDP reference input.', 'unit' => 'PERCENT', 'period' => 'annual', 'source_path' => 'demo', 'calculation_method' => 'Numerator divided by denominator multiplied by 100.', 'quality_rules' => ['demo' => true], 'limitations' => [], 'status' => IndicatorContractStatus::Approved, 'created_by_user_id' => $demoUser->id],
        );
        $indicator = DerivedIndicator::query()->firstOrCreate(
            ['code' => 'DEMO_CHE_GDP', 'period' => '2024', 'geography' => 'national'],
            ['derived_indicator_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'indicator_contract_id' => $contract->id, 'contract_version' => 'demo-contract-v1', 'result_version' => 'demo-derived-v1', 'value' => 6.8, 'unrounded_value' => '6.8', 'display_value' => 6.8, 'display_precision' => 1, 'unit' => 'PERCENT', 'data_type' => 'REPORTED', 'is_restricted' => false, 'quality_status' => DerivedIndicatorQualityStatus::Pass, 'lineage' => ['source' => 'demo'], 'dependency_manifest' => [], 'calculation_method' => 'Demonstration indicator calculation.', 'calculated_by_user_id' => $demoUser->id],
        );

        ReleasePackageItem::query()->firstOrCreate(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id], ['derived_indicator_id' => null, 'output_code' => 'CHE_TOTAL', 'output_version' => $account->version, 'period' => '2024', 'geography' => 'national', 'lineage' => ['source' => 'demo']]);
        ReleasePackageItem::query()->firstOrCreate(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id], ['sha_account_id' => null, 'output_code' => $indicator->code, 'output_version' => $indicator->result_version, 'period' => '2024', 'geography' => 'national', 'lineage' => ['source' => 'demo']]);

        foreach (PresentationModule::cases() as $position => $module) {
            PresentationModuleFeature::query()->updateOrCreate(['country_code' => config('health_financing.instance.country_code'), 'module' => $module, 'statistical_release_package_id' => $package->id], ['selected_by_user_id' => $demoUser->id, 'position' => $position]);
        }
        PresentationIndicatorFeature::query()->updateOrCreate(['country_code' => config('health_financing.instance.country_code'), 'statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicator->id], ['selected_by_user_id' => $demoUser->id]);
        PresentationDashboardKpi::query()->updateOrCreate(['country_code' => config('health_financing.instance.country_code'), 'statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicator->id], ['position' => 0, 'editorial_label' => 'Current health expenditure as % of GDP', 'editorial_explanation' => 'Demonstration KPI from the approved 2024 release.', 'target' => 7, 'warning_threshold' => 5, 'target_scope' => 'national', 'selected_by_user_id' => $demoUser->id]);
        DisclosureClearance::query()->firstOrCreate(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'output_id' => $account->id, 'audience' => 'public'], ['clearance_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'artifact_type' => 'sha_account', 'artifact_id' => $account->id, 'assessment' => ['status' => 'LOW_RISK'], 'source_terms' => ['publication_allowed' => true], 'decision' => DisclosureClearanceDecision::Cleared, 'reviewed_at' => now(), 'reviewer_user_id' => $demoUser->id, 'manifest_linkage' => ['source' => 'demo']]);

        $demoPdf = "%PDF-1.4\n% Demo report\n";
        $artifact = NationalReportArtifact::query()->firstOrCreate(['report_id' => 'demo-report-2024', 'country_code' => config('health_financing.instance.country_code')], ['statistical_release_package_id' => $package->id, 'release_manifest' => ['package_version' => $package->version], 'template_version' => 'national-report-v1', 'checksum' => hash('sha256', $demoPdf), 'created_by_user_id' => $demoUser->id, 'status' => NationalReportArtifactStatus::Draft, 'storage_identity' => 'reports/demo-report-2024.pdf', 'generated_at' => now()]);
        Storage::disk('local')->put((string) $artifact->storage_identity, $demoPdf);

        $run = SimulatorRun::query()->firstOrCreate(['run_id' => 'demo-simulator-run-2024'], ['country_code' => config('health_financing.instance.country_code'), 'statistical_release_package_id' => $package->id, 'baseline_package_id' => $package->package_id, 'baseline_version' => $package->version, 'baseline_manifest' => $package->dependency_manifest, 'selected_cells' => ['DEMO_CHE_GDP'], 'external_inputs' => [['key' => 'GDP_CURRENT_ETB', 'version' => 'demo-reference-v1']], 'parameters' => ['scenario' => 'baseline', 'unit' => 'ETB'], 'model_version' => 'demo-model-v1', 'calibration_version' => 'demo-calibration-v1', 'horizon' => '2025-2030', 'contract_version' => 'demo-simulator-contract-v1', 'environment' => 'local', 'bundle_fingerprint' => hash('sha256', 'demo-simulator-run-2024'), 'status' => SimulatorRunStatus::Succeeded, 'submitted_by_user_id' => $demoUser->id, 'completed_at' => now()]);
        SimulatorResult::query()->firstOrCreate(['simulator_run_id' => $run->id], ['result_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'result_version' => 'demo-result-v1', 'data_type' => 'MODELED', 'value_type' => 'PROJECTED', 'payload' => ['cells' => [['code' => 'DEMO_CHE_GDP', 'value' => 7.1]]], 'lineage' => ['source' => 'demo']]);
    }
}

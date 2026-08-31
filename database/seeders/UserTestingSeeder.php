<?php

namespace Database\Seeders;

use App\Enums\DisclosureClearanceDecision;
use App\Models\DataSource;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\SourceAuthorizationGrant;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\CrossWalkService;
use App\Services\DerivedIndicatorService;
use App\Services\DisclosureClearanceService;
use App\Services\IndicatorContractService;
use App\Services\RoleService;
use App\Services\ShaAccountService;
use App\Services\SimulatorRunService;
use App\Services\SourceDecisionService;
use App\Services\SourceSubmissionService;
use App\Services\StatisticalReleasePackageService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Queue;

/**
 * Seeds a fully populated instance for manual user testing of every workflow.
 *
 * Drives the real domain services so lineage, provenance, fingerprints, and
 * approval work behave exactly like hand-entered data. Requires the base
 * DatabaseSeeder prerequisites, which this seeder re-runs idempotently.
 *
 * Reset between testing rounds with:
 *   php artisan migrate:fresh --seed
 *   php artisan db:seed --class=Database\\Seeders\\UserTestingSeeder
 */
class UserTestingSeeder extends Seeder
{
    private const APPROVE_ACTIONS = [
        'approve:source', 'approve:grant', 'approve:mapping', 'approve:review',
        'approve:package', 'approve:indicator', 'approve:reference', 'approve:disclosure',
    ];

    private User $admin;

    private User $analyst;

    private User $approver;

    public function run(): void
    {
        $this->call([
            ApplicationRolesAndPermissionsSeeder::class,
            SourceOwnerTypeSeeder::class,
            DataSourceSeeder::class,
            ReportingPeriodSeeder::class,
            DomainConceptSeeder::class,
            GeographySeeder::class,
            IchaCodeListSeeder::class,
            IndicatorContractPresetSeeder::class,
        ]);

        Queue::fake();

        $this->seedUsers();
        app(SourceIngestionPipelineSeeder::class)->run($this->admin);
        $this->seedAccessControl();
        [$ifmisStaged, $dhisStaged] = $this->seedSourceIntake();
        $this->seedCrossWalks($ifmisStaged, $dhisStaged);
        [$accountApproved] = $this->seedHealthAccounts();
        [$indicator, $restricted] = $this->seedHealthIndicators($accountApproved);
        $package = $this->seedPublication($accountApproved, $indicator, $restricted);
        $this->seedSimulator($package, $indicator, $restricted);
    }

    private function seedUsers(): void
    {
        $this->admin = User::query()->where('email', 'admin@example.com')->first()
            ?? User::factory()->create(['name' => 'Instance Administrator', 'email' => 'admin@example.com']);
        $this->admin->assignRole('instance-administrator');

        $this->analyst = User::query()->where('email', 'analyst@example.com')->first()
            ?? User::factory()->create(['name' => 'Ada Analyst', 'email' => 'analyst@example.com']);
        $this->analyst->givePermissionTo([
            'review source decisions',
            'review cross-walks',
            'review indicator contracts',
            'register reference inputs',
            'review release packages',
            'review disclosure clearances',
            'view release outputs',
            'view simulator',
            'create simulator runs',
            'view modeled results',
        ]);

        $this->approver = User::query()->where('email', 'approver@example.com')->first()
            ?? User::factory()->create(['name' => 'Amir Approver', 'email' => 'approver@example.com']);
    }

    private function seedAccessControl(): void
    {
        RoleAssignment::query()->firstOrCreate(
            ['user_id' => $this->approver->id, 'role' => 'approver', 'revoked_at' => null],
            [
                'assigned_by_user_id' => $this->admin->id,
                'country_code' => config('health_financing.instance.country_code'),
                'actions' => self::APPROVE_ACTIONS,
                'effective_from' => now()->subDay(),
                'effective_until' => now()->addYear(),
                'reason' => 'Standing approval authority for user-testing round.',
            ],
        );
        $this->approver->assignRole('approver');

        app(RoleService::class)->assign($this->admin, [
            'target_user_id' => $this->analyst->id,
            'role' => 'approver',
            'actions' => [
                'approve:source',
                'approve:mapping',
                'approve:review',
                'approve:indicator',
                'approve:reference',
                'approve:package',
                'approve:disclosure',
            ],
            'effective_from' => now()->subDay()->toDateString(),
            'effective_until' => now()->addYear()->toDateString(),
            'reason' => 'Mapping approval authority for the testing round.',
        ]);
    }

    /**
     * @return array{0: StagedSource, 1: StagedSource}
     */
    private function seedSourceIntake(): array
    {
        $grantFor = fn (string $code): SourceAuthorizationGrant => tap(SourceAuthorizationGrant::factory()->create([
            'data_source_id' => DataSource::query()->where('country_code', config('health_financing.instance.country_code'))->where('code', $code)->value('id'),
            'source_owner_id' => DataSource::query()->where('country_code', config('health_financing.instance.country_code'))->where('code', $code)->value('source_owner_id'),
            'status' => 'ACTIVE',
            'effective_from' => now()->subDay(),
            'effective_until' => now()->addYear(),
            'operations' => ['access', 'staging', 'transformation'],
            'concepts' => ['total_health_expenditure', 'government_health_expenditure'],
            'periods' => ['2024'],
            'geographies' => ['national'],
        ]), fn (SourceAuthorizationGrant $grant) => $grant->authorizedUsers()->attach([$this->analyst->id, $this->approver->id]));

        $ifmisGrant = $grantFor('IFMIS');
        $dhisGrant = $grantFor('DHIS2');

        SourceAuthorizationGrant::factory()->create(['status' => 'DRAFT']);
        SourceAuthorizationGrant::factory()->create(['status' => 'REVIEW']);
        SourceAuthorizationGrant::factory()->create([
            'status' => 'REVOKED',
            'revocation_reason' => 'Provider withdrew authorization during the testing round.',
        ]);

        $submissionService = app(SourceSubmissionService::class);
        $attributes = fn (string $sourceName, string $sourceSystem, string $concept, string $provenance): array => [
            'channel' => 'manual_fallback',
            'grant_id' => $sourceSystem === 'IFMIS' ? $ifmisGrant->id : $dhisGrant->id,
            'source_name' => $sourceName,
            'source_system' => $sourceSystem,
            'concepts' => [$concept],
            'period' => '2024',
            'period_type' => 'calendar_year',
            'geography' => 'national',
            'format' => 'JSON',
            'units' => 'ETB',
            'currency_basis' => 'current_local_currency',
            'vintage' => '2024-release',
            'extracted_at' => '2025-01-15 12:00:00',
            'contact' => 'health-financing@example.test',
            'provenance_uri' => $provenance,
            'payload' => json_encode(['records' => [[
                'concept' => $concept,
                'source_code' => 'MEDICINES',
                'source_label' => 'Hospital medicines',
                'value' => $sourceSystem === 'IFMIS' ? 10000000 : 9800000,
            ]]], JSON_THROW_ON_ERROR),
        ];

        $ifmis = $submissionService->create($this->analyst, $attributes('Ethiopia IFMIS export', 'IFMIS', 'total_health_expenditure', 'https://example.test/ifmis/2024'));
        $dhis = $submissionService->create($this->analyst, $attributes('Ethiopia DHIS2 result', 'DHIS2', 'total_health_expenditure', 'https://example.test/dhis2/2024'));
        $ghe = $submissionService->create($this->analyst, $attributes('Ethiopia GHE extract', 'IFMIS', 'government_health_expenditure', 'https://example.test/ifmis/ghe'));

        $quarantineAttributes = $attributes('Incomplete IFMIS export', 'IFMIS', 'total_health_expenditure', 'https://example.test/ifmis/broken');
        unset($quarantineAttributes['source_name']);
        $submissionService->create($this->analyst, $quarantineAttributes);

        $decisionService = app(SourceDecisionService::class);
        $approved = $decisionService->create($this->admin, [
            'concept' => 'total_health_expenditure',
            'period' => '2024',
            'geography' => 'national',
            'staged_source_ids' => [$ifmis->stagedSource->id, $dhis->stagedSource->id],
            'assessments' => [
                $ifmis->stagedSource->id => $this->assessment(10000000, 'high'),
                $dhis->stagedSource->id => $this->assessment(9800000, 'medium'),
            ],
            'discrepancy_type' => 'SOURCE',
            'decision_notes' => 'Select IFMIS as source of record and retain DHIS2 as corroborating evidence.',
            'limitations' => 'National scope only.',
        ]);
        $decisionService->submitForReview($approved, $this->admin);
        $decisionService->decide($approved, $this->approver, [
            'outcome' => 'approved',
            'selected_staged_source_id' => $ifmis->stagedSource->id,
            'corroborating_staged_source_ids' => [$dhis->stagedSource->id],
        ]);

        $blocked = $decisionService->create($this->admin, [
            'concept' => 'government_health_expenditure',
            'period' => '2024',
            'geography' => 'national',
            'staged_source_ids' => [$ghe->stagedSource->id],
            'assessments' => [$ghe->stagedSource->id => $this->assessment(3500000, 'low')],
            'discrepancy_type' => 'SEMANTIC',
            'decision_notes' => 'Extraction method is undocumented.',
        ]);
        $decisionService->submitForReview($blocked, $this->admin);
        $decisionService->decide($blocked, $this->approver, [
            'outcome' => 'blocked',
            'blocked_reason' => 'The candidate extraction method cannot be reproduced.',
        ]);

        $decisionService->create($this->admin, [
            'concept' => 'total_health_expenditure',
            'period' => '2024',
            'geography' => 'national',
            'staged_source_ids' => [$ifmis->stagedSource->id, $dhis->stagedSource->id],
            'assessments' => [
                $ifmis->stagedSource->id => $this->assessment(10000000, 'medium'),
                $dhis->stagedSource->id => $this->assessment(9800000, 'medium'),
            ],
            'discrepancy_type' => 'SOURCE',
            'decision_notes' => 'Draft comparison awaiting assessment.',
        ]);

        return [$ifmis->stagedSource, $dhis->stagedSource];
    }

    /**
     * @param  array{value: int|float, ...}  $overrides
     * @return array<string, string|int|float>
     */
    private function assessment(float $value, string $level): array
    {
        return [
            'authority' => $level, 'authorization' => $level, 'fit' => $level, 'method' => $level,
            'completeness' => $level, 'type' => $level, 'uncertainty' => 'medium', 'timeliness' => $level,
            'reproducibility' => $level, 'value' => $value,
        ];
    }

    private function seedCrossWalks(object $ifmisStaged, object $dhisStaged): void
    {
        $crossWalk = app(CrossWalkService::class);
        $rule = $crossWalk->createRule($this->admin, [
            'source_system' => 'IFMIS',
            'data_source_id' => $ifmisStaged->data_source_id,
            'source_label' => 'Hospital medicines',
            'source_code' => 'MEDICINES',
            'expenditure_type' => 'CURRENT',
            'icha_dimensions' => ['health_care_function' => 'medicines', 'expenditure_type' => 'CURRENT'],
            'split_ratio' => 1,
        ]);
        $crossWalk->approveRule($rule, $this->approver);

        $draftRule = $crossWalk->createRule($this->admin, [
            'source_system' => 'DHIS2',
            'data_source_id' => $dhisStaged->data_source_id,
            'source_label' => 'Hospital medicines',
            'source_code' => 'MEDICINES',
            'expenditure_type' => 'CURRENT',
            'icha_dimensions' => ['health_care_function' => 'medicines', 'expenditure_type' => 'CURRENT'],
            'split_ratio' => 1,
        ]);

        $row = $ifmisStaged->rows()->sole();
        $crossWalk->mapRow($row, $rule->fresh(), $this->approver);
    }

    /** @return array{0: ShaAccount, 1: ShaAccount, 2: ShaAccount} */
    private function seedHealthAccounts(): array
    {
        $accounts = app(ShaAccountService::class);
        $scope = ['period' => '2024', 'geography' => 'national'];

        $accountApproved = $accounts->assemble($this->admin, [...$scope, 'version' => 'sha-account-v1']);
        $accounts->submitForReview($accountApproved, $this->admin);
        $accountApproved = $accounts->approveAccount($accountApproved, $this->approver);

        $accountRejected = $accounts->assemble($this->admin, [...$scope, 'version' => 'sha-account-v2']);
        $accounts->submitForReview($accountRejected, $this->admin);
        $accounts->rejectAccount($accountRejected, $this->approver, 'Rows do not match the approved source decision manifest.');

        $accountGap = $accounts->assemble($this->admin, [...$scope, 'version' => 'sha-account-v3']);
        $accounts->reconcile($accountGap, 12000000);
        $resolvedAdjustment = $accounts->addAdjustment($accountGap, $this->admin, [
            'value' => 1500000, 'method' => 'Pro-rata reconciliation gap', 'assumptions' => 'Distributed by reported shares.', 'reliability' => 'medium',
        ]);
        $accounts->approveAdjustment($resolvedAdjustment, $this->approver);
        $accounts->addAdjustment($accountGap, $this->admin, [
            'value' => 500000, 'method' => 'Donor off-budget estimate', 'assumptions' => 'Pinned to the pending grant evidence path.', 'reliability' => 'low',
        ]);

        return [$accountApproved, $accountRejected, $accountGap];
    }

    /** @return array{0: DerivedIndicator, 1: DerivedIndicator} */
    private function seedHealthIndicators(object $accountApproved): array
    {
        $indicators = app(IndicatorContractService::class);
        $derived = app(DerivedIndicatorService::class);

        $referenceApproved = $indicators->createReferenceInput($this->admin, [
            'series_key' => 'GDP_CURRENT_ETB', 'label' => 'Gross domestic product',
            'source_name' => 'Ethiopian Statistics Service', 'source_path' => 'https://example.test/ess/gdp',
            'vintage' => '2024', 'period' => '2024', 'value' => 400000000000, 'unit' => 'ETB',
            'currency_basis' => 'current prices', 'data_type' => 'REPORTED',
            'checksum' => hash('sha256', 'user-testing-gdp'), 'lineage' => ['source' => 'ESS'],
            'approval_context' => ['review' => 'user-testing'], 'version' => 'reference-gdp-v1',
        ]);
        $indicators->submitReferenceForReview($referenceApproved, $this->admin);
        $referenceApproved = $indicators->approveReferenceInput($referenceApproved, $this->approver);

        $indicators->createReferenceInput($this->admin, [
            'series_key' => 'POPULATION_TOTAL', 'label' => 'Total population',
            'source_name' => 'Ethiopian Statistics Service', 'source_path' => 'https://example.test/ess/population',
            'vintage' => '2024', 'period' => '2024', 'value' => 120000000, 'unit' => 'PERSONS',
            'currency_basis' => 'not_applicable', 'data_type' => 'REPORTED',
            'checksum' => hash('sha256', 'user-testing-population'), 'lineage' => ['source' => 'ESS'],
            'approval_context' => ['review' => 'user-testing'], 'version' => 'reference-pop-v1',
        ]);

        $dependencies = [
            ['type' => 'sha_account', 'id' => $accountApproved->id, 'role' => 'numerator'],
            ['type' => 'reference_input', 'id' => $referenceApproved->id, 'role' => 'denominator'],
        ];
        $contractBase = [
            'code' => 'CHE_GDP', 'title' => 'Current health expenditure as % of GDP',
            'domain' => 'Fiscal space', 'definition' => 'Current health expenditure divided by GDP.',
            'numerator' => 'Approved SHA account total.', 'denominator' => 'Approved ESS GDP reference.',
            'unit' => 'PERCENT', 'period' => '2024', 'source_path' => 'https://example.test/indicator/che-gdp',
            'calculation_method' => 'Numerator / denominator * 100.',
            'quality_rules' => ['display_precision' => 2],
        ];

        $contractApproved = $indicators->createContract($this->admin, [...$contractBase, 'version' => 'contract-che-v1'], $dependencies);
        $indicators->submitContractForReview($contractApproved, $this->admin);
        $contractApproved = $indicators->approveContract($contractApproved, $this->approver);

        $contractReview = $indicators->createContract($this->admin, [...$contractBase, 'version' => 'contract-che-v2-review'], $dependencies);
        $indicators->submitContractForReview($contractReview, $this->admin);

        $indicators->createContract($this->admin, [...$contractBase, 'version' => 'contract-che-v3-draft'], $dependencies);

        $indicator = $derived->calculate($this->admin, $contractApproved, '2024', 'national');
        $restricted = DerivedIndicator::factory()->create([
            'indicator_contract_id' => $contractApproved->id,
            'is_restricted' => true,
            'result_version' => 'derived-restricted-v1',
            'period' => '2024',
            'geography' => 'national',
        ]);

        return [$indicator, $restricted];
    }

    private function seedPublication(object $accountApproved, object $indicator, object $restricted): object
    {
        $packages = app(StatisticalReleasePackageService::class);
        $items = [
            ['type' => 'sha_account', 'id' => $accountApproved->id],
            ['type' => 'derived_indicator', 'id' => $indicator->id],
        ];

        $retired = $packages->assemble($this->admin, [
            'reference_period' => '2024', 'reference_periods' => ['2024'], 'version' => 'release-v1',
            'scope' => ['geography' => 'national', 'audience' => 'private'],
            'quality_assessment' => ['status' => 'PASS'],
        ], $items);
        $packages->submitForReview($retired, $this->admin);
        $retired = $packages->approve($retired, $this->approver);

        $current = $packages->assemble($this->admin, [
            'reference_period' => '2024', 'reference_periods' => ['2024'], 'version' => 'release-v2',
            'scope' => ['geography' => 'national', 'audience' => 'private'],
            'quality_assessment' => ['status' => 'PASS'],
        ], $items);
        $packages->submitForReview($current, $this->admin);
        $current = $packages->approve($current, $this->approver);
        $packages->supersede($this->admin, $this->approver, $retired, $current, [
            'reason' => 'Superseded by the corrected release-v2 package.',
            'affected_scope' => ['geography' => 'national'],
            'impact' => ['replacement_required' => true],
            'affected_dependencies' => $retired->dependency_manifest,
        ]);

        $withdrawn = $packages->assemble($this->admin, [
            'reference_period' => '2024', 'reference_periods' => ['2024'], 'version' => 'release-v3-withdrawn',
            'scope' => ['geography' => 'national', 'audience' => 'private'],
            'quality_assessment' => ['status' => 'PASS'],
        ], $items);
        $packages->submitForReview($withdrawn, $this->admin);
        $withdrawn = $packages->approve($withdrawn, $this->approver);
        $packages->withdraw($this->admin, $this->approver, $withdrawn, 'Withdrawn after a provenance question was raised.', ['geography' => 'national']);

        $active = $packages->assemble($this->admin, [
            'reference_period' => '2024', 'reference_periods' => ['2024'], 'version' => 'release-v4',
            'scope' => ['geography' => 'national', 'audience' => 'private'],
            'quality_assessment' => ['status' => 'PASS'],
        ], $items);
        $packages->submitForReview($active, $this->admin);
        $active = $packages->approve($active, $this->approver);

        $packages->assemble($this->admin, [
            'reference_period' => '2024', 'reference_periods' => ['2024'], 'version' => 'release-draft-v1',
            'scope' => ['geography' => 'national', 'audience' => 'private'],
            'quality_assessment' => ['status' => 'PASS'],
        ], $items);

        $inReview = $packages->assemble($this->admin, [
            'reference_period' => '2024', 'reference_periods' => ['2024'], 'version' => 'release-review-v1',
            'scope' => ['geography' => 'national', 'audience' => 'private'],
            'quality_assessment' => ['status' => 'PASS'],
        ], $items);
        $packages->submitForReview($inReview, $this->admin);

        $clearances = app(DisclosureClearanceService::class);
        $cleared = $clearances->create($this->admin, [
            'artifact_type' => 'derived_indicator', 'artifact_id' => $restricted->id,
            'output_type' => 'derived_indicator', 'output_id' => $restricted->id,
            'audience' => 'private',
            'assessment' => array_fill_keys(['re_identification', 'small_cell', 'geography', 'uniqueness', 'sensitive_group', 'differencing', 'package_combination', 'audience', 'source_terms'], 'LOW'),
            'source_terms' => ['publication_allowed' => true],
            'manifest_linkage' => ['indicator_id' => $restricted->derived_indicator_id],
        ]);
        $clearances->decide($cleared, $this->admin, DisclosureClearanceDecision::Cleared);

        $suppressed = $clearances->create($this->admin, [
            'artifact_type' => 'derived_indicator', 'artifact_id' => $restricted->id,
            'output_type' => 'derived_indicator', 'output_id' => $restricted->id,
            'audience' => 'public',
            'assessment' => array_fill_keys(['re_identification', 'small_cell', 'geography', 'uniqueness', 'sensitive_group', 'differencing', 'package_combination', 'audience', 'source_terms'], 'HIGH'),
            'source_terms' => ['publication_allowed' => false],
            'manifest_linkage' => ['indicator_id' => $restricted->derived_indicator_id],
        ]);
        $clearances->decide(
            $suppressed,
            $this->admin,
            DisclosureClearanceDecision::Suppressed,
            ['method' => 'Suppress public output pending review.'],
            ['scope' => 'Public national release.'],
        );

        DisclosureClearance::query()->firstOrCreate(
            ['output_type' => 'derived_indicator', 'output_id' => $restricted->id, 'audience' => 'public', 'decision' => 'PENDING'],
            [
                'clearance_id' => (string) str()->uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'reviewer_user_id' => $this->admin->id,
                'artifact_type' => 'derived_indicator', 'artifact_id' => $restricted->id,
                'assessment' => array_fill_keys(['re_identification', 'small_cell', 'geography', 'uniqueness', 'sensitive_group', 'differencing', 'package_combination', 'audience', 'source_terms'], 'MEDIUM'),
                'source_terms' => ['publication_allowed' => true],
                'manifest_linkage' => ['indicator_id' => $restricted->derived_indicator_id],
            ],
        );

        return $active;
    }

    private function seedSimulator(object $package, object $indicator, object $restricted): void
    {
        app(SimulatorRunService::class)->submit($this->admin, [
            'baseline_package_id' => $package->id,
            'selected_cells' => [$indicator->code],
            'external_inputs' => [['key' => 'gdp_reference_2024', 'version' => 'reference-gdp-v1']],
            'parameters' => ['scenario' => 'baseline', 'unit' => 'ETB'],
            'model_version' => 'model-v1',
            'calibration_version' => 'calibration-v1',
            'horizon' => '2025-2030',
            'contract_version' => 'simulator-contract-v1',
            'environment' => 'testing',
        ]);
    }
}

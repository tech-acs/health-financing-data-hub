<?php

use App\Contracts\SimulatorRunner;
use App\Enums\CanonicalShaFactType;
use App\Enums\DisclosureClearanceDecision;
use App\Enums\IndicatorContractStatus;
use App\Enums\PresentationModule;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaValueType;
use App\Enums\SimulatorRunStatus;
use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceSubmissionStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Jobs\ProcessSimulatorRun;
use App\Models\CanonicalShaFact;
use App\Models\DataSource;
use App\Models\DerivedIndicator;
use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\IndicatorContract;
use App\Models\ReleasePackageItem;
use App\Models\ReportingPeriod;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceDecisionCandidate;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\AccountingRoundService;
use App\Services\CrossWalkService;
use App\Services\CurrentReleaseService;
use App\Services\DerivedIndicatorService;
use App\Services\DisclosureClearanceService;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\IndicatorContractService;
use App\Services\IndicatorExplorerService;
use App\Services\PresentationEvidenceService;
use App\Services\Processing\ProcessingMappingService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\ReleaseAuthorizationImpactService;
use App\Services\ReleaseOutputService;
use App\Services\ShaAccountService;
use App\Services\SimulatorRunService;
use App\Services\SourceAuthorizationGrantService;
use App\Services\SourceDecisionService;
use App\Services\StatisticalReleasePackageService;
use App\Services\Warehouse\SourceSubmissionService;
use App\Services\Warehouse\WarehouseCollectionService;
use Database\Seeders\IndicatorContractPresetSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\mock;

function tracerAdmin(): User
{
    return User::factory()->administrator()->create();
}

function tracerApprover(array $actions): User
{
    $approver = User::factory()->create();
    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'actions' => $actions,
    ]);
    $approver->assignRole('approver');

    return $approver;
}

function tracerSubmissionAttributes(int $grantId, string $sourceName, string $sourceSystem, string $provenance): array
{
    return [
        'grant_id' => $grantId,
        'publisher' => $sourceSystem === 'IFMIS' ? 'Ministry of Finance' : 'Ministry of Health',
        'source_name' => $sourceName,
        'source_system' => $sourceSystem,
        'concepts' => ['total_health_expenditure'],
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
            'concept' => 'total_health_expenditure',
            'source_code' => 'MEDICINES',
            'source_label' => 'Hospital medicines',
            'value' => 10000000,
        ]]], JSON_THROW_ON_ERROR),
    ];
}

function tracerDecisionAttributes(array $candidateIds): array
{
    return [
        'scope_source_row_id' => SourceRow::query()->where('staged_source_id', $candidateIds[0])->value('id'),
        'staged_source_ids' => $candidateIds,
        'assessments' => [
            $candidateIds[0] => ['authority' => 'high', 'authorization' => 'high', 'fit' => 'high', 'method' => 'high', 'completeness' => 'high', 'type' => 'high', 'uncertainty' => 'low', 'timeliness' => 'high', 'reproducibility' => 'high'],
            $candidateIds[1] => ['authority' => 'medium', 'authorization' => 'medium', 'fit' => 'medium', 'method' => 'medium', 'completeness' => 'medium', 'type' => 'medium', 'uncertainty' => 'medium', 'timeliness' => 'medium', 'reproducibility' => 'medium'],
        ],
        'discrepancy_type' => 'SOURCE',
        'decision_notes' => 'Select IFMIS as source of record and retain DHIS2 as corroborating evidence.',
        'limitations' => 'National scope only.',
        'dissent' => null,
    ];
}

test('the Ethiopia product contract runs from authorized source to published release outputs and isolated simulator baseline', function () {
    $this->seed(IndicatorContractPresetSeeder::class);
    Queue::fake();
    $submitter = User::factory()->create();
    $reviewer = tracerAdmin();
    $analyst = tracerAdmin();
    $mappingReviewer = tracerApprover(['approve:mapping']);
    $approver = tracerApprover(['approve:source', 'approve:review', 'approve:reference', 'approve:indicator', 'approve:package']);
    $analyst->givePermissionTo(['view:release-outputs', 'export:release-outputs']);

    $period = ReportingPeriod::query()->create([
        'period_id' => (string) str()->uuid(),
        'country_code' => config('health_financing.instance.country_code'),
        'label' => '2024',
        'period_type' => 'calendar_year',
        'starts_on' => '2024-01-01',
        'ends_on' => '2024-12-31',
        'is_active' => true,
    ]);
    $roundService = app(AccountingRoundService::class);
    $round = $roundService->create($analyst, [
        'name' => '2024 tracer round',
        'purpose' => 'Exercise the first-release product contract.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
    ], [$period->id]);
    $round = $roundService->activate($analyst, $round);

    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
        'operations' => ['access', 'staging', 'transformation'],
        'concepts' => ['total_health_expenditure'],
        'periods' => ['2024'],
        'geographies' => ['national'],
    ]);
    $grant->authorizedUsers()->attach($submitter);
    $grant->authorizedUsers()->attach($mappingReviewer);

    $dhisDataSource = DataSource::factory()->create(['code' => 'DHIS2', 'name' => 'District Health Information System 2']);
    $dhisGrant = SourceAuthorizationGrant::factory()->create([
        'data_source_id' => $dhisDataSource->id,
        'source_owner_id' => $dhisDataSource->source_owner_id,
        'status' => 'ACTIVE',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
        'operations' => ['access', 'staging', 'transformation'],
        'concepts' => ['total_health_expenditure'],
        'periods' => ['2024'],
        'geographies' => ['national'],
    ]);
    $dhisGrant->authorizedUsers()->attach($submitter);

    $sourceService = app(SourceSubmissionService::class);
    $ifmis = $sourceService->create($submitter, tracerSubmissionAttributes($grant->id, 'Ethiopia IFMIS export', 'IFMIS', 'https://example.test/ifmis'));
    $dhis = $sourceService->create($submitter, tracerSubmissionAttributes($dhisGrant->id, 'Ethiopia DHIS2 result', 'DHIS2', 'https://example.test/dhis2'));

    expect($ifmis->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($dhis->status)->toBe(SourceSubmissionStatus::Staged);
    $ifmisStaged = $ifmis->stagedSource;
    $dhisStaged = $dhis->stagedSource;
    expect($ifmisStaged)->toBeInstanceOf(StagedSource::class)
        ->and($ifmisStaged->payload_manifest['checksum'])->toBe($ifmis->checksum)
        ->and($ifmisStaged->authorization_snapshot['grant_id'])->toBe($grant->id);

    $decisionService = app(SourceDecisionService::class);
    $decision = $decisionService->create($reviewer, [
        ...tracerDecisionAttributes([$ifmisStaged->id, $dhisStaged->id]),
        'accounting_round_id' => $round->id,
    ]);
    $decisionService->submitForReview($decision, $reviewer);
    $decisionService->decide($decision, $approver, [
        'outcome' => 'approved',
        'selected_staged_source_id' => $ifmisStaged->id,
        'corroborating_staged_source_ids' => [$dhisStaged->id],
    ]);

    expect(SourceDecisionCandidate::query()->where('classification', SourceDecisionCandidateClassification::Selected)->where('staged_source_id', $ifmisStaged->id)->exists())->toBeTrue()
        ->and(SourceDecisionCandidate::query()->where('classification', SourceDecisionCandidateClassification::Corroborating)->where('staged_source_id', $dhisStaged->id)->exists())->toBeTrue();

    $crossWalk = app(CrossWalkService::class);
    $rule = $crossWalk->createRule($analyst, [
        'source_system' => 'IFMIS',
        'data_source_id' => $ifmisStaged->data_source_id,
        'source_label' => 'Hospital medicines',
        'source_code' => 'MEDICINES',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.5.1'],
        'icha_classification_versions' => ['HC' => 'SHA-2011'],
        'split_ratio' => 1,
    ]);
    $crossWalk->approveRule($rule, $mappingReviewer);
    $row = $ifmisStaged->rows()->sole();
    $fact = $crossWalk->mapRow($row, $rule->fresh(), $mappingReviewer, $round);

    expect($fact)->toBeInstanceOf(CanonicalShaFact::class)
        ->and($fact->fact_type)->toBe(CanonicalShaFactType::Observed)
        ->and($fact->lineage['source_decision_id'])->toBe($decision->decision_id);

    Storage::fake(config('filesystems.default'));
    $exchangeGrant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'effective_from' => now()->subDay(), 'effective_until' => now()->addYear(),
        'concepts' => ['health_spending', 'insurance'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['access', 'staging', 'transformation', 'reuse', 'export', 'retention'],
    ]);
    $exchangeGrant->authorizedUsers()->attach($analyst);
    $warehouse = app(WarehouseCollectionService::class)->collect($analyst, [
        'grant_id' => $exchangeGrant->id, 'series_name' => 'Prepared health expenditure',
        'coverage' => '2024', 'concept' => 'health_spending', 'period' => '2024', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('health.csv', "period,geography,expenditure_type,value,HC,HC_version\n2024,national,CURRENT,10000000,HC.5.1,SHA-2011"));
    $mapping = app(ProcessingMappingService::class)->configure($analyst, ['name' => 'SHA input fields', 'fields' => array_map(
        fn (string $field): array => ['source' => $field, 'target' => $field, 'required' => true],
        ['period', 'geography', 'expenditure_type', 'value', 'HC', 'HC_version'],
    )]);
    $accountService = app(ShaAccountService::class);
    $workflow = app(ProcessingWorkflowService::class)->configure($analyst, [
        'name' => 'Prepare SHA input', 'inputs' => [['name' => 'spending', 'default_version_id' => $warehouse->id]],
        'steps' => [['type' => 'map', 'input' => 'spending', 'mapping_id' => $mapping->id, 'output' => 'sha_input']],
        'outputs' => ['sha_input'], 'exchange' => ['sha_input' => [
            'dataset_key' => 'sha-input', 'name' => 'Prepared SHA expenditure', 'coverage' => '2024', 'requires_review' => false,
            'fields' => array_map(fn (array $field): array => $field['name'] === 'value' ? [...$field, 'currency' => 'ETB'] : $field, $accountService->exchangeRequirements()),
        ]],
    ]);
    expect(ExchangeDataset::count())->toBe(0);
    $processingRun = app(ProcessingWorkflowService::class)->execute($analyst, $workflow, []);
    $warehouseReviewer = tracerApprover(['approve:review']);
    $exchangeGrant->authorizedUsers()->attach($warehouseReviewer);
    app(ExchangeDatasetService::class)->decide(
        $warehouseReviewer,
        ExchangeAdmissionReview::query()->where('processing_run_id', $processingRun->id)->sole(),
        'APPROVED',
        'Checked preserved SHA evidence and its declared output contract.',
    );
    $input = app(ExchangeDatasetService::class)->catalogue($analyst)->sole();
    expect($processingRun->status)->toBe('SUCCEEDED')
        ->and($input->metadata['provenance']['inputs']['spending']['version_id'])->toBe($warehouse->id);
    $account = $accountService->assembleFromExchange($analyst, [
        'accounting_round_id' => $round->id,
        'exchange_dataset_id' => $input->id,
        'source_selection_reason' => 'Select the prepared budget evidence for this round; retain competing source evidence.',
        'period' => '2024',
        'geography' => 'national',
        'version' => 'sha-account-tracer-v1',
    ]);
    $accountService->submitForReview($account, $analyst);
    expect(fn () => $accountService->approveAccount($account, $approver))->toThrow(HttpException::class);
    $approver->assignRole('exchange-analyst');
    $exchangeGrant->authorizedUsers()->attach($approver);
    $exchangeGrant->update(['status' => 'REVOKED']);
    expect(fn () => $accountService->approveAccount($account, $approver))->toThrow(HttpException::class);
    $exchangeGrant->update(['status' => 'ACTIVE']);
    $account = $accountService->approveAccount($account, $approver);

    expect($account->status)->toBe(ShaAccountStatus::Approved)
        ->and($account->rows)->toHaveCount(1)
        ->and($account->rows->first()->value_type)->toBe(ShaValueType::Reported)
        ->and($account->source_lineage[0]['exchange_version_id'])->toBe($input->id)
        ->and(ExchangeDataset::count())->toBe(1);
    $unlistedViewer = tracerAdmin();
    expect($accountService->canViewAccount($unlistedViewer, $account->fresh()))->toBeFalse()
        ->and($accountService->viewAccount($analyst, $account->fresh())->id)->toBe($account->id);

    $reference = app(IndicatorContractService::class)->createReferenceInput($analyst, [
        'series_key' => 'GDP_CURRENT_ETB',
        'label' => 'Gross domestic product',
        'source_name' => 'Ethiopian Statistics Service',
        'source_path' => 'https://example.test/ess/gdp',
        'vintage' => '2024',
        'period' => '2024',
        'value' => 400000,
        'unit' => 'ETB',
        'currency_basis' => 'current prices',
        'data_type' => 'REPORTED',
        'lineage' => ['source' => 'ESS'],
        'approval_context' => ['review' => 'tracer'],
        'version' => 'reference-tracer-v1',
    ]);
    $indicatorService = app(IndicatorContractService::class);
    $indicatorService->submitReferenceForReview($reference, $analyst);
    $reference = $indicatorService->approveReferenceInput($reference, $approver);
    $contract = $indicatorService->createContract($analyst, [
        'code' => 'CHE_GDP',
        'version' => 'contract-tracer-v1',
        'title' => 'Current health expenditure as % of GDP',
        'domain' => 'Fiscal space',
        'definition' => 'Current health expenditure divided by GDP.',
        'numerator' => 'Approved SHA account total.',
        'denominator' => 'Approved ESS GDP reference.',
        'unit' => 'PERCENT',
        'period' => '2024',
        'source_path' => 'https://example.test/indicator/che-gdp',
        'calculation_method' => 'Numerator / denominator * 100.',
        'quality_rules' => ['display_precision' => 2],
    ], [
        ['type' => 'sha_account', 'id' => $account->id, 'role' => 'numerator'],
        ['type' => 'reference_input', 'id' => $reference->id, 'role' => 'denominator'],
    ]);
    $indicatorService->submitContractForReview($contract, $analyst);
    $contract = $indicatorService->approveContract($contract, $approver);
    $indicator = app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round);

    expect($contract->status)->toBe(IndicatorContractStatus::Approved)
        ->and($indicator->dependency_manifest)->toHaveCount(2);

    $packageService = app(StatisticalReleasePackageService::class);
    $exchangeGrant->update(['status' => 'REVOKED']);
    expect(fn () => $packageService->assemble($analyst, [
        'reference_period' => '2024', 'version' => 'blocked-release', 'scope' => ['geography' => 'national'],
        'quality_assessment' => ['status' => 'PASS'], 'accounting_round_id' => $round->id,
    ], [['type' => 'sha_account', 'id' => $account->id]]))->toThrow(HttpException::class);
    $exchangeGrant->update(['status' => 'ACTIVE']);
    $package = $packageService->assemble($analyst, [
        'reference_period' => '2024',
        'version' => 'release-tracer-v1',
        'scope' => ['geography' => 'national', 'audience' => 'private'],
        'quality_assessment' => ['status' => 'PASS'],
        'limitations' => ['statement' => 'Tracer-bullet acceptance fixture.'],
        'accounting_round_id' => $round->id,
    ], [
        ['type' => 'sha_account', 'id' => $account->id],
        ['type' => 'derived_indicator', 'id' => $indicator->id],
    ]);
    $packageService->submitForReview($package, $analyst);
    $package = $packageService->approve($package, $approver);

    expect($package->status)->toBe(StatisticalReleasePackageStatus::Approved)
        ->and($package->is_current)->toBeTrue()
        ->and($package->dependency_manifest)->not->toBeEmpty();

    expect(app(ReleaseOutputService::class)->packageFor($analyst, $package)->id)->toBe($package->id);
    $export = app(ReleaseOutputService::class)->export($analyst);
    ob_start();
    $export->sendContent();
    $csv = ob_get_clean();
    expect($export)->toBeInstanceOf(StreamedResponse::class)
        ->and($csv)->toContain('release-tracer-v1', $indicator->code)
        ->and($csv)->not->toContain('raw_metadata');

    $runner = mock(SimulatorRunner::class);
    $runner->shouldReceive('run')->once()->andReturn([
        'result_version' => 'tracer-result-v1',
        'payload' => ['cells' => [['code' => $indicator->code, 'value' => 2500]]],
        'lineage' => ['package_id' => $package->package_id],
    ]);
    $run = app(SimulatorRunService::class)->submit($analyst, [
        'baseline_package_id' => $package->id,
        'selected_cells' => [$indicator->code],
        'external_inputs' => [['key' => $reference->series_key, 'version' => $reference->version]],
        'parameters' => ['scenario' => 'baseline', 'unit' => 'ETB'],
        'model_version' => 'model-tracer-v1',
        'calibration_version' => 'calibration-tracer-v1',
        'horizon' => '2025-2030',
        'contract_version' => 'simulator-contract-v1',
        'environment' => 'testing',
    ]);
    Queue::assertPushed(ProcessSimulatorRun::class, fn (ProcessSimulatorRun $job): bool => $job->runId === $run->id);
    expect($run->baseline_package_id)->toBe($package->package_id)
        ->and($run->baseline_version)->toBe($package->version)
        ->and($run->baseline_manifest)->toBe($package->dependency_manifest)
        ->and($run->selected_cells)->toBe([$indicator->code])
        ->and($run->external_inputs[0]['version'])->toBe($reference->version)
        ->and($run->parameters['scenario'])->toBe('baseline')
        ->and($run->model_version)->toBe('model-tracer-v1')
        ->and($run->calibration_version)->toBe('calibration-tracer-v1')
        ->and($run->horizon)->toBe('2025-2030')
        ->and($run->contract_version)->toBe('simulator-contract-v1')
        ->and($run->country_code)->toBe('ETH')
        ->and($run->environment)->toBe('testing');
    (new ProcessSimulatorRun($run->id))->handle($runner, app(ReleaseOutputService::class));

    expect($run->fresh()->status)->toBe(SimulatorRunStatus::Succeeded)
        ->and($run->fresh()->result->data_type)->toBe('MODELED')
        ->and($run->fresh()->result->value_type)->toBe('PROJECTED')
        ->and($run->fresh()->result->lineage['bundle_fingerprint'])->toBe($run->bundle_fingerprint)
        ->and($run->fresh()->result->lineage['baseline_package_id'])->toBe($package->package_id)
        ->and(ReleasePackageItem::query()->where('output_type', 'simulator_result')->exists())->toBeFalse();

    $replacement = $packageService->assemble($analyst, [
        'reference_period' => '2024',
        'version' => 'release-tracer-v2',
        'scope' => ['geography' => 'national', 'audience' => 'private'],
        'quality_assessment' => ['status' => 'PASS'],
        'accounting_round_id' => $round->id,
    ], [
        ['type' => 'sha_account', 'id' => $account->id],
        ['type' => 'derived_indicator', 'id' => $indicator->id],
    ]);
    $packageService->submitForReview($replacement, $analyst);
    $replacement = $packageService->approve($replacement, $approver);
    $packageService->supersede($analyst, $approver, $package, $replacement, [
        'reason' => 'Tracer replacement release.',
        'affected_scope' => ['geography' => 'national'],
        'impact' => ['release_outputs' => 'replacement'],
        'affected_dependencies' => $package->dependency_manifest,
    ]);

    expect($run->fresh()->baseline_version)->toBe('release-tracer-v1')
        ->and(app(ReleaseOutputService::class)->packageFor($analyst, $replacement)->id)->toBe($replacement->id)
        ->and(collect(app(ReleaseOutputService::class)->history($analyst))->pluck('id'))->toContain($package->id);
    app(SourceAuthorizationGrantService::class)->withdraw($analyst, $exchangeGrant, [
        'concept' => 'health_spending', 'period' => '2024', 'geography' => 'national', 'operations' => ['export'],
    ], 'Source owner withdrew downstream export rights.');
    expect($accountService->canDisclose($account->fresh()))->toBeTrue()
        ->and(app(ReleaseOutputService::class)->packageFor($analyst, $replacement)->id)->toBe($replacement->id);
    expect(fn () => app(ReleaseOutputService::class)->export($analyst, $replacement))->toThrow(HttpException::class);
    $presentation = app(PresentationEvidenceService::class);
    $presentation->feature($analyst, PresentationModule::IndicatorExplorer, [$replacement->id]);
    $presentation->featureIndicators($analyst, [$replacement->id => [$indicator->id]]);
    expect($presentation->resolve(null, PresentationModule::IndicatorExplorer)->available)->toBeTrue()
        ->and(app(IndicatorExplorerService::class)->query(null)->rows)->not->toBeEmpty();
    expect(fn () => app(IndicatorExplorerService::class)->export(null))->toThrow(HttpException::class);
    $pending = app(SimulatorRunService::class)->submit($analyst, [
        'baseline_package_id' => $replacement->id, 'selected_cells' => [$indicator->code],
        'external_inputs' => [['key' => $reference->series_key, 'version' => $reference->version]],
        'parameters' => ['scenario' => 'pending'], 'model_version' => 'model-tracer-v1',
        'calibration_version' => 'calibration-tracer-v1', 'horizon' => '2025-2030',
        'contract_version' => 'simulator-contract-v1', 'environment' => 'testing',
    ]);
    $grants = app(SourceAuthorizationGrantService::class);
    $scope = ['concept' => 'health_spending', 'period' => '2024', 'geography' => 'national'];
    $scopedImpact = $grants->impact($analyst, $exchangeGrant, $scope);
    expect($scopedImpact['warehouse'])->toContain($warehouse->id)
        ->and($scopedImpact['processing_run'])->toContain($processingRun->id)
        ->and($scopedImpact['exchange'])->toContain($input->id)
        ->and($scopedImpact['sha_account'])->toContain($account->id)
        ->and($scopedImpact['release'])->toContain($replacement->id)
        ->and($scopedImpact['simulator_run'])->toContain($run->id, $pending->id)
        ->and($grants->impact($analyst, $exchangeGrant, ['concept' => 'insurance', 'period' => '2024', 'geography' => 'national'])['sha_account'])->toBe([]);
    $grants->withdraw($analyst, $exchangeGrant, [...$scope, 'operations' => ['reuse']], 'Source owner withdrew this scope from downstream reuse.');
    (new ProcessSimulatorRun($pending->id))->handle(mock(SimulatorRunner::class), app(ReleaseOutputService::class));
    expect($presentation->resolve(null, PresentationModule::IndicatorExplorer)->available)->toBeFalse()
        ->and(app(IndicatorExplorerService::class)->query(null)->rows)->toBe([])
        ->and($pending->fresh()->failure_code)->toBe('baseline_authorization_withdrawn')
        ->and(app(CurrentReleaseService::class)->latestPublishedForInstance())->toBeNull()
        ->and($replacement->fresh()->is_current)->toBeFalse()
        ->and($exchangeGrant->fresh()->status->value)->toBe('ACTIVE')
        ->and($accountService->canDisclose($account->fresh()))->toBeFalse()
        ->and($grants->authorize($analyst, ['grant_id' => $exchangeGrant->id, 'concept' => 'insurance', 'period' => '2024', 'geography' => 'national', 'operation' => 'reuse'])->id)->toBe($exchangeGrant->id);
    expect(fn () => $accountService->viewAccount($analyst, $account->fresh()))->toThrow(HttpException::class);
    expect(fn () => app(ReleaseOutputService::class)->packageFor($analyst, $replacement->fresh()))->toThrow(HttpException::class);
    expect(fn () => app(ExchangeDatasetService::class)->preview($analyst, $input->fresh()))->toThrow(HttpException::class);
    $otherGrant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['insurance'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['access', 'reuse', 'export'], 'effective_until' => now()->addYear(),
    ]);
    $otherDataset = ExchangeDataset::create([
        'country_code' => $analyst->country_code, 'processing_run_id' => $processingRun->id,
        'output_name' => 'unaffected-insurance', 'records' => [],
        'metadata' => ['access_conditions' => [['grant_id' => $otherGrant->id,
            'scope' => ['concept' => 'insurance', 'period' => '2024', 'geography' => 'national']]]],
    ]);
    $safeAccount = ShaAccount::factory()->create(['source_lineage' => [['exchange_version_id' => $otherDataset->id]], 'version' => 'safe-insurance-v1']);
    $safePackage = StatisticalReleasePackage::factory()->create(['reference_period' => '2025', 'reference_periods' => ['2025'], 'status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $safePackage->id, 'output_type' => 'sha_account', 'sha_account_id' => $safeAccount->id, 'derived_indicator_id' => null]);
    $mixedPackage = StatisticalReleasePackage::factory()->create(['reference_period' => '2026', 'reference_periods' => ['2026'], 'status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    foreach ([$account, $safeAccount] as $itemAccount) {
        ReleasePackageItem::factory()->create(['statistical_release_package_id' => $mixedPackage->id, 'output_type' => 'sha_account', 'sha_account_id' => $itemAccount->id, 'derived_indicator_id' => null, 'output_code' => 'account-'.$itemAccount->id]);
    }
    app(ReleaseAuthorizationImpactService::class)->flagForReview($exchangeGrant);
    expect($accountService->canDisclose($safeAccount))->toBeTrue()
        ->and($safePackage->fresh()->is_current)->toBeTrue()
        ->and($mixedPackage->fresh()->affected_dependencies[0]['account_ids'])->toBe([$account->id]);
    $retention = $grants->withdraw($analyst, $exchangeGrant, [...$scope, 'operations' => ['retention']], 'Source owner withdrew scoped material retention.');
    expect($retention->retention_status)->toBe('PENDING_REVIEW')
        ->and($grants->impact($analyst, $exchangeGrant, $scope)['sha_account'])->toContain($account->id)
        ->and($grants->impact($analyst, $exchangeGrant, $scope)['exchange'])->toContain($input->id)
        ->and($accountService->canDisclose($safeAccount))->toBeTrue();
    expect(fn () => $grants->reviewRetention($analyst, $retention, 'purge', 'The account must be isolated before disposal.'))->toThrow(ValidationException::class);
    $grants->reviewRetention($analyst, $retention, 'isolation_required', 'The Exchange dataset and account need separate disposal review.');
    expect($retention->fresh()->retention_status)->toBe('ISOLATION_REQUIRED');
    app(SourceAuthorizationGrantService::class)->revoke($exchangeGrant, $analyst, 'Source owner withdrew reuse authorization.');
    $impact = app(SourceAuthorizationGrantService::class)->impact($analyst, $exchangeGrant);
    expect($impact['warehouse'])->toContain($warehouse->id)
        ->and($impact['processing_run'])->toContain($processingRun->id)
        ->and($impact['exchange'])->toContain($input->id)
        ->and($impact['sha_account'])->toContain($account->id);
    expect($accountService->canDisclose($account->fresh()))->toBeFalse();
    expect(fn () => $accountService->viewAccount($analyst, $account->fresh()))->toThrow(HttpException::class);
    expect($replacement->fresh()->is_current)->toBeFalse()
        ->and($replacement->fresh()->affected_dependencies)->not->toBeEmpty();
    expect(app(SimulatorRunService::class)->results($analyst))->toBe([])
        ->and(app(SimulatorRunService::class)->runs($analyst)[0]->result)->toBeNull();
    $auditPackage = collect(app(ReleaseOutputService::class)->history($analyst))->firstWhere('id', $replacement->id);
    expect($auditPackage)->not->toBeNull()
        ->and($auditPackage->included_outputs)->toBe([])
        ->and($auditPackage->version)->toBe('release-tracer-v2');
    expect(fn () => app(ReleaseOutputService::class)->packageFor($analyst, $replacement->fresh()))->toThrow(HttpException::class);
    expect(fn () => app(ReleaseOutputService::class)->packageFor($analyst, $package->fresh()))->toThrow(HttpException::class);
    expect(fn () => $packageService->assemble($analyst, [
        'reference_period' => '2024', 'version' => 'indicator-after-withdrawal', 'scope' => ['geography' => 'national'],
        'quality_assessment' => ['status' => 'PASS'], 'accounting_round_id' => $round->id,
    ], [['type' => 'derived_indicator', 'id' => $indicator->id]]))->toThrow(HttpException::class);

    $historical = ShaAccount::factory()->create(['source_lineage' => [$fact->lineage], 'period' => '2024', 'geography' => 'national']);
    expect($accountService->canDisclose($historical))->toBeTrue();
    $this->travel(2)->years();
    expect($accountService->canDisclose($historical->fresh()))->toBeFalse();
    $this->travelBack();
    $historicalPackage = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'version' => 'legacy-revocation-v1']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $historicalPackage->id, 'output_type' => 'sha_account', 'sha_account_id' => $historical->id, 'derived_indicator_id' => null]);
    expect($historicalPackage->fresh()->is_current)->toBeTrue()
        ->and(app(ReleaseOutputService::class)->packageFor($analyst, $historicalPackage)->id)->toBe($historicalPackage->id);
    $this->travel(2)->years();
    expect(fn () => app(ReleaseOutputService::class)->packageFor($analyst, $historicalPackage->fresh()))->toThrow(HttpException::class);
    expect($historicalPackage->fresh()->is_current)->toBeFalse();
    $this->travelBack();
    $historicalPackage = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $historicalPackage->id, 'output_type' => 'sha_account', 'sha_account_id' => $historical->id, 'derived_indicator_id' => null]);
    app(SourceAuthorizationGrantService::class)->revoke($grant, $analyst, 'Legacy source authorization withdrawn.');
    expect($accountService->canDisclose($historical->fresh()))->toBeFalse()
        ->and($historicalPackage->fresh()->is_current)->toBeFalse();
    expect(fn () => app(ReleaseOutputService::class)->packageFor($analyst, $historicalPackage->fresh()))->toThrow(HttpException::class);
});

test('the tracer rejects malformed and uncleared restricted outputs without publication', function () {
    $submitter = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
    ]);
    $grant->authorizedUsers()->attach($submitter);
    $attributes = tracerSubmissionAttributes($grant->id, 'Malformed IFMIS export', 'IFMIS', 'https://example.test/malformed');
    $attributes['payload'] = '{malformed';
    $quarantined = app(SourceSubmissionService::class)->create($submitter, $attributes);

    expect($quarantined->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and(StagedSource::query()->where('source_submission_id', $quarantined->id)->exists())->toBeFalse();

    $admin = tracerAdmin();
    $round = testActiveAccountingRound($admin, 'Restricted release tracer round');
    $contract = IndicatorContract::factory()->create(['status' => IndicatorContractStatus::Approved]);
    $restricted = DerivedIndicator::factory()->create(['accounting_round_id' => $round->id, 'indicator_contract_id' => $contract->id, 'is_restricted' => true]);
    $packageService = app(StatisticalReleasePackageService::class);
    $draft = $packageService->assemble($admin, [
        'reference_period' => $restricted->period,
        'version' => 'release-restricted-tracer-v1',
        'scope' => ['geography' => $restricted->geography, 'audience' => 'private'],
        'quality_assessment' => ['status' => 'PASS'],
        'accounting_round_id' => $round->id,
    ], [['type' => 'derived_indicator', 'id' => $restricted->id]]);
    $packageService->submitForReview($draft, $admin);
    $approver = tracerApprover(['approve:package']);

    expect(fn () => $packageService->approve($draft, $approver))->toThrow(ValidationException::class)
        ->and($draft->fresh()->status)->toBe(StatisticalReleasePackageStatus::Review)
        ->and(StatisticalReleasePackage::query()->where('status', StatisticalReleasePackageStatus::Approved)->where('is_current', true)->whereKey($draft->id)->exists())->toBeFalse();

    $clearance = app(DisclosureClearanceService::class)->create($admin, [
        'artifact_type' => 'derived_indicator',
        'artifact_id' => $restricted->id,
        'output_type' => 'derived_indicator',
        'output_id' => $restricted->id,
        'audience' => 'private',
        'assessment' => array_fill_keys(['re_identification', 'small_cell', 'geography', 'uniqueness', 'sensitive_group', 'differencing', 'package_combination', 'audience', 'source_terms'], 'LOW'),
        'source_terms' => ['publication_allowed' => true],
        'manifest_linkage' => ['indicator_id' => $restricted->derived_indicator_id],
    ]);
    $clearance = app(DisclosureClearanceService::class)->decide($clearance, $admin, DisclosureClearanceDecision::Cleared);

    $clearedPackage = $packageService->assemble($admin, [
        'reference_period' => $restricted->period,
        'version' => 'release-restricted-tracer-v2',
        'scope' => ['geography' => $restricted->geography, 'audience' => 'private'],
        'quality_assessment' => ['status' => 'PASS'],
        'accounting_round_id' => $round->id,
    ], [['type' => 'derived_indicator', 'id' => $restricted->id]]);
    $packageService->submitForReview($clearedPackage, $admin);
    $clearedPackage = $packageService->approve($clearedPackage, $approver);

    expect($clearance->decision)->toBe(DisclosureClearanceDecision::Cleared)
        ->and($clearedPackage->status)->toBe(StatisticalReleasePackageStatus::Approved)
        ->and($clearedPackage->is_current)->toBeTrue();
});

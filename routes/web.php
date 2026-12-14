<?php

use App\Enums\PresentationModule;
use App\Http\Controllers\InstallationController;
use App\Http\Controllers\NhaAccountController;
use App\Http\Controllers\NhaInputInventoryController;
use App\Http\Controllers\NhaWorkingReportController;
use App\Http\Middleware\EnsureCountryScope;
use App\Http\Middleware\EnsureInstanceConfigured;
use App\Http\Middleware\PersistAccountingRound;
use App\Http\Middleware\RequireActiveAccountingRound;
use App\Models\DataSource;
use App\Models\DisclosureClearance;
use App\Models\DomainConcept;
use App\Models\ExchangeDataset;
use App\Models\Geography;
use App\Models\IndicatorContract;
use App\Models\NationalReportArtifact;
use App\Models\NationalReportTemplate;
use App\Models\ReportingPeriod;
use App\Models\ShaAccount;
use App\Models\SimulatorRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceDecision;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceMappingRule;
use App\Models\SourceOwner;
use App\Models\SourceOwnerType;
use App\Models\SourceSubmission;
use App\Models\StatisticalReleasePackage;
use App\Models\WarehouseDatasetVersion;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\GhedSubmissionPackageService;
use App\Services\IndicatorExplorerService;
use App\Services\MatrixTableService;
use App\Services\NationalReportLifecycleService;
use App\Services\NationalReportService;
use App\Services\PolicyBriefingService;
use App\Services\PolicyComparisonService;
use App\Services\PolicyDashboardService;
use App\Services\PresentationEvidenceService;
use App\Services\PresentationModuleService;
use App\Services\Processing\HaptHandoffExport;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::get('/setup', [InstallationController::class, 'create'])->name('installation.create');
Route::post('/setup', [InstallationController::class, 'store'])->name('installation.store');
Route::view('/', 'welcome')->middleware(EnsureInstanceConfigured::class);

Route::get('/policy-dashboard', fn (PolicyDashboardService $service) => view('pages.presentation.policy-dashboard', ['dashboard' => $service->dashboard(request()->user())]))->middleware([EnsureInstanceConfigured::class, 'presentation.module:executive-policy-dashboard'])->name('presentation.dashboard');
Route::get('/policy-dashboard/flow', fn (PolicyDashboardService $service) => view('pages.presentation.policy-flow', ['flow' => $service->flow(request()->user(), request()->string('focus')->toString() ?: null)]))->middleware([EnsureInstanceConfigured::class, 'presentation.module:executive-policy-dashboard'])->name('presentation.policy-flow');
Route::get('/policy-dashboard/compare', fn (PolicyComparisonService $service) => view('pages.presentation.policy-comparison', ['comparison' => $service->compare(request()->user(), request()->query())]))->middleware([EnsureInstanceConfigured::class, 'presentation.module:executive-policy-dashboard'])->name('presentation.policy-comparison');
Route::get('/policy-dashboard/briefing', fn (PolicyBriefingService $service) => $service->download(request()->user(), request()->query()))->middleware([EnsureInstanceConfigured::class, 'presentation.module:executive-policy-dashboard'])->name('presentation.policy-briefing');

Route::livewire('/matrices', 'pages::presentation.matrices.index')->middleware([EnsureInstanceConfigured::class, 'presentation.module:matrix-tables'])->name('presentation.matrices');
Route::get('/matrices/export', fn (MatrixTableService $service) => $service->export(request()->user(), request()->string('matrix')->toString() ?: 'hc_hp', request()->string('valuation')->toString() ?: 'local', request()->string('release')->toString() ?: null, max(1, request()->integer('depth', 99)), request()->string('disease')->toString() ?: null))->middleware([EnsureInstanceConfigured::class, 'presentation.module:matrix-tables'])->name('presentation.matrices.export');

Route::livewire('/data-explorer', 'pages::presentation.explorer.index')->middleware([EnsureInstanceConfigured::class, 'presentation.module:indicator-explorer'])->name('presentation.explorer');
Route::get('/data-explorer/export', fn (IndicatorExplorerService $service) => $service->export(request()->user(), request()->query()))->middleware([EnsureInstanceConfigured::class, 'presentation.module:indicator-explorer'])->name('presentation.explorer.export');

Route::get('/reports', function (PresentationModuleService $service, PresentationEvidenceService $evidenceService, NationalReportLifecycleService $lifecycle) {
    $manager = request()->user();

    return view('pages.presentation.reports', ['module' => $service->definitions()[PresentationModule::NationalReports->value], 'evidence' => $evidenceService->resolve($manager, PresentationModule::NationalReports), 'artifacts' => $lifecycle->published(), 'workflow' => $manager?->can('view:national-report-history') ? $lifecycle->workflow($manager) : [], 'history' => $manager?->can('view:national-report-history') ? $lifecycle->history($manager) : []]);
})->middleware([EnsureInstanceConfigured::class, 'presentation.module:national-reports'])->name('presentation.reports');
Route::post('/reports/generate', fn (NationalReportService $service) => redirect()->route('presentation.reports')->with('report', $service->generate(request()->user())))->middleware([EnsureInstanceConfigured::class, 'auth:sanctum', 'verified', EnsureCountryScope::class, 'presentation.module:national-reports', 'can:generate:national-reports'])->name('presentation.reports.generate');
Route::post('/reports/{artifact}/submit-review', fn (NationalReportLifecycleService $service, NationalReportArtifact $artifact) => redirect()->route('presentation.reports')->with('report', $service->submitForReview(request()->user(), $artifact)))->middleware([EnsureInstanceConfigured::class, 'auth:sanctum', 'verified', EnsureCountryScope::class, 'presentation.module:national-reports', 'can:submit:national-reports-for-review'])->name('presentation.reports.submit-review');
Route::post('/reports/{artifact}/publish', fn (NationalReportLifecycleService $service, NationalReportArtifact $artifact) => redirect()->route('presentation.reports')->with('report', $service->publish(request()->user(), $artifact)))->middleware([EnsureInstanceConfigured::class, 'auth:sanctum', 'verified', EnsureCountryScope::class, 'presentation.module:national-reports', 'can:publish:national-reports'])->name('presentation.reports.publish');
Route::post('/reports/{artifact}/withdraw', fn (NationalReportLifecycleService $service, NationalReportArtifact $artifact) => redirect()->route('presentation.reports')->with('report', $service->withdraw(request()->user(), $artifact, (string) request()->input('reason'))))->middleware([EnsureInstanceConfigured::class, 'auth:sanctum', 'verified', EnsureCountryScope::class, 'presentation.module:national-reports', 'can:withdraw:national-reports'])->name('presentation.reports.withdraw');
Route::get('/reports/{artifact}/download', fn (NationalReportLifecycleService $service, int $artifact) => $service->download(request()->user(), $artifact))->middleware([EnsureInstanceConfigured::class, 'presentation.module:national-reports'])->name('presentation.reports.download');

Route::middleware([
    EnsureInstanceConfigured::class,
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    EnsureCountryScope::class,
    PersistAccountingRound::class,
])->group(function () {
    Route::livewire('/dashboard', 'pages::dashboard.index')->name('dashboard');

    Route::view('/design-system', 'design-system')->name('design-system');
    Route::get('/applications/nha/dashboard', [NhaAccountController::class, 'dashboard'])
        ->can('viewAny', ShaAccount::class)->name('applications.nha.dashboard');
    Route::get('/applications/nha/tables', [NhaAccountController::class, 'tables'])
        ->can('viewAny', ShaAccount::class)->name('applications.nha.tables');
    Route::get('/applications/nha/accounts/{account}/csv', [NhaAccountController::class, 'csv'])
        ->can('viewAny', ShaAccount::class)->name('applications.nha.account.csv');
    Route::get('/applications/nha/accounts/{account}/pdf', [NhaAccountController::class, 'pdf'])
        ->can('viewAny', ShaAccount::class)->name('applications.nha.account.pdf');
    Route::get('/applications/nha/report', NhaWorkingReportController::class)
        ->can('view:exchange-datasets')->name('applications.nha.report');
    Route::get('/applications/nha/inventory', NhaInputInventoryController::class)
        ->can('view:exchange-datasets')->name('applications.nha.inventory');
    Route::get('/applications/nha/report/{dataset}/csv', [NhaWorkingReportController::class, 'csv'])
        ->can('export:exchange-datasets')->name('applications.nha.report.csv');
    Route::get('/applications/nha/report/{dataset}/pdf', [NhaWorkingReportController::class, 'pdf'])
        ->can('export:exchange-datasets')->name('applications.nha.report.pdf');

    Route::livewire('/data-lake/datasets', 'pages::warehouse.datasets.index')
        ->can('viewAny', SourceSubmission::class)->name('warehouse.datasets.index');
    Route::livewire('/data-lake/datasets/create', 'pages::warehouse.datasets.create')
        ->can('create', SourceSubmission::class)->name('warehouse.datasets.create');
    Route::livewire('/processing/workflows', 'pages::processing.workflows.index')->name('processing.workflows.index');
    Route::livewire('/processing/workflows/create', 'pages::processing.workflows.create')->can('manage:ingestion-pipelines')->name('processing.workflows.create');
    Route::livewire('/processing/workflows/mappings', 'pages::processing.workflows.mappings.index')->can('manage:ingestion-pipelines')->name('processing.workflows.mappings.index');
    Route::livewire('/processing/workflows/mappings/create', 'pages::processing.workflows.mappings.create')->can('manage:ingestion-pipelines')->name('processing.workflows.mappings.create');
    Route::livewire('/processing/workflows/{workflow}/run', 'pages::processing.workflows.start')->name('processing.workflows.start');
    Route::livewire('/processing/pipelines', 'pages::processing.pipelines.index')->name('processing.pipelines.index');
    Route::livewire('/processing/pass-through', 'pages::processing.pass-through.index')->name('processing.pass-through.index');
    Route::livewire('/processing/pass-through/runs/{run}', 'pages::processing.pass-through.index')->name('processing.pass-through.show');
    Route::livewire('/processing/tabular', 'pages::processing.tabular.index')->name('processing.tabular.index');
    Route::livewire('/processing/tabular/start', 'pages::processing.tabular.start')->name('processing.tabular.start');
    Route::livewire('/processing/tabular/runs/{run}', 'pages::processing.tabular.show')->name('processing.tabular.show');
    Route::livewire('/processing/geography', 'pages::processing.geography.index')->name('processing.geography.index');
    Route::livewire('/processing/geography/start', 'pages::processing.geography.start')->name('processing.geography.start');
    Route::livewire('/processing/geography/runs/{run}', 'pages::processing.geography.show')->name('processing.geography.show');
    Route::livewire('/processing/hapt', 'pages::processing.hapt.index')->name('processing.hapt.index');
    Route::livewire('/processing/hapt/start', 'pages::processing.hapt.start')->name('processing.hapt.start');
    Route::livewire('/processing/hapt/runs/{run}', 'pages::processing.hapt.show')->name('processing.hapt.show');
    Route::livewire('/processing/runs/{run}', 'pages::processing.workflows.show')->name('processing.runs.show');
    Route::livewire('/processing/runs/{run}/verify', 'pages::processing.workflows.verify')->name('processing.runs.verify');
    Route::livewire('/data-warehouse/datasets', 'pages::exchange.datasets.index')->name('exchange.datasets.index');
    Route::livewire('/data-warehouse/reviews', 'pages::exchange.reviews.index')->name('exchange.reviews.index');
    Route::livewire('/data-warehouse/reviews/{review}', 'pages::exchange.reviews.index')->name('exchange.reviews.show');
    Route::livewire('/data-warehouse/datasets/{dataset}', 'pages::exchange.datasets.show')->name('exchange.datasets.show');
    Route::livewire('/data-warehouse/datasets/{dataset}/relationships', 'pages::exchange.datasets.relationships.index')->name('exchange.datasets.relationships.index');
    Route::livewire('/data-warehouse/datasets/{dataset}/relationships/create', 'pages::exchange.datasets.relationships.create')->can('manage:ingestion-pipelines')->name('exchange.datasets.relationships.create');
    Route::get('/data-warehouse/datasets/{dataset}/export', fn (ExchangeDatasetService $service, ExchangeDataset $dataset) => $service->export(request()->user(), $dataset))->name('exchange.datasets.export');
    Route::get('/data-warehouse/datasets/{dataset}/hapt-export', fn (HaptHandoffExport $service, ExchangeDataset $dataset) => $service->download(request()->user(), $dataset))->name('exchange.datasets.hapt-export');
    Route::livewire('/data-lake/datasets/{version}', 'pages::warehouse.datasets.show')
        ->can('viewAny', SourceSubmission::class)->name('warehouse.datasets.show');
    Route::livewire('/data-lake/datasets/{corrects}/correction', 'pages::warehouse.datasets.correction')
        ->can('create', SourceSubmission::class)->name('warehouse.datasets.correction');
    Route::get('/data-lake/datasets/{version}/download', fn (WarehouseCollectionService $service, WarehouseDatasetVersion $version) => $service->download(request()->user(), $version))
        ->can('viewAny', SourceSubmission::class)->name('warehouse.datasets.download');

    $legacyRedirect = static function (string $name, array $parameters = []): RedirectResponse {
        $query = request()->server('QUERY_STRING');

        return new RedirectResponse(route($name, array_map(rawurlencode(...), $parameters)).(filled($query) ? '?'.$query : ''));
    };
    Route::get('/warehouse/datasets', fn () => $legacyRedirect('warehouse.datasets.index'));
    Route::get('/warehouse/datasets/create', fn () => $legacyRedirect('warehouse.datasets.create'));
    Route::get('/warehouse/datasets/{version}', fn (string $version) => $legacyRedirect('warehouse.datasets.show', ['version' => $version]));
    Route::get('/warehouse/datasets/{version}/download', fn (string $version) => $legacyRedirect('warehouse.datasets.download', ['version' => $version]));
    Route::get('/exchange/datasets', fn () => $legacyRedirect('exchange.datasets.index'));
    Route::get('/exchange/datasets/{dataset}', fn (string $dataset) => $legacyRedirect('exchange.datasets.show', ['dataset' => $dataset]));
    Route::get('/exchange/datasets/{dataset}/export', fn (string $dataset) => $legacyRedirect('exchange.datasets.export', ['dataset' => $dataset]));
    Route::get('/exchange/reviews', fn () => $legacyRedirect('exchange.reviews.index'));
    Route::get('/exchange/reviews/{review}', fn (string $review) => $legacyRedirect('exchange.reviews.show', ['review' => $review]));

    Route::view('/help/sha-2011-primer', 'pages.help.sha-2011-primer')
        ->name('help.sha-2011-primer');

    Route::view('/help/how-the-data-hub-works', 'pages.help.how-the-data-hub-works')
        ->name('help.how-the-data-hub-works');

    Route::livewire('/help/icha-codes', 'pages::help.icha-codes.index')
        ->name('help.icha-codes');

    Route::livewire('/workspace/sources', 'pages::data-ingestion.sources.submissions.index')
        ->can('viewAny', SourceSubmission::class)
        ->name('workspace.sources.index');

    Route::livewire('/workspace/sources/create', 'pages::data-ingestion.sources.submissions.index')
        ->can('create', SourceSubmission::class)
        ->name('workspace.sources.create');

    Route::livewire('/workspace/sources/decisions', 'pages::data-ingestion.sources.decisions.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('viewAny', SourceDecision::class)
        ->name('workspace.sources.decisions');

    Route::livewire('/workspace/sources/decisions/create', 'pages::data-ingestion.sources.decisions.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('create', SourceDecision::class)
        ->name('workspace.sources.decisions.create');

    Route::livewire('/workspace/sources/cross-walks', 'pages::data-ingestion.cross-walks.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('viewAny', SourceMappingRule::class)
        ->name('workspace.sources.crosswalks');

    Route::livewire('/workspace/sources/cross-walks/create', 'pages::data-ingestion.cross-walks.index')
        ->can('create', SourceMappingRule::class)
        ->name('workspace.sources.crosswalks.create');

    Route::livewire('/workspace/sources/cross-walks/mapping-workspace', 'pages::data-ingestion.cross-walks.index')
        ->defaults('crosswalkView', 'mapping-workspace')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('viewAny', SourceMappingRule::class);

    Route::livewire('/workspace/sources/cross-walks/mapping-history', 'pages::data-ingestion.cross-walks.index')
        ->defaults('crosswalkView', 'mapping-history')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('viewAny', SourceMappingRule::class);

    Route::livewire('/workspace/sources/cross-walks/{crosswalkView}', 'pages::data-ingestion.cross-walks.index')
        ->where('crosswalkView', 'mapping-workspace|rules|mapping-history')
        ->can('viewAny', SourceMappingRule::class)
        ->name('workspace.sources.crosswalks.view');

    Route::livewire('/workspace/statistical-accounts', 'pages::health-accounts.accounts.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('viewAny', ShaAccount::class)
        ->name('workspace.sha.accounts');

    Route::livewire('/workspace/statistical-accounts/rounds', 'pages::health-accounts.rounds.index')
        ->can('manage:accounting-rounds')
        ->name('workspace.sha.rounds');

    Route::livewire('/workspace/statistical-accounts/create', 'pages::health-accounts.accounts.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('create', ShaAccount::class)
        ->name('workspace.sha.accounts.create');

    Route::livewire('/workspace/statistical-accounts/{shaView}', 'pages::health-accounts.accounts.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->where('shaView', 'sha-accounts|account-releases|reconciliation-checks|balancing-adjustments')
        ->can('viewAny', ShaAccount::class)
        ->name('workspace.sha.accounts.view');

    Route::livewire('/workspace/indicators', 'pages::analytics.indicators.contracts.index')
        ->can('viewAny', IndicatorContract::class)
        ->name('workspace.analytics.indicators');

    Route::livewire('/workspace/indicators/contracts/create', 'pages::analytics.indicators.contracts.index')
        ->can('create', IndicatorContract::class)
        ->name('workspace.analytics.indicators.contracts.create');

    Route::livewire('/workspace/indicators/references/create', 'pages::analytics.indicators.contracts.index')
        ->can('registerReferenceInput', IndicatorContract::class)
        ->name('workspace.analytics.indicators.references.create');

    Route::livewire('/workspace/indicators/derived-results', 'pages::analytics.indicators.contracts.index')
        ->defaults('indicatorView', 'derived-results')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('viewAny', IndicatorContract::class);

    Route::livewire('/workspace/indicators/{indicatorView}', 'pages::analytics.indicators.contracts.index')
        ->where('indicatorView', 'catalogue|contracts|reference-inputs|review-queue|approved-contracts|domain-gaps|derived-results')
        ->can('viewAny', IndicatorContract::class)
        ->name('workspace.analytics.indicators.view');

    Route::livewire('/workspace/releases', 'pages::analytics.releases.packages.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('viewAny', StatisticalReleasePackage::class)
        ->name('workspace.releases.index');

    Route::livewire('/workspace/releases/create', 'pages::analytics.releases.packages.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('create', StatisticalReleasePackage::class)
        ->name('workspace.releases.create');

    Route::livewire('/workspace/releases/{package}/outputs', 'pages::analytics.releases.outputs.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->can('viewAny', StatisticalReleasePackage::class)
        ->name('workspace.release-outputs.package');

    Route::livewire('/workspace/releases/{releaseView}', 'pages::analytics.releases.packages.index')
        ->middleware(RequireActiveAccountingRound::class)
        ->where('releaseView', 'catalogue|draft-packages|review-queue|current-package|release-manifests')
        ->can('viewAny', StatisticalReleasePackage::class)
        ->name('workspace.releases.view');

    Route::livewire('/workspace/governance/disclosure-clearances', 'pages::governance.disclosure-clearances.index')
        ->can('viewAny', DisclosureClearance::class)
        ->name('workspace.governance.disclosure-clearances');

    Route::livewire('/workspace/governance/approvals/{approvalView?}', 'pages::governance.approvals.index')
        ->where('approvalView', 'awaiting|submitted|completed|cancelled')
        ->can('view:approval-inbox')
        ->name('workspace.governance.approvals');

    Route::livewire('/workspace/governance/audit', 'pages::governance.audit.index')
        ->can('view:governance-audit')
        ->name('workspace.governance.audit');

    Route::livewire('/workspace/simulator', 'pages::simulator.index')
        ->can('viewAny', SimulatorRun::class)
        ->name('workspace.simulator.index');

    Route::livewire('/workspace/simulator/runs/create', 'pages::simulator.index')
        ->can('create', SimulatorRun::class)
        ->name('workspace.simulator.runs.create');
    Route::livewire('/workspace/simulator/{simulatorView}', 'pages::simulator.index')
        ->where('simulatorView', 'baselines|runs|status|results')
        ->can('viewAny', SimulatorRun::class)
        ->name('workspace.simulator.view');

    Route::livewire('/administration/roles/create', 'pages::governance.access.roles.catalogue')
        ->can('manage:roles')
        ->name('administration.roles.create');

    Route::livewire('/administration/roles/{role}/edit', 'pages::governance.access.roles.catalogue')
        ->can('manage:roles')
        ->name('administration.roles.edit');

    Route::livewire('/administration/roles', 'pages::governance.access.roles.catalogue')
        ->can('manage:roles')
        ->name('administration.roles');

    Route::livewire('/administration/presentation-modules', 'pages::administration.presentation-modules.index')
        ->can('manage:presentation-modules')
        ->name('administration.presentation-modules');

    Route::livewire('/administration/presentation-modules/featured-packages', 'pages::administration.presentation-modules.featured-packages.index')
        ->can('manage:presentation-modules')
        ->name('administration.presentation-modules.featured-packages');

    Route::livewire('/administration/presentation-modules/dashboard-kpis', 'pages::administration.presentation-modules.dashboard-kpis.index')
        ->can('manage:presentation-modules')
        ->name('administration.presentation-modules.dashboard-kpis');

    Route::livewire('/administration/report-templates', 'pages::administration.report-templates.index')
        ->can('manage:national-report-templates')
        ->name('administration.report-templates');
    Route::livewire('/administration/ghed-export-profiles', 'pages::administration.ghed-export-profiles.index')
        ->can('manage:ghed-export-profiles')
        ->name('administration.ghed-export-profiles');
    Route::post('/administration/ghed-submissions/generate', fn (GhedSubmissionPackageService $service) => redirect()->route('administration.ghed-export-profiles')->with('ghed_package', $service->generate(request()->user())))->can('export:ghed-submissions')->name('administration.ghed-submissions.generate');
    Route::get('/administration/ghed-submissions/{package}/download', fn (GhedSubmissionPackageService $service, int $package) => $service->download(request()->user(), $package))->can('export:ghed-submissions')->name('administration.ghed-submissions.download');
    Route::get('/administration/report-templates/{template}/preview', fn (NationalReportService $service, NationalReportTemplate $template) => $service->preview(request()->user(), $template))
        ->can('manage:national-report-templates')
        ->name('administration.report-templates.preview');

    Route::livewire('/administration/sdmx-mapping-profiles', 'pages::administration.sdmx-mapping-profiles.index')
        ->can('manage:sdmx-mapping-profiles')
        ->name('administration.sdmx-mapping-profiles');

    Route::livewire('/administration/roles/assign', 'pages::governance.access.roles.index')
        ->can('manage:roles')
        ->name('administration.roles.assign');

    Route::livewire('/administration/users', 'pages::governance.access.users.index')
        ->can('manage:roles')
        ->name('administration.users');

    Route::livewire('/administration/users/create', 'pages::governance.access.users.index')
        ->can('manage:roles')
        ->name('administration.users.create');

    Route::livewire('/administration/authorization', 'pages::governance.access.authorization.index')
        ->can('manage:roles')
        ->name('administration.authorization');

    Route::livewire('/administration/data-providers', 'pages::administration.data-providers.index')
        ->can('viewAny', SourceOwner::class)
        ->name('administration.data-providers');

    Route::livewire('/administration/data-sources', 'pages::administration.data-sources.index')
        ->can('viewAny', DataSource::class)
        ->name('administration.data-sources');

    Route::livewire('/administration/data-provider-types', 'pages::administration.data-provider-types.index')
        ->can('viewAny', SourceOwnerType::class)
        ->name('administration.data-provider-types');

    Route::livewire('/administration/domain-concepts', 'pages::administration.domain-concepts.index')
        ->can('viewAny', DomainConcept::class)
        ->name('administration.domain-concepts');

    Route::livewire('/administration/reporting-periods', 'pages::administration.reporting-periods.index')
        ->can('viewAny', ReportingPeriod::class)
        ->name('administration.reporting-periods');

    Route::livewire('/administration/geographies', 'pages::administration.geographies.index')
        ->can('viewAny', Geography::class)
        ->name('administration.geographies');

    Route::livewire('/administration/authorization-grants', 'pages::administration.authorization-grants.index')
        ->can('viewAny', SourceAuthorizationGrant::class)
        ->name('administration.authorization-grants');

    Route::livewire('/administration/authorization-grants/create', 'pages::administration.authorization-grants.index')
        ->can('create', SourceAuthorizationGrant::class)
        ->name('administration.authorization-grants.create');

    Route::livewire('/administration/ingestion-pipelines', 'pages::administration.ingestion-pipelines.index')
        ->can('viewAny', SourceIngestionPipeline::class)
        ->name('administration.ingestion-pipelines');

    Route::livewire('/administration/ingestion-pipelines/create', 'pages::administration.ingestion-pipelines.index')
        ->can('create', SourceIngestionPipeline::class)
        ->name('administration.ingestion-pipelines.create');

    Route::livewire('/administration/ingestion-pipelines/{pipeline}', 'pages::administration.ingestion-pipelines.index')
        ->can('view', 'pipeline')
        ->name('administration.ingestion-pipelines.show');

});

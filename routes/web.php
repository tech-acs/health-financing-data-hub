<?php

use App\Http\Controllers\DashboardController;
use App\Http\Middleware\EnsureEthiopiaScope;
use App\Models\DataSource;
use App\Models\DisclosureClearance;
use App\Models\IndicatorContract;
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
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    EnsureEthiopiaScope::class,
])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::view('/design-system', 'design-system')->name('design-system');

    Route::livewire('/workspace/sources', 'pages::data-ingestion.sources.submissions.index')
        ->can('viewAny', SourceSubmission::class)
        ->name('workspace.sources.index');

    Route::livewire('/workspace/sources/create', 'pages::data-ingestion.sources.submissions.index')
        ->can('create', SourceSubmission::class)
        ->name('workspace.sources.create');

    Route::livewire('/workspace/sources/decisions', 'pages::data-ingestion.sources.decisions.index')
        ->can('viewAny', SourceDecision::class)
        ->name('workspace.sources.decisions');

    Route::livewire('/workspace/sources/decisions/create', 'pages::data-ingestion.sources.decisions.index')
        ->can('create', SourceDecision::class)
        ->name('workspace.sources.decisions.create');

    Route::livewire('/workspace/sources/cross-walks', 'pages::data-ingestion.cross-walks.index')
        ->can('viewAny', SourceMappingRule::class)
        ->name('workspace.sources.crosswalks');

    Route::livewire('/workspace/sources/cross-walks/create', 'pages::data-ingestion.cross-walks.index')
        ->can('create', SourceMappingRule::class)
        ->name('workspace.sources.crosswalks.create');

    Route::livewire('/workspace/sources/cross-walks/{crosswalkView}', 'pages::data-ingestion.cross-walks.index')
        ->where('crosswalkView', 'mapping-workspace|rules|mapping-history')
        ->can('viewAny', SourceMappingRule::class)
        ->name('workspace.sources.crosswalks.view');

    Route::livewire('/workspace/statistical-accounts', 'pages::health-accounts.accounts.index')
        ->can('viewAny', ShaAccount::class)
        ->name('workspace.sha.accounts');

    Route::livewire('/workspace/statistical-accounts/create', 'pages::health-accounts.accounts.index')
        ->can('create', ShaAccount::class)
        ->name('workspace.sha.accounts.create');

    Route::livewire('/workspace/statistical-accounts/{shaView}', 'pages::health-accounts.accounts.index')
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

    Route::livewire('/workspace/indicators/{indicatorView}', 'pages::analytics.indicators.contracts.index')
        ->where('indicatorView', 'catalogue|contracts|reference-inputs|review-queue|approved-contracts|domain-gaps|derived-results')
        ->can('viewAny', IndicatorContract::class)
        ->name('workspace.analytics.indicators.view');

    Route::livewire('/workspace/releases', 'pages::analytics.releases.packages.index')
        ->can('viewAny', StatisticalReleasePackage::class)
        ->name('workspace.releases.index');

    Route::livewire('/workspace/releases/create', 'pages::analytics.releases.packages.index')
        ->can('create', StatisticalReleasePackage::class)
        ->name('workspace.releases.create');

    Route::livewire('/workspace/releases/{releaseView}', 'pages::analytics.releases.packages.index')
        ->where('releaseView', 'catalogue|draft-packages|review-queue|current-package|release-manifests')
        ->can('viewAny', StatisticalReleasePackage::class)
        ->name('workspace.releases.view');

    Route::livewire('/workspace/governance/disclosure-clearances', 'pages::governance.disclosure-clearances.index')
        ->can('viewAny', DisclosureClearance::class)
        ->name('workspace.governance.disclosure-clearances');

    Route::livewire('/workspace/governance/approvals/{approvalView?}', 'pages::governance.approvals.index')
        ->where('approvalView', 'awaiting|submitted|completed|cancelled')
        ->can('view approval inbox')
        ->name('workspace.governance.approvals');

    Route::livewire('/workspace/governance/audit', 'pages::governance.audit.index')
        ->can('view governance audit')
        ->name('workspace.governance.audit');

    Route::livewire('/workspace/scorecard', 'pages::analytics.scorecard.index')->name('workspace.scorecard.index');
    Route::livewire('/workspace/scorecard/{scorecardView}', 'pages::analytics.scorecard.index')
        ->where('scorecardView', 'published|review|working|history')
        ->name('workspace.scorecard.view');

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

    Route::livewire('/administration/roles', 'pages::governance.access.roles.catalogue')
        ->can('manage roles')
        ->name('administration.roles');

    Route::livewire('/administration/roles/assign', 'pages::governance.access.roles.index')
        ->can('manage roles')
        ->name('administration.roles.assign');

    Route::livewire('/administration/authorization', 'pages::governance.access.authorization.index')
        ->can('manage roles')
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

    Route::livewire('/administration/authorization-grants', 'pages::administration.authorization-grants.index')
        ->can('viewAny', SourceAuthorizationGrant::class)
        ->name('administration.authorization-grants');

    Route::livewire('/administration/authorization-grants/create', 'pages::administration.authorization-grants.index')
        ->can('create', SourceAuthorizationGrant::class)
        ->name('administration.authorization-grants.create');

    Route::livewire('/administration/ingestion-pipelines', 'pages::administration.ingestion-pipelines.index')
        ->can('viewAny', SourceIngestionPipeline::class)
        ->name('administration.ingestion-pipelines');

});

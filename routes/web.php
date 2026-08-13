<?php

use App\Http\Middleware\EnsureEthiopiaScope;
use App\Models\DisclosureClearance;
use App\Models\IndicatorContract;
use App\Models\ShaAccount;
use App\Models\SimulatorRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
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
    Route::view('/dashboard', 'dashboard')->name('dashboard');

    Route::view('/design-system', 'design-system')->name('design-system');

    Route::view('/sources', 'sources.index')
        ->can('viewAny', SourceSubmission::class)
        ->name('sources.index');

    Route::view('/sources/authorization', 'sources.authorization')
        ->can('viewAny', SourceAuthorizationGrant::class)
        ->name('sources.authorization');

    Route::view('/sources/decisions', 'sources.decisions')
        ->can('viewAny', SourceDecision::class)
        ->name('sources.decisions');

    Route::view('/sources/cross-walks', 'sources.cross-walks')
        ->can('viewAny', SourceMappingRule::class)
        ->name('sources.crosswalks');

    Route::view('/sources/cross-walks/{crosswalkView}', 'sources.cross-walks')
        ->where('crosswalkView', 'mapping-workspace|review-queue|approved-mappings|retired-mappings|mapping-history')
        ->can('viewAny', SourceMappingRule::class)
        ->name('sources.crosswalks.view');

    Route::view('/workspace/statistical-accounts', 'accounts.statistical-accounts')
        ->can('viewAny', ShaAccount::class)
        ->name('sha.accounts');

    Route::view('/workspace/statistical-accounts/{shaView}', 'accounts.statistical-accounts')
        ->where('shaView', 'sha-accounts|account-releases|reconciliation-checks|balancing-adjustments|methodological-notes')
        ->can('viewAny', ShaAccount::class)
        ->name('sha.accounts.view');

    Route::view('/workspace/indicators', 'analytics.indicators')
        ->can('viewAny', IndicatorContract::class)
        ->name('analytics.indicators');

    Route::view('/workspace/indicators/{indicatorView}', 'analytics.indicators')
        ->where('indicatorView', 'catalogue|contracts|reference-inputs|review-queue|approved-contracts|domain-gaps|derived-results')
        ->can('viewAny', IndicatorContract::class)
        ->name('analytics.indicators.view');

    Route::view('/workspace/releases', 'releases.statistical-releases')
        ->can('viewAny', StatisticalReleasePackage::class)
        ->name('releases.index');

    Route::view('/workspace/releases/{releaseView}', 'releases.statistical-releases')
        ->where('releaseView', 'catalogue|draft-packages|review-queue|current-package|release-manifests')
        ->can('viewAny', StatisticalReleasePackage::class)
        ->name('releases.view');

    Route::view('/workspace/governance/disclosure-clearances', 'governance.disclosure-clearances')
        ->can('viewAny', DisclosureClearance::class)
        ->name('governance.disclosure-clearances');

    Route::view('/workspace/scorecard', 'scorecard.index')->name('scorecard.index');
    Route::view('/workspace/scorecard/{scorecardView}', 'scorecard.index')
        ->where('scorecardView', 'published|review|working|history')
        ->name('scorecard.view');

    Route::view('/workspace/simulator', 'simulator.index')
        ->can('viewAny', SimulatorRun::class)
        ->name('simulator.index');
    Route::view('/workspace/simulator/{simulatorView}', 'simulator.index')
        ->where('simulatorView', 'baselines|runs|status|results')
        ->can('viewAny', SimulatorRun::class)
        ->name('simulator.view');

    Route::view('/administration/roles', 'administration.roles')
        ->can('manage roles')
        ->name('administration.roles');

    Route::get('/workspace/{section}', function (string $section) {
        return view('placeholder', ['title' => str($section)->replace('-', ' ')->title()]);
    })->where('section', 'scorecard|statistical-accounts|indicators|cross-walks|releases|governance|simulator|administration')->name('hub.placeholder');
});

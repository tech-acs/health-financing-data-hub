<?php

use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\AuthorizationEvent;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\PresentationModuleFeature;
use App\Models\PresentationModuleSetting;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\PolicyComparisonService;
use App\Services\PolicyDashboardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function policyDashboardFixture(): array
{
    $administrator = User::factory()->administrator()->create();
    PresentationModuleSetting::query()->where('module', PresentationModule::ExecutivePolicyDashboard)->update(['access_level' => PresentationAccessLevel::Authenticated]);
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'version' => 'release-v5', 'reference_periods' => ['2023', '2024']]);
    $indicator = DerivedIndicator::factory()->create(['code' => 'OOP_CHE', 'period' => '2024', 'geography' => 'national', 'display_value' => 14.2]);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved, 'period' => '2024', 'geography' => 'national']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null]);
    foreach (['CURRENT' => 80, 'CAPITAL' => 20] as $type => $value) {
        ShaAccountRow::factory()->withCoordinates(['FS' => 'FS.1', 'HF' => 'HF.1', 'HP' => 'HP.1', 'HC' => 'HC.1'])->create(['sha_account_id' => $account->id, 'expenditure_type' => $type, 'value' => $value]);
    }
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::ExecutivePolicyDashboard, 'statistical_release_package_id' => $package->id]);
    DisclosureClearance::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'output_id' => $account->id, 'audience' => 'public', 'decision' => 'CLEARED']);

    return [$administrator, $package, $indicator];
}

test('the policy dashboard returns governed KPI, fund flow, heatmap, and trend data', function () {
    [$administrator, $package, $indicator] = policyDashboardFixture();
    $result = app(PolicyDashboardService::class)->dashboard($administrator);

    expect($result->available)->toBeTrue()
        ->and($result->release->version)->toBe($package->version)
        ->and($result->kpi['code'])->toBe($indicator->code)
        ->and($result->fundFlow['FS.1']['HF.1']['HP.1']['HC.1'])->toBe('100.00')
        ->and($result->heatmap['HC.1']['HP.1'])->toBe('100.00')
        ->and($result->trend['2024']['CURRENT'])->toBe('80.00')
        ->and($result->trend['2024']['CAPITAL'])->toBe('20.00');
});

test('the policy dashboard does not imply zero when governed evidence is missing', function () {
    $administrator = User::factory()->administrator()->create();

    expect(app(PolicyDashboardService::class)->dashboard($administrator)->available)->toBeFalse();
});

test('the policy dashboard falls back to a release reference period', function () {
    [$administrator, $package] = policyDashboardFixture();
    DB::table('statistical_release_packages')->where('id', $package->id)->update(['reference_periods' => json_encode([]), 'reference_period' => '2024']);

    expect(app(PolicyDashboardService::class)->dashboard($administrator)->available)->toBeTrue();
});

test('the policy flow exposes exact paths, shares, release identity, and incomplete rows', function () {
    [$administrator, $package] = policyDashboardFixture();
    ShaAccountRow::factory()->withCoordinates(['HF' => 'HF.2', 'HP' => 'HP.2', 'HC' => 'HC.2'])->create(['sha_account_id' => ReleasePackageItem::query()->where('output_type', 'sha_account')->value('sha_account_id'), 'expenditure_type' => 'CURRENT', 'value' => 40]);

    $result = app(PolicyDashboardService::class)->flow($administrator, 'FS.1');

    expect($result->available)->toBeTrue()
        ->and($result->release->version)->toBe($package->version)
        ->and($result->rows[0]['path'])->toBe('FS.1 > HF.1 > HP.1 > HC.1')
        ->and($result->rows[0]['value'])->toBe('100.00')
        ->and($result->rows[0]['share'])->toBe('100.00')
        ->and($result->incompleteFlows)->toBe(1)
        ->and($result->incompleteFlowDetails[0]['fs'])->toBeNull();
});

test('focused policy flow shares use the focused denominator', function () {
    [$administrator] = policyDashboardFixture();
    $accountId = ReleasePackageItem::query()->where('output_type', 'sha_account')->value('sha_account_id');
    ShaAccountRow::factory()->withCoordinates(['FS' => 'FS.2', 'HF' => 'HF.1', 'HP' => 'HP.1', 'HC' => 'HC.1'])->create(['sha_account_id' => $accountId, 'expenditure_type' => 'CURRENT', 'value' => 40]);

    $result = app(PolicyDashboardService::class)->flow($administrator, 'FS.1');

    expect($result->rows[0]['share'])->toBe('100.00');
});

test('policy flow rounds fractional shares instead of failing', function () {
    [$administrator] = policyDashboardFixture();
    $accountId = ReleasePackageItem::query()->where('output_type', 'sha_account')->value('sha_account_id');
    ShaAccountRow::factory()->withCoordinates(['FS' => 'FS.2', 'HF' => 'HF.1', 'HP' => 'HP.1', 'HC' => 'HC.1'])->create(['sha_account_id' => $accountId, 'expenditure_type' => 'CURRENT', 'value' => 40]);

    $result = app(PolicyDashboardService::class)->flow($administrator);

    expect($result->rows[0]['share'])->toBe('71.43');
});

test('the policy flow page provides an equivalent accessible table', function () {
    [$administrator] = policyDashboardFixture();

    $this->actingAs($administrator)
        ->get(route('presentation.policy-flow'))
        ->assertOk()
        ->assertSee('Accessible flow table')
        ->assertSee('Flow paths')
        ->assertSee('FS.1')
        ->assertSee('100.00%')
        ->assertSee('Exact released values');
});

test('policy comparison returns release-stamped observations and applies URL filters', function () {
    [$administrator, $package, $indicator] = policyDashboardFixture();
    $secondIndicator = DerivedIndicator::factory()->create([
        'indicator_contract_id' => $indicator->indicator_contract_id,
        'code' => 'OOP_CHE_REGION',
        'period' => '2023',
        'geography' => 'international',
        'display_value' => 18.5,
    ]);
    ReleasePackageItem::factory()->create([
        'statistical_release_package_id' => $package->id,
        'output_type' => 'derived_indicator',
        'derived_indicator_id' => $secondIndicator->id,
        'output_code' => $secondIndicator->code,
        'output_version' => 'derived-v2',
        'sha_account_id' => null,
    ]);

    $service = app(PolicyComparisonService::class);
    $all = $service->compare($administrator);
    $filtered = $service->compare($administrator, ['periods' => ['2023'], 'geographies' => ['international']]);

    expect($all->available)->toBeTrue()
        ->and($all->rows)->toHaveCount(2)
        ->and($all->rows[0]['release'])->toBe($package->version)
        ->and($filtered->rows)->toHaveCount(1)
        ->and($filtered->rows[0]['code'])->toBe($secondIndicator->code);
});

test('policy comparison page preserves selected context in its briefing link', function () {
    [$administrator] = policyDashboardFixture();

    $this->actingAs($administrator)
        ->get(route('presentation.policy-comparison', ['periods' => ['2024'], 'geographies' => ['national']]))
        ->assertOk()
        ->assertSee('periods%5B0%5D=2024', false)
        ->assertSee('geographies%5B0%5D=national', false)
        ->assertSee('Comparable evidence');
});

test('policy comparison does not expose evidence when the dashboard has no featured package', function () {
    $administrator = User::factory()->administrator()->create();

    expect(app(PolicyComparisonService::class)->compare($administrator)->available)->toBeFalse();
});

test('the policy dashboard excludes non-approved or out-of-period SHA accounts', function () {
    [$administrator, $package] = policyDashboardFixture();
    $account = ShaAccount::query()->firstOrFail();
    $account->update(['status' => ShaAccountStatus::Draft]);

    expect(app(PolicyDashboardService::class)->dashboard($administrator)->available)->toBeFalse();

    $account->update(['status' => ShaAccountStatus::Approved, 'period' => '2020']);

    expect(app(PolicyDashboardService::class)->dashboard($administrator)->available)->toBeFalse();
});

test('administrators can curate ordered dashboard KPIs with editorial target context', function () {
    [$administrator, $package, $firstIndicator] = policyDashboardFixture();
    $secondIndicator = DerivedIndicator::factory()->create(['indicator_contract_id' => $firstIndicator->indicator_contract_id, 'code' => 'CHE_TOTAL', 'result_version' => 'derived-v2', 'period' => '2024', 'geography' => 'national', 'display_value' => 100]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $secondIndicator->id, 'output_code' => 'CHE_TOTAL', 'output_version' => 'derived-v2', 'sha_account_id' => null]);

    app(PolicyDashboardService::class)->saveDashboardKpis($administrator, [
        ['package_id' => $package->id, 'indicator_id' => $secondIndicator->id, 'position' => 0, 'editorial_label' => 'Total CHE', 'editorial_explanation' => 'Total current health expenditure.', 'target' => 120, 'warning_threshold' => 110, 'target_scope' => 'national'],
        ['package_id' => $package->id, 'indicator_id' => $firstIndicator->id, 'position' => 1, 'editorial_label' => 'Household burden', 'editorial_explanation' => 'Out-of-pocket burden.', 'target' => 15, 'warning_threshold' => 14, 'target_scope' => 'national'],
    ]);

    $result = app(PolicyDashboardService::class)->dashboard($administrator);

    expect($result->kpis)->toHaveCount(2)
        ->and($result->kpis[0]['code'])->toBe('CHE_TOTAL')
        ->and($result->kpis[0]['editorial_label'])->toBe('Total CHE')
        ->and($result->kpis[0]['target'])->toBe('120.00')
        ->and($result->kpis[0]['target_scope'])->toBe('national')
        ->and($result->kpis[0]['status'])->toBe('Within target')
        ->and($result->kpis[1]['code'])->toBe('OOP_CHE')
        ->and(AuthorizationEvent::query()->where('event_type', 'dashboard_kpis_updated')->where('actor_user_id', $administrator->id)->exists())->toBeTrue();
});

test('dashboard KPI curation rejects indicators outside the selected release', function () {
    [$administrator, $package] = policyDashboardFixture();
    $indicator = DerivedIndicator::factory()->create(['indicator_contract_id' => DerivedIndicator::query()->where('code', 'OOP_CHE')->value('indicator_contract_id'), 'code' => 'UNFEATURED', 'result_version' => 'derived-v2', 'period' => '2024', 'geography' => 'national']);

    expect(fn () => app(PolicyDashboardService::class)->saveDashboardKpis($administrator, [['package_id' => $package->id, 'indicator_id' => $indicator->id, 'position' => 0]]))
        ->toThrow(ValidationException::class);
});

test('dashboard target comparisons explain incompatible target scope', function () {
    [$administrator, $package, $indicator] = policyDashboardFixture();

    app(PolicyDashboardService::class)->saveDashboardKpis($administrator, [['package_id' => $package->id, 'indicator_id' => $indicator->id, 'position' => 0, 'target' => 15, 'target_scope' => 'international']]);

    expect(app(PolicyDashboardService::class)->dashboard($administrator)->kpis[0]['status'])->toBe('Unavailable: Target scope does not match indicator geography.');
});

test('dashboard can render a curated KPI without requiring the legacy OOP code', function () {
    [$administrator, $package] = policyDashboardFixture();
    $indicator = DerivedIndicator::factory()->create(['indicator_contract_id' => DerivedIndicator::query()->where('code', 'OOP_CHE')->value('indicator_contract_id'), 'code' => 'CHE_TOTAL', 'result_version' => 'derived-v2', 'period' => '2024', 'geography' => 'national']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'output_code' => 'CHE_TOTAL', 'output_version' => 'derived-v2', 'sha_account_id' => null]);
    PresentationModuleSetting::query()->where('module', PresentationModule::ExecutivePolicyDashboard)->update(['featured_indicator_id' => $indicator->id]);

    expect(app(PolicyDashboardService::class)->dashboard($administrator)->available)->toBeTrue();
});

test('dashboard KPI curation requires scoped targets and unique positions', function () {
    [$administrator, $package, $indicator] = policyDashboardFixture();

    expect(fn () => app(PolicyDashboardService::class)->saveDashboardKpis($administrator, [['package_id' => $package->id, 'indicator_id' => $indicator->id, 'position' => 0, 'target' => 15]]))
        ->toThrow(ValidationException::class);

    expect(fn () => app(PolicyDashboardService::class)->saveDashboardKpis($administrator, [
        ['package_id' => $package->id, 'indicator_id' => $indicator->id, 'position' => 0],
        ['package_id' => $package->id, 'indicator_id' => $indicator->id, 'position' => 0],
    ]))->toThrow(ValidationException::class);
});

test('dashboard KPI curation is executable through the administration component', function () {
    [$administrator, $package, $indicator] = policyDashboardFixture();

    Livewire::actingAs($administrator)
        ->test('pages::administration.presentation-modules.dashboard-kpis.index')
        ->set('selectedDashboardKpiIds', [(string) $indicator->id])
        ->set('dashboardKpiConfigurations.'.$indicator->id, ['package_id' => $package->id, 'position' => 0, 'editorial_label' => 'Household burden', 'editorial_explanation' => 'Out-of-pocket burden.', 'target' => 15, 'warning_threshold' => 14, 'target_scope' => 'national'])
        ->call('save')
        ->assertHasNoErrors();
});

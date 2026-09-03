<?php

use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\PresentationModuleFeature;
use App\Models\PresentationModuleSetting;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\PolicyDashboardService;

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
        ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'fs' => 'FS.1', 'hf' => 'HF.1', 'hp' => 'HP.1', 'hc' => 'HC.1', 'expenditure_type' => $type, 'value' => $value]);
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

test('the policy flow exposes exact paths, shares, release identity, and incomplete rows', function () {
    [$administrator, $package] = policyDashboardFixture();
    ShaAccountRow::factory()->create(['sha_account_id' => ReleasePackageItem::query()->where('output_type', 'sha_account')->value('sha_account_id'), 'fs' => null, 'hf' => 'HF.2', 'hp' => 'HP.2', 'hc' => 'HC.2', 'expenditure_type' => 'CURRENT', 'value' => 40]);

    $result = app(PolicyDashboardService::class)->flow($administrator, 'FS.1');

    expect($result->available)->toBeTrue()
        ->and($result->release->version)->toBe($package->version)
        ->and($result->rows[0]['path'])->toBe('FS.1 > HF.1 > HP.1 > HC.1')
        ->and($result->rows[0]['value'])->toBe('100.00')
        ->and($result->rows[0]['share'])->toBe('100.00')
        ->and($result->incompleteFlows)->toBe(1)
        ->and($result->incompleteFlowDetails[0]['fs'])->toBeNull();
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

test('the policy dashboard excludes non-approved or out-of-period SHA accounts', function () {
    [$administrator, $package] = policyDashboardFixture();
    $account = ShaAccount::query()->firstOrFail();
    $account->update(['status' => ShaAccountStatus::Draft]);

    expect(app(PolicyDashboardService::class)->dashboard($administrator)->available)->toBeFalse();

    $account->update(['status' => ShaAccountStatus::Approved, 'period' => '2020']);

    expect(app(PolicyDashboardService::class)->dashboard($administrator)->available)->toBeFalse();
});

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
use App\Services\NationalReportService;
use Illuminate\Support\Facades\Storage;

function nationalReportFixture(): array
{
    $administrator = User::factory()->administrator()->create();
    PresentationModuleSetting::query()->where('module', PresentationModule::ExecutivePolicyDashboard)->update(['access_level' => PresentationAccessLevel::Authenticated]);
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'version' => 'release-v6']);
    $indicator = DerivedIndicator::factory()->create(['code' => 'OOP_CHE']);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null]);
    ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'fs' => 'FS.1', 'hf' => 'HF.1', 'hp' => 'HP.1', 'hc' => 'HC.1', 'expenditure_type' => 'CURRENT', 'value' => 100]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::ExecutivePolicyDashboard, 'statistical_release_package_id' => $package->id]);
    DisclosureClearance::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'output_id' => $account->id, 'audience' => 'public', 'decision' => 'CLEARED']);

    return [$administrator, $package];
}

test('an authorized report manager generates an immutable national PDF artifact', function () {
    [$administrator, $package] = nationalReportFixture();
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::MatrixTables, 'statistical_release_package_id' => $package->id]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::NationalReports, 'statistical_release_package_id' => $package->id]);
    Storage::fake('local');

    $artifact = app(NationalReportService::class)->generate($administrator);

    expect($artifact->status)->toBe('GENERATED')
        ->and($artifact->checksum)->toHaveLength(64)
        ->and($artifact->release_manifest)->toBeArray()
        ->and(Storage::disk('local')->exists($artifact->storage_identity))->toBeTrue();
});

test('a failed report generation records a safe failure artifact', function () {
    Storage::fake('local');
    $administrator = User::factory()->administrator()->create();

    $artifact = app(NationalReportService::class)->generate($administrator);

    expect($artifact->status)->toBe('FAILED')
        ->and($artifact->failure_reason)->toBe('Report generation failed safely.');
});

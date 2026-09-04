<?php

use App\Enums\DisclosureClearanceDecision;
use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\PresentationEvidenceService;
use App\Services\PresentationModuleService;
use Illuminate\Validation\ValidationException;

test('an administrator can feature only an approved current package from the configured country', function () {
    $administrator = User::factory()->administrator()->create();
    $eligible = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Approved,
        'is_current' => true,
    ]);
    $draft = StatisticalReleasePackage::factory()->create(['version' => 'release-v2']);
    $foreign = StatisticalReleasePackage::factory()->create(['version' => 'release-v3', 'country_code' => 'UGA', 'is_current' => true, 'status' => StatisticalReleasePackageStatus::Approved]);

    app(PresentationEvidenceService::class)->feature(
        $administrator,
        PresentationModule::ExecutivePolicyDashboard,
        [$eligible->id],
    );

    expect(PresentationModuleFeature::query()->pluck('statistical_release_package_id')->all())
        ->toBe([$eligible->id]);

    expect(fn () => app(PresentationEvidenceService::class)->feature(
        $administrator,
        PresentationModule::ExecutivePolicyDashboard,
        [$draft->id],
    ))->toThrow(ValidationException::class);

    expect(fn () => app(PresentationEvidenceService::class)->feature(
        $administrator,
        PresentationModule::ExecutivePolicyDashboard,
        [$foreign->id],
    ))->toThrow(ValidationException::class);
});

test('evidence reports an explicit reason when no featured package is available', function () {
    $result = app(PresentationEvidenceService::class)->resolve(
        User::factory()->create(),
        PresentationModule::ExecutivePolicyDashboard,
    );

    expect($result->available)->toBeFalse()
        ->and($result->reason)->toBe('No featured evidence is available for this module.');
});

test('evidence resolves a selected featured release through the same audience rules', function () {
    $administrator = User::factory()->administrator()->create();
    $first = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'version' => 'release-v1']);
    $second = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'reference_period' => '2025', 'reference_periods' => ['2025'], 'version' => 'release-v2']);
    $account = ShaAccount::factory()->create();
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $second->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null]);
    DisclosureClearance::factory()->create(['statistical_release_package_id' => $second->id, 'output_type' => 'sha_account', 'output_id' => $account->id, 'audience' => 'public', 'decision' => DisclosureClearanceDecision::Cleared]);

    app(PresentationEvidenceService::class)->feature($administrator, PresentationModule::MatrixTables, [$first->id, $second->id]);

    $result = app(PresentationEvidenceService::class)->resolve(null, PresentationModule::MatrixTables, 'release-v2');

    expect($result->available)->toBeTrue()
        ->and($result->package?->version)->toBe('release-v2')
        ->and($result->packages)->toHaveCount(1);
});

test('public evidence excludes source-level outputs and uncleared restricted outputs', function () {
    $administrator = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Approved,
        'is_current' => true,
    ]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => null, 'derived_indicator_id' => null]);
    $indicator = DerivedIndicator::factory()->create(['is_restricted' => true]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);

    app(PresentationEvidenceService::class)->feature(
        $administrator,
        PresentationModule::ExecutivePolicyDashboard,
        [$package->id],
    );

    $result = app(PresentationEvidenceService::class)->resolve(
        null,
        PresentationModule::ExecutivePolicyDashboard,
    );

    expect($result->available)->toBeFalse()
        ->and($result->items)->toBeEmpty()
        ->and($result->package?->items)->toBeEmpty()
        ->and($result->unavailableReasons)->toContain('Source-level evidence is not available through public presentation modules.')
        ->and($result->unavailableReasons)->toContain('Restricted evidence has no valid disclosure clearance for this audience.');
});

test('superseded and withdrawn packages are not eligible evidence', function () {
    $administrator = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Superseded,
        'is_current' => false,
    ]);

    expect(fn () => app(PresentationEvidenceService::class)->feature(
        $administrator,
        PresentationModule::MatrixTables,
        [$package->id],
    ))->toThrow(ValidationException::class);

    $withdrawn = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Withdrawn,
        'is_current' => false,
        'version' => 'release-v2',
    ]);

    expect(fn () => app(PresentationEvidenceService::class)->feature(
        $administrator,
        PresentationModule::MatrixTables,
        [$withdrawn->id],
    ))->toThrow(ValidationException::class);
});

test('restricted evidence is returned for an authenticated audience with valid clearance', function () {
    $administrator = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Approved,
        'is_current' => true,
        'version' => 'release-v2',
    ]);
    $indicator = DerivedIndicator::factory()->create(['is_restricted' => true]);
    $item = ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    DisclosureClearance::factory()->create([
        'statistical_release_package_id' => $package->id,
        'output_id' => $item->derived_indicator_id,
        'audience' => 'private',
        'decision' => DisclosureClearanceDecision::Cleared,
    ]);
    $setting = app(PresentationModuleService::class)->setting(PresentationModule::ExecutivePolicyDashboard);
    $setting->update(['access_level' => PresentationAccessLevel::Authenticated]);
    app(PresentationEvidenceService::class)->feature($administrator, PresentationModule::ExecutivePolicyDashboard, [$package->id]);

    $result = app(PresentationEvidenceService::class)->resolve($administrator, PresentationModule::ExecutivePolicyDashboard);

    expect($result->available)->toBeTrue()
        ->and($result->items)->toHaveCount(1)
        ->and($result->unavailableReasons)->toBeEmpty();
});

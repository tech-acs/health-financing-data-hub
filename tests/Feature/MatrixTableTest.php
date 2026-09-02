<?php

use App\Enums\PresentationModule;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DisclosureClearance;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\MatrixTableService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

function featuredMatrixPackage(): StatisticalReleasePackage
{
    $package = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Approved,
        'is_current' => true,
    ]);
    $account = ShaAccount::factory()->create([
        'status' => ShaAccountStatus::Approved,
        'period' => '2024',
        'geography' => 'national',
    ]);
    ReleasePackageItem::factory()->create([
        'statistical_release_package_id' => $package->id,
        'output_type' => 'sha_account',
        'sha_account_id' => $account->id,
        'derived_indicator_id' => null,
    ]);
    ShaAccountRow::factory()->create([
        'sha_account_id' => $account->id,
        'hc' => 'HC.1',
        'hp' => 'HP.1',
        'value' => 12.5,
        'value_type' => ShaValueType::Reported,
        'coverage_status' => ShaCoverageStatus::Complete,
    ]);
    ShaAccountRow::factory()->create([
        'sha_account_id' => $account->id,
        'hc' => 'HC.1',
        'hp' => 'HP.1',
        'value' => 7.5,
        'value_type' => ShaValueType::Estimated,
        'coverage_status' => ShaCoverageStatus::Complete,
    ]);
    PresentationModuleFeature::factory()->create([
        'module' => PresentationModule::MatrixTables,
        'statistical_release_package_id' => $package->id,
    ]);
    DisclosureClearance::factory()->create([
        'statistical_release_package_id' => $package->id,
        'output_type' => 'sha_account',
        'output_id' => $account->id,
        'audience' => 'public',
        'decision' => 'CLEARED',
    ]);

    return $package;
}

test('the public matrix aggregates released HC by HP values without exposing source rows', function () {
    featuredMatrixPackage();

    $result = app(MatrixTableService::class)->grid(null);

    expect($result->available)->toBeTrue()
        ->and($result->cells['HC.1']['HP.1']['value'])->toBe('20.00')
        ->and($result->cells['HC.1']['HP.1']['value_type'])->toBe('MIXED')
        ->and($result->cells['HC.1']['HP.1']['coverage'])->toBe('COMPLETE')
        ->and($result->cells['HC.1']['HP.1'])->not->toHaveKey('source_rows');
});

test('the matrix shares the presentation release decision and reports unavailable evidence', function () {
    $administrator = User::factory()->administrator()->create();

    $result = app(MatrixTableService::class)->grid($administrator);

    expect($result->available)->toBeFalse()
        ->and($result->reason)->toBe('No featured evidence is available for this module.');
});

test('matrix export uses the same unavailable result as the page', function () {
    expect(fn () => app(MatrixTableService::class)->export(null))
        ->toThrow(NotFoundHttpException::class);
});

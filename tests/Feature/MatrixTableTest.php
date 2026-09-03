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
use App\Services\PresentationModuleService;
use Livewire\Livewire;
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

test('standard matrix views aggregate the same released rows on each axis', function () {
    featuredMatrixPackage();
    $rows = ShaAccountRow::query()->get();
    $rows->each(fn (ShaAccountRow $row) => $row->update(['hf' => 'HF.1', 'fs' => 'FS.1']));

    $service = app(MatrixTableService::class);

    expect($service->grid(null, 'hp_hf')->cells['HP.1']['HF.1']['value'])->toBe('20.00')
        ->and($service->grid(null, 'hc_hf')->cells['HC.1']['HF.1']['value'])->toBe('20.00')
        ->and($service->grid(null, 'fs_hf')->cells['FS.1']['HF.1']['value'])->toBe('20.00')
        ->and($service->grid(null, 'fs_hf')->rowLabel)->toBe('Scheme revenue')
        ->and($service->grid(null, 'fs_hf')->columnLabel)->toBe('Health financing agent');
});

test('matrix view configuration persists administrator choices', function () {
    $administrator = User::factory()->administrator()->create();
    $setting = app(PresentationModuleService::class)->setting(PresentationModule::MatrixTables);

    $setting->update(['matrix_views' => ['hc_hp' => true, 'hp_hf' => false, 'hc_hf' => true, 'fs_hf' => false]]);

    expect($setting->fresh()->matrix_views)->toBe(['hc_hp' => true, 'hp_hf' => false, 'hc_hf' => true, 'fs_hf' => false]);
});

test('administrators can disable an individual matrix view from presentation settings', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.presentation-modules.index')
        ->set('matrixViews.hp_hf', false)
        ->call('save')
        ->assertHasNoErrors();

    expect(app(PresentationModuleService::class)->matrixViews()['hp_hf'])->toBeFalse();
});

test('matrix preserves null coordinate breakdowns and audits them as null rows', function () {
    $package = featuredMatrixPackage();
    $administrator = User::factory()->administrator()->create();
    $accountId = $package->items()->where('output_type', 'sha_account')->value('sha_account_id');
    ShaAccountRow::factory()->create(['sha_account_id' => $accountId, 'hc' => null, 'hp' => 'HP.2', 'value' => 3.25]);

    $service = app(MatrixTableService::class);
    $grid = $service->grid($administrator);
    $audit = $service->audit($administrator, 'UNAVAILABLE', 'HP.2');

    expect($grid->cells['UNAVAILABLE']['HP.2']['value'])->toBe('3.25')
        ->and($audit['coordinates']['hc'])->toBe('UNAVAILABLE')
        ->and($audit['value'])->toBe('3.25');
});

test('invalid matrix views are unavailable rather than server errors', function () {
    expect(fn () => app(MatrixTableService::class)->grid(null, 'unknown'))
        ->toThrow(NotFoundHttpException::class);
});

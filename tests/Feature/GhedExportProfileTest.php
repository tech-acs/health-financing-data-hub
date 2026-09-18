<?php

use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\GhedExportProfile;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\GhedExportProfileService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function ghedMapping(): array
{
    return [
        ['target' => 'A1', 'source' => 'HC', 'source_code' => 'HC.1', 'valuation' => 'LOCAL', 'unit' => 'ETB', 'period' => '2024'],
        ['target' => 'A2', 'source' => 'HP', 'source_code' => 'HP.1', 'valuation' => 'LOCAL', 'unit' => 'ETB', 'period' => '2024'],
        ['target' => 'TOTAL', 'source' => 'TOTAL', 'valuation' => 'LOCAL', 'unit' => 'ETB', 'period' => '2024', 'components' => ['A1', 'A2']],
    ];
}

function registerGhedProfile(User $administrator, array $overrides = []): GhedExportProfile
{
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null]);
    ShaAccountRow::factory()->withCoordinates(['FS' => 'FS.1', 'HF' => 'HF.1', 'HP' => 'HP.1', 'HC' => 'HC.1'])->create(['sha_account_id' => $account->id]);

    return app(GhedExportProfileService::class)->register($administrator, UploadedFile::fake()->create('ghed-questionnaire.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'), array_merge([
        'name' => 'WHO GHED questionnaire', 'version' => '2024-v1', 'source' => 'WHO GHED', 'edition' => '2024', 'effective_from' => '2024-01-01', 'effective_until' => '2024-12-31', 'statistical_release_package_id' => $package->id, 'sha_account_id' => $account->id, 'required_cells' => ['A1', 'A2', 'TOTAL'], 'mappings' => ghedMapping(),
    ], $overrides));
}

test('authorized administrators can open the GHED export profiles page', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/ghed-export-profiles')
        ->assertSuccessful()
        ->assertSee('Versioned GHED profiles');
});

test('an administrator can register a safe questionnaire and retain its checksum', function () {
    Storage::fake('local');
    $administrator = User::factory()->administrator()->create();

    $profile = registerGhedProfile($administrator);

    expect($profile->status)->toBe('DRAFT')
        ->and($profile->questionnaire_checksum)->toHaveLength(64)
        ->and(Storage::disk('local')->exists($profile->questionnaire_identity))->toBeTrue();
});

test('questionnaire upload rejects unsafe file types', function () {
    $administrator = User::factory()->administrator()->create();

    expect(fn () => app(GhedExportProfileService::class)->register($administrator, UploadedFile::fake()->create('payload.exe', 10, 'application/octet-stream'), [
        'name' => 'Unsafe', 'version' => 'v1', 'source' => 'WHO GHED', 'edition' => '2024', 'effective_from' => '2024-01-01', 'effective_until' => '2024-12-31', 'required_cells' => ['A1'], 'mappings' => [],
    ]))->toThrow(ValidationException::class);
});

test('users without the GHED profile permission cannot register profiles', function () {
    expect(fn () => app(GhedExportProfileService::class)->register(User::factory()->create(), UploadedFile::fake()->create('questionnaire.csv', 10, 'text/csv'), []))
        ->toThrow(AuthorizationException::class);
});

test('mapping validation reports missing cells, duplicates, unsupported units, periods, and totals', function () {
    $administrator = User::factory()->administrator()->create();
    $profile = registerGhedProfile($administrator, ['required_cells' => ['A1', 'MISSING', 'TOTAL'], 'mappings' => [
        ['target' => 'A1', 'source' => 'HC', 'source_code' => 'HC.1', 'valuation' => 'MONEY', 'unit' => 'BANANAS', 'period' => '2023'],
        ['target' => 'A1', 'source' => 'HP', 'source_code' => 'HP.1', 'valuation' => 'LOCAL', 'unit' => 'ETB', 'period' => '2024'],
        ['target' => 'TOTAL', 'source' => 'TOTAL', 'valuation' => 'LOCAL', 'unit' => 'ETB', 'period' => '2024', 'components' => ['UNKNOWN']],
    ]]);

    $errors = app(GhedExportProfileService::class)->validationErrors($profile);

    expect($errors)->toContain('Missing mapping for questionnaire cell MISSING.')
        ->toContain('Questionnaire cell A1 has duplicate mappings.')
        ->toContain('Mapping A1 uses unsupported unit BANANAS.')
        ->toContain('Mapping A1 uses unsupported valuation MONEY.')
        ->toContain('Mapping A1 uses period 2023 outside the effective period.')
        ->toContain('Total TOTAL references unresolved component UNKNOWN.');
});

test('only fully validated profiles can activate and active profiles are immutable', function () {
    $administrator = User::factory()->administrator()->create();
    $profile = registerGhedProfile($administrator);
    $service = app(GhedExportProfileService::class);

    $service->activate($administrator, $profile);

    expect($profile->fresh()->status)->toBe('ACTIVE')
        ->and(fn () => $profile->fresh()->update(['edition' => 'changed']))->toThrow(LogicException::class);
});

test('activation rejects an incomplete mapping profile', function () {
    $administrator = User::factory()->administrator()->create();
    $profile = registerGhedProfile($administrator, ['required_cells' => ['A1', 'MISSING']]);

    expect(fn () => app(GhedExportProfileService::class)->activate($administrator, $profile))
        ->toThrow(ValidationException::class);
});

test('replacing a GHED profile creates a new version and preserves the prior profile', function () {
    $administrator = User::factory()->administrator()->create();
    $service = app(GhedExportProfileService::class);
    $first = registerGhedProfile($administrator);
    $service->activate($administrator, $first);
    $second = $service->createVersion($administrator, $first, UploadedFile::fake()->create('ghed-questionnaire-v2.csv', 10, 'text/csv'), ['version' => '2025-v1', 'edition' => '2025']);

    expect($first->fresh()->version)->toBe('2024-v1')
        ->and($first->fresh()->status)->toBe('ACTIVE')
        ->and($second->version)->toBe('2025-v1')
        ->and($second->status)->toBe('DRAFT');
});

<?php

use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\GhedSubmissionPackage;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\GhedExportProfileService;
use App\Services\GhedSubmissionPackageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use ZipArchive;

function ghedSubmissionFixture(): array
{
    $administrator = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create(['version' => 'release-ghed-v1', 'dependency_manifest' => ['release' => 'release-ghed-v1'], 'quality_assessment' => ['status' => 'PASS', 'balance_status' => 'PASS'], 'status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved, 'period' => '2024']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'output_version' => $account->version, 'derived_indicator_id' => null]);
    ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'hc' => 'HC.1', 'value' => 125, 'expenditure_type' => 'CURRENT']);
    $profile = app(GhedExportProfileService::class)->register($administrator, UploadedFile::fake()->createWithContent('questionnaire.csv', "A1\n"), ['name' => 'GHED submission', 'version' => 'ghed-v1', 'source' => 'WHO GHED', 'edition' => '2024', 'effective_from' => '2024-01-01', 'effective_until' => '2024-12-31', 'statistical_release_package_id' => $package->id, 'sha_account_id' => $account->id, 'required_cells' => ['A1'], 'mappings' => [['target' => 'A1', 'source' => 'HC', 'source_code' => 'HC.1', 'valuation' => 'LOCAL', 'unit' => 'ETB', 'period' => '2024']]]);
    app(GhedExportProfileService::class)->activate($administrator, $profile);

    return [$administrator, $package, $profile];
}

test('generation creates a reproducible ZIP with metadata, mapping report, and checksums', function () {
    Storage::fake('local');
    [$administrator, $package, $profile] = ghedSubmissionFixture();

    $submission = app(GhedSubmissionPackageService::class)->generate($administrator, $profile->id, $package->id);
    $zip = new ZipArchive;
    expect($submission->status)->toBe('GENERATED')
        ->and($submission->checksum)->toHaveLength(64)
        ->and($zip->open(Storage::disk('local')->path($submission->storage_identity)))->toBeTrue();
    expect($zip->getFromName('ghed-questionnaire.csv'))->toContain('A1,125')
        ->and($zip->getFromName('source-questionnaire.csv'))->toContain('A1')
        ->and($zip->getFromName('mapping-report.json'))->toContain('released_sha_value')
        ->and($zip->getFromName('manifest.json'))->toContain('release-ghed-v1');
    $zip->close();
});

test('repeated generation from the same release and profile is reproducible', function () {
    Storage::fake('local');
    [$administrator, $package, $profile] = ghedSubmissionFixture();

    $first = app(GhedSubmissionPackageService::class)->generate($administrator, $profile->id, $package->id);
    $second = app(GhedSubmissionPackageService::class)->generate($administrator, $profile->id, $package->id);

    expect($second->checksum)->toBe($first->checksum);
});

test('generation blocks failed release quality without replacing prior packages', function () {
    Storage::fake('local');
    [$administrator, $package, $profile] = ghedSubmissionFixture();
    $package->status = StatisticalReleasePackageStatus::Approved;
    $package->setAttribute('quality_assessment', ['status' => 'FAIL']);
    $package->saveQuietly();

    expect(fn () => app(GhedSubmissionPackageService::class)->generate($administrator, $profile->id, $package->id))
        ->toThrow(ValidationException::class)
        ->and(GhedSubmissionPackage::query()->count())->toBe(0);
});

test('generated submission packages are immutable and authorization is country scoped', function () {
    Storage::fake('local');
    [$administrator, $package, $profile] = ghedSubmissionFixture();
    $submission = app(GhedSubmissionPackageService::class)->generate($administrator, $profile->id, $package->id);

    expect(fn () => $submission->update(['profile_version' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => app(GhedSubmissionPackageService::class)->generate(User::factory()->create(['country_code' => 'KEN']), $profile->id, $package->id))->toThrow(HttpException::class);
});

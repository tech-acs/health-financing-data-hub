<?php

use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\ExchangeDataset;
use App\Models\GhedSubmissionPackage;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\SourceAuthorizationGrant;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\GhedExportProfileService;
use App\Services\GhedSubmissionPackageService;
use App\Services\ReleaseOutputService;
use App\Services\SourceAuthorizationGrantService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
    ShaAccountRow::factory()->withCoordinates(['HC' => 'HC.1'])->create(['sha_account_id' => $account->id, 'value' => 125, 'expenditure_type' => 'CURRENT']);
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
        ->and($zip->getFromName('manifest.json'))->toContain('release-ghed-v1')
        ->and($zip->getFromName('manifest.json'))->toContain('manifest_checksum');
    $manifest = json_decode($zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    $manifestChecksum = $manifest['manifest_checksum'];
    unset($manifest['manifest_checksum']);
    expect($manifestChecksum)->toBe(hash('sha256', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)));
    $zip->close();
});

test('generation rejects an explicitly selected inactive profile', function () {
    Storage::fake('local');
    [$administrator, $package, $profile] = ghedSubmissionFixture();
    DB::table('ghed_export_profiles')->where('id', $profile->id)->update(['status' => 'RETIRED']);

    expect(fn () => app(GhedSubmissionPackageService::class)->generate($administrator, $profile->id, $package->id))
        ->toThrow(HttpException::class);
});

test('generation rejects a SHA account that is no longer approved', function () {
    Storage::fake('local');
    [$administrator, $package, $profile] = ghedSubmissionFixture();
    DB::table('sha_accounts')->where('id', $profile->sha_account_id)->update(['status' => 'DRAFT']);

    expect(fn () => app(GhedSubmissionPackageService::class)->generate($administrator, $profile->id, $package->id))
        ->toThrow(ValidationException::class);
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

test('previously generated exports stop serving data when a source grant expires naturally', function () {
    Storage::fake('local');
    [$administrator, $package, $profile] = ghedSubmissionFixture();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['reuse', 'export'], 'effective_until' => now()->addDay()]);
    $workflow = ProcessingWorkflow::create(['country_code' => config('health_financing.instance.country_code'), 'created_by_user_id' => $administrator->id, 'name' => 'Export input', 'version' => 1, 'inputs' => [], 'steps' => [], 'outputs' => []]);
    $run = ProcessingRun::create(['country_code' => config('health_financing.instance.country_code'), 'processing_workflow_id' => $workflow->id, 'executed_by_user_id' => $administrator->id, 'status' => 'SUCCEEDED', 'configuration' => [], 'inputs' => [], 'parameters' => [], 'processor_versions' => [], 'results' => [], 'findings' => []]);
    $dataset = ExchangeDataset::create(['country_code' => config('health_financing.instance.country_code'), 'processing_run_id' => $run->id, 'output_name' => 'approved', 'records' => [], 'metadata' => ['access_conditions' => [['grant_id' => $grant->id, 'scope' => ['concept' => 'budget', 'period' => '2024', 'geography' => 'national']]]]]);
    $profile->shaAccount->update(['source_lineage' => [['exchange_version_id' => $dataset->id]]]);
    $service = app(GhedSubmissionPackageService::class);
    $submission = $service->generate($administrator, $profile->id, $package->id);
    expect($submission->status)->toBe('GENERATED');
    expect(app(SourceAuthorizationGrantService::class)->impact($administrator, $grant)['ghed_submission'])->toContain($submission->id);

    $grant->update(['effective_until' => now()->subMinute()]);
    expect(fn () => app(ReleaseOutputService::class)->packageFor($administrator, $package->fresh()))->toThrow(HttpException::class);
    expect($package->fresh()->is_current)->toBeFalse()
        ->and($package->fresh()->affected_dependencies)->not->toBeEmpty();
    expect(fn () => $service->download($administrator, $submission->id))->toThrow(HttpException::class);
    expect(fn () => $service->generate($administrator, $profile->id, $package->id))->toThrow(ValidationException::class);
});

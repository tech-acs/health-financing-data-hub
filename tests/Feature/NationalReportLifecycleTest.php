<?php

use App\Enums\NationalReportArtifactStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DisclosureClearance;
use App\Models\NationalReportArtifact;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\NationalReportLifecycleService;
use App\Services\SourceAuthorizationGrantService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function reportLifecycleFixture(): array
{
    $creator = User::factory()->administrator()->create();
    $approver = User::factory()->administrator()->create();
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'assigned_by_user_id' => $creator->id, 'actions' => ['approve:report']]);
    $package = StatisticalReleasePackage::factory()->create(['version' => 'release-lifecycle-v1', 'dependency_manifest' => ['package_version' => 'release-lifecycle-v1'], 'status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $account = ShaAccount::factory()->create();
    $item = ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null]);
    DisclosureClearance::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'output_id' => $account->id, 'audience' => 'public', 'decision' => 'CLEARED']);
    PresentationModuleFeature::factory()->create(['module' => 'national-reports', 'statistical_release_package_id' => $package->id]);
    Storage::fake('local');
    $artifact = NationalReportArtifact::factory()->create(['created_by_user_id' => $creator->id, 'statistical_release_package_id' => $package->id, 'release_manifest' => ['package_version' => $package->version], 'checksum' => hash('sha256', 'pdf'), 'status' => NationalReportArtifactStatus::Draft]);
    Storage::disk('local')->put($artifact->storage_identity, 'pdf');

    return [$creator, $approver, $artifact, $package, $item];
}

test('a draft report moves through review and publication with immutable lifecycle history', function () {
    [$creator, $approver, $artifact] = reportLifecycleFixture();
    $service = app(NationalReportLifecycleService::class);

    $service->submitForReview($creator, $artifact);
    $published = $service->publish($approver, $artifact->refresh());

    expect($published->status)->toBe(NationalReportArtifactStatus::Published)
        ->and($published->lifecycleEvents)->toHaveCount(2)
        ->and($published->lifecycleEvents[1]->to_status)->toBe(NationalReportArtifactStatus::Published->value);
});

test('stale lifecycle actions are rejected and withdrawal records a reason', function () {
    [$creator, $approver, $artifact] = reportLifecycleFixture();
    $service = app(NationalReportLifecycleService::class);
    $service->submitForReview($creator, $artifact);

    expect(fn () => $service->submitForReview($creator, $artifact))->toThrow(ValidationException::class);
    $service->publish($approver, $artifact->refresh());
    $withdrawn = $service->withdraw($creator, $artifact->refresh(), 'Correction required.');

    expect($withdrawn->status)->toBe(NationalReportArtifactStatus::Withdrawn)
        ->and($withdrawn->lifecycleEvents()->where('to_status', NationalReportArtifactStatus::Withdrawn->value)->value('reason'))->toBe('Correction required.')
        ->and($service->published())->toBe([]);
});

test('history and downloads are country-scoped and published-only', function () {
    [$creator, $approver, $artifact] = reportLifecycleFixture();
    $service = app(NationalReportLifecycleService::class);
    $service->submitForReview($creator, $artifact);
    $service->publish($approver, $artifact->refresh());

    expect($service->history($creator))->toHaveCount(2)
        ->and($service->canDownload(null, $artifact->refresh()))->toBeTrue()
        ->and($service->canDownload(User::factory()->create(['country_code' => 'KEN']), $artifact->refresh()))->toBeFalse();
});

test('an expired historical source blocks a previously published report download', function () {
    [$creator, $approver, $artifact, $package, $item] = reportLifecycleFixture();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['transformation', 'export'], 'effective_until' => now()->addDay()]);
    $source = StagedSource::factory()->create(['source_authorization_grant_id' => $grant->id]);
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id, 'concept' => 'budget', 'period' => '2024', 'geography' => 'national']);
    $item->shaAccount->update(['source_lineage' => [['staged_source_id' => $source->staged_source_id, 'source_row_id' => $row->source_row_id]]]);
    $service = app(NationalReportLifecycleService::class);
    $service->submitForReview($creator, $artifact);
    $service->publish($approver, $artifact->refresh());
    expect($service->canDownload(null, $artifact->refresh()))->toBeTrue();
    expect(app(SourceAuthorizationGrantService::class)->impact($creator, $grant)['national_report'])->toContain($artifact->id);

    $grant->update(['effective_until' => now()->subMinute()]);
    expect($service->canDownload(null, $artifact->refresh()))->toBeFalse()
        ->and($service->published())->toBe([])
        ->and($package->fresh()->is_current)->toBeFalse();
    $this->get(route('presentation.reports.download', $artifact->id))->assertNotFound();
});

test('publishing a replacement supersedes the current report and links the replacement', function () {
    [$creator, $approver, $artifact, $package] = reportLifecycleFixture();
    $service = app(NationalReportLifecycleService::class);
    $service->submitForReview($creator, $artifact);
    $service->publish($approver, $artifact->refresh());
    $replacement = NationalReportArtifact::factory()->create(['created_by_user_id' => $creator->id, 'statistical_release_package_id' => $package->id, 'release_manifest' => ['package_version' => $package->version], 'checksum' => hash('sha256', 'replacement-pdf'), 'status' => NationalReportArtifactStatus::Draft]);
    Storage::disk('local')->put($replacement->storage_identity, 'replacement-pdf');

    $service->submitForReview($creator, $replacement);
    $service->publish($approver, $replacement->refresh());

    expect($artifact->refresh()->status)->toBe(NationalReportArtifactStatus::Superseded)
        ->and($artifact->lifecycleEvents()->where('to_status', NationalReportArtifactStatus::Superseded->value)->value('replacement_artifact_id'))->toBe($replacement->id);
});

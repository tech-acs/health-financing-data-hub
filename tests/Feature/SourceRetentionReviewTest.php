<?php

use App\Models\DerivedIndicator;
use App\Models\ExchangeDataset;
use App\Models\GhedExportProfile;
use App\Models\GhedSubmissionPackage;
use App\Models\NationalReportArtifact;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\ReferenceInput;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\SimulatorResult;
use App\Models\SimulatorRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceRow;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\SourceAuthorizationGrantService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

test('retention withdrawal quarantines material before review and purges isolated bytes without erasing audit identity', function () {
    Storage::fake(config('filesystems.default'));
    $administrator = User::factory()->administrator()->create();
    $analyst = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget', 'insurance'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['access', 'reuse', 'retention'],
    ]);
    $grant->authorizedUsers()->attach($analyst);
    $submission = SourceSubmission::factory()->create([
        'source_authorization_grant_id' => $grant->id, 'source_owner_id' => $grant->source_owner_id,
        'concepts' => ['budget'], 'file_path' => 'source-submissions/retained.csv',
    ]);
    $staged = StagedSource::factory()->create([
        'source_submission_id' => $submission->id, 'source_authorization_grant_id' => $grant->id,
        'source_owner_id' => $grant->source_owner_id, 'file_path' => 'staged-sources/retained.csv',
        'storage_disk' => config('filesystems.default'),
    ]);
    $row = SourceRow::factory()->create(['staged_source_id' => $staged->id, 'concept' => 'budget', 'period' => '2024', 'geography' => 'national']);
    Storage::put($submission->file_path, 'sensitive source bytes');
    Storage::put($staged->file_path, 'sensitive staged bytes');

    $service = app(SourceAuthorizationGrantService::class);
    expect(fn () => DB::table('source_submissions')->where('id', $submission->id)->update(['source_name' => 'Tampered']))->toThrow(QueryException::class);
    $withdrawal = $service->withdraw($administrator, $grant, [
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['retention'],
    ], 'Withdraw retention of budget material.');
    expect($withdrawal->retention_status)->toBe('PENDING_REVIEW')
        ->and(Storage::exists($submission->file_path))->toBeTrue()
        ->and(fn () => DB::table('source_submissions')->where('id', $submission->id)->update(['source_name' => 'Tampered']))->toThrow(QueryException::class)
        ->and(SourceRow::query()->whereKey($row->id)->exists())->toBeFalse()
        ->and(SourceRow::query()->withoutGlobalScope('retention')->whereKey($row->id)->exists())->toBeTrue()
        ->and(fn () => $service->authorize($analyst, ['grant_id' => $grant->id, 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operation' => 'access']))->toThrow(AuthorizationException::class)
        ->and($service->authorize($analyst, ['grant_id' => $grant->id, 'concept' => 'insurance', 'period' => '2024', 'geography' => 'national', 'operation' => 'access'])->id)->toBe($grant->id);
    expect(fn () => $service->reviewRetention($analyst, $withdrawal, 'purge', 'Isolated material confirmed.'))->toThrow(AuthorizationException::class);

    $service->reviewRetention($administrator, $withdrawal, 'purge', 'Confirmed these bytes belong only to the budget scope.');
    expect($withdrawal->fresh()->retention_status)->toBe('PURGED')
        ->and($withdrawal->fresh()->retention_reviewed_by_user_id)->toBe($administrator->id)
        ->and(Storage::exists('source-submissions/retained.csv'))->toBeFalse()
        ->and(Storage::exists('staged-sources/retained.csv'))->toBeFalse()
        ->and($submission->fresh()->payload_content)->toBeNull()
        ->and($staged->fresh()->payload_content)->toBeNull()
        ->and(SourceRow::query()->withoutGlobalScope('retention')->findOrFail($row->id)->raw_payload)->toBeNull()
        ->and(SourceRow::query()->withoutGlobalScope('retention')->findOrFail($row->id)->value)->toBeNull()
        ->and(SourceRow::query()->withoutGlobalScope('retention')->findOrFail($row->id)->source_label)->toBe('[purged]')
        ->and(SourceRow::query()->withoutGlobalScope('retention')->findOrFail($row->id)->source_row_id)->toBe($row->source_row_id);
});

test('mixed-scope originals remain quarantined and cannot be certified as purged', function () {
    Storage::fake(config('filesystems.default'));
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget', 'insurance'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['access', 'retention'],
    ]);
    SourceSubmission::factory()->create([
        'source_authorization_grant_id' => $grant->id, 'source_owner_id' => $grant->source_owner_id,
        'concepts' => ['budget', 'insurance'], 'file_path' => 'source-submissions/mixed.csv',
    ]);
    Storage::put('source-submissions/mixed.csv', 'mixed original');
    $service = app(SourceAuthorizationGrantService::class);
    $withdrawal = $service->withdraw($administrator, $grant, [
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['retention'],
    ], 'Withdraw retention for the budget records.');

    expect(fn () => $service->reviewRetention($administrator, $withdrawal, 'purge', 'This is a mixed original and must not be purged.'))->toThrow(ValidationException::class);
    $service->reviewRetention($administrator, $withdrawal, 'isolation_required', 'The original also contains insurance records; isolate before disposal.');
    expect($withdrawal->fresh()->retention_status)->toBe('ISOLATION_REQUIRED')
        ->and(Storage::exists('source-submissions/mixed.csv'))->toBeTrue()
        ->and($grant->fresh()->status->value)->toBe('ACTIVE');
});

test('review refuses to delete a file still referenced by a permitted source scope', function () {
    Storage::fake(config('filesystems.default'));
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget', 'insurance'],
        'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['access', 'retention']]);
    $affected = SourceSubmission::factory()->create(['source_authorization_grant_id' => $grant->id,
        'source_owner_id' => $grant->source_owner_id, 'concepts' => ['budget'], 'file_path' => 'source-submissions/shared.csv']);
    $unaffected = SourceSubmission::factory()->create(['source_authorization_grant_id' => $grant->id,
        'source_owner_id' => $grant->source_owner_id, 'concepts' => ['insurance'], 'file_path' => 'source-submissions/shared.csv']);
    Storage::put('source-submissions/shared.csv', 'still used by insurance');
    $service = app(SourceAuthorizationGrantService::class);
    $withdrawal = $service->withdraw($administrator, $grant, [
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['retention'],
    ], 'Source owner withdrew budget retention.');

    expect(fn () => $service->reviewRetention($administrator, $withdrawal, 'purge', 'The shared original must remain available to insurance.'))->toThrow(ValidationException::class);
    expect(Storage::exists('source-submissions/shared.csv'))->toBeTrue()
        ->and($affected->fresh()->file_path)->toBe('source-submissions/shared.csv')
        ->and($unaffected->fresh()->file_path)->toBe('source-submissions/shared.csv')
        ->and($withdrawal->fresh()->retention_status)->toBe('PENDING_REVIEW');
});

test('reviewed disposal removes admitted Exchange and application output material while retaining unaffected scopes and audit identity', function () {
    Storage::fake(config('filesystems.default'));
    Storage::fake('local');
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget', 'insurance'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['access', 'reuse', 'retention', 'export'],
    ]);
    $scope = ['concept' => 'budget', 'period' => '2024', 'geography' => 'national'];
    $workflow = ProcessingWorkflow::create(['country_code' => $grant->country_code, 'name' => 'Approved evidence', 'version' => 1,
        'created_by_user_id' => $administrator->id, 'inputs' => [], 'steps' => [], 'outputs' => [], 'exchange' => []]);
    $run = ProcessingRun::create(['country_code' => $grant->country_code, 'processing_workflow_id' => $workflow->id,
        'executed_by_user_id' => $administrator->id, 'status' => 'SUCCEEDED', 'configuration' => [], 'inputs' => [],
        'parameters' => [], 'processor_versions' => [], 'results' => ['values' => [125]], 'findings' => []]);
    $dataset = ExchangeDataset::create(['country_code' => $grant->country_code, 'processing_run_id' => $run->id,
        'output_name' => 'budget', 'metadata' => ['access_conditions' => [['grant_id' => $grant->id, 'scope' => $scope]]],
        'records' => [['data' => ['value' => '125.00']]]]);
    $account = ShaAccount::factory()->create(['source_lineage' => [['exchange_version_id' => $dataset->id, 'processing_provenance' => ['value' => 125]]], 'mapping_lineage' => ['value' => 125]]);
    $row = ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'canonical_sha_fact_id' => null, 'lineage' => ['value' => 125]]);
    $reference = ReferenceInput::factory()->create();
    $indicator = DerivedIndicator::factory()->create(['dependency_manifest' => [
        ['sha_account_id' => $account->id, 'lineage' => ['value' => 125]],
        ['sha_account_id' => null, 'reference_input_id' => $reference->id, 'lineage' => ['value' => $reference->value]],
    ], 'lineage' => ['value' => 125]]);
    $release = StatisticalReleasePackage::factory()->create(['status' => 'APPROVED', 'is_current' => true,
        'quality_assessment' => ['value' => 125], 'dependency_manifest' => [['type' => 'sha_account', 'id' => $account->id, 'lineage' => ['value' => 125]]]]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $release->id, 'output_type' => 'sha_account',
        'sha_account_id' => $account->id, 'derived_indicator_id' => null, 'output_code' => 'account']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $release->id,
        'derived_indicator_id' => $indicator->id, 'output_code' => 'indicator']);
    $profile = GhedExportProfile::factory()->create(['statistical_release_package_id' => $release->id, 'sha_account_id' => $account->id]);
    $ghed = GhedSubmissionPackage::factory()->create(['statistical_release_package_id' => $release->id, 'ghed_export_profile_id' => $profile->id,
        'mapping_report' => ['value' => 125], 'storage_identity' => 'ghed-submissions/affected.zip']);
    $report = NationalReportArtifact::factory()->create(['statistical_release_package_id' => $release->id,
        'template_snapshot' => ['value' => 125], 'storage_identity' => 'reports/affected.pdf']);
    $simulation = SimulatorRun::factory()->create(['statistical_release_package_id' => $release->id,
        'selected_cells' => [['value' => 125]]]);
    $result = SimulatorResult::factory()->create(['simulator_run_id' => $simulation->id]);
    Storage::disk('local')->put($ghed->storage_identity, 'GHED value 125');
    Storage::disk('local')->put($report->storage_identity, 'Report value 125');

    $otherGrant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['insurance'],
        'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['access', 'reuse']]);
    $otherRun = ProcessingRun::create(['country_code' => $grant->country_code, 'processing_workflow_id' => $workflow->id,
        'executed_by_user_id' => $administrator->id, 'status' => 'SUCCEEDED', 'configuration' => [], 'inputs' => [],
        'parameters' => [], 'processor_versions' => [], 'results' => ['values' => [99]], 'findings' => []]);
    $otherDataset = ExchangeDataset::create(['country_code' => $grant->country_code, 'processing_run_id' => $otherRun->id,
        'output_name' => 'insurance', 'metadata' => ['access_conditions' => [['grant_id' => $otherGrant->id,
            'scope' => ['concept' => 'insurance', 'period' => '2024', 'geography' => 'national']]]],
        'records' => [['data' => ['value' => 99]]]]);

    $service = app(SourceAuthorizationGrantService::class);
    $withdrawal = $service->withdraw($administrator, $grant, [...$scope, 'operations' => ['retention']], 'Withdraw stored budget evidence.');
    $impact = $service->impact($administrator, $grant, $scope);
    expect($impact['exchange'])->toBe([$dataset->id])->and($impact['sha_account'])->toBe([$account->id])
        ->and($impact['derived_indicator'])->toBe([$indicator->id])->and($impact['release'])->toBe([$release->id]);
    $service->reviewRetention($administrator, $withdrawal, 'purge', 'Verified that all derived outputs belong only to this source scope.');

    expect($withdrawal->fresh()->retention_status)->toBe('PURGED')
        ->and($dataset->fresh()->records)->toBe([])
        ->and($run->fresh()->results)->toBe([])
        ->and($row->fresh()->value)->toBeNull()
        ->and($indicator->fresh()->value)->toBeNull()
        ->and($indicator->fresh()->dependency_manifest[0])->not->toHaveKey('lineage')
        ->and($indicator->fresh()->dependency_manifest[1]['reference_input_id'])->toBe($reference->id)
        ->and($reference->fresh()->value)->toBe($reference->value)
        ->and($account->fresh()->source_lineage[0])->not->toHaveKey('processing_provenance')
        ->and($indicator->fresh()->unrounded_value)->toBeNull()
        ->and($release->fresh()->quality_assessment)->toBe([])
        ->and($release->fresh()->dependency_manifest[0])->not->toHaveKey('lineage')
        ->and($release->fresh()->is_current)->toBeFalse()
        ->and($ghed->fresh()->mapping_report)->toBe([])
        ->and($report->fresh()->template_snapshot)->toBe([])
        ->and($simulation->fresh()->selected_cells)->toBe([])
        ->and($result->fresh()->payload)->toBe([])
        ->and(Storage::disk('local')->exists('ghed-submissions/affected.zip'))->toBeFalse()
        ->and(Storage::disk('local')->exists('reports/affected.pdf'))->toBeFalse()
        ->and($otherDataset->fresh()->records[0]['data']['value'])->toBe(99)
        ->and($otherRun->fresh()->results['values'])->toBe([99]);
});

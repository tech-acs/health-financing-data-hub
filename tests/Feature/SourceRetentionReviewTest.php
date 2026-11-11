<?php

use App\Models\SourceAuthorizationGrant;
use App\Models\SourceRow;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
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

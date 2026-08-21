<?php

use App\Enums\SourceReplayStatus;
use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceReplay;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\SourceAuthorizationGrantService;
use App\Services\SourceReplayService;
use App\Services\SourceSubmissionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function stagedSourceGrantFor(User $submitter): SourceAuthorizationGrant
{
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => 'ACTIVE',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
        'operations' => ['access', 'staging', 'replay'],
        'concepts' => ['total_health_expenditure'],
        'periods' => ['2024'],
        'geographies' => ['national'],
    ]);
    $grant->authorizedUsers()->attach($submitter);

    return $grant;
}

function stagedSourceAttributes(SourceAuthorizationGrant $grant, string $provenance = 'https://example.test/staged-source'): array
{
    return [
        'channel' => SourceSubmissionChannel::ManualFallback->value,
        'grant_id' => $grant->id,
        'publisher' => 'Ministry of Health',
        'source_name' => 'Ethiopia health financing source',
        'source_system' => 'IFMIS',
        'concepts' => ['total_health_expenditure'],
        'period' => '2024',
        'period_type' => 'calendar_year',
        'geography' => 'national',
        'grain' => 'national_total',
        'format' => 'CSV',
        'units' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'vintage' => '2024 release',
        'extracted_at' => '2025-01-15 12:00:00',
        'contact' => 'health-financing@example.test',
        'provenance_uri' => $provenance,
        'payload' => "concept,source_code,source_label,value\ntotal_health_expenditure,MEDICINES,Hospital medicines,10000000\n",
    ];
}

test('valid submissions create immutable staged source artifacts with pinned versions', function () {
    $submitter = User::factory()->create();
    $grant = stagedSourceGrantFor($submitter);

    $submission = app(SourceSubmissionService::class)->create($submitter, stagedSourceAttributes($grant));
    $stagedSource = $submission->stagedSource;

    expect($submission->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($stagedSource)->toBeInstanceOf(StagedSource::class)
        ->and($stagedSource->source_submission_id)->toBe($submission->id)
        ->and($stagedSource->checksum)->toBe($submission->checksum)
        ->and($stagedSource->schema_version)->toBe('source-envelope-v1')
        ->and($stagedSource->adapter_name)->toBe('manual-envelope')
        ->and($stagedSource->validation_version)->toBe('source-validation-v1')
        ->and($stagedSource->authorization_snapshot['grant_id'])->toBe($grant->id)
        ->and($stagedSource->payload_manifest['submission_id'])->toBe($submission->submission_id);
});

test('quarantined submissions never create staged source artifacts', function () {
    $submitter = User::factory()->create();
    $grant = stagedSourceGrantFor($submitter);
    $attributes = stagedSourceAttributes($grant);
    $attributes['source_name'] = null;

    $submission = app(SourceSubmissionService::class)->create($submitter, $attributes);

    expect($submission->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and($submission->stagedSource)->toBeNull()
        ->and(StagedSource::query()->count())->toBe(0);
});

test('identical payload bytes with different provenance create distinct staged sources', function () {
    Storage::fake(config('filesystems.default'));
    $submitter = User::factory()->create();
    $grant = stagedSourceGrantFor($submitter);
    $service = app(SourceSubmissionService::class);
    $first = $service->create($submitter, [...stagedSourceAttributes($grant, 'https://example.test/first'), 'channel' => SourceSubmissionChannel::File->value], UploadedFile::fake()->createWithContent('source.csv', stagedSourceAttributes($grant)['payload']));
    $second = $service->create($submitter, [...stagedSourceAttributes($grant, 'https://example.test/second'), 'channel' => SourceSubmissionChannel::File->value], UploadedFile::fake()->createWithContent('source.csv', stagedSourceAttributes($grant)['payload']));

    expect($first->checksum)->toBe($second->checksum)
        ->and($first->stagedSource->id)->not->toBe($second->stagedSource->id)
        ->and($first->stagedSource->file_path)->not->toBe($first->file_path)
        ->and($first->stagedSource->byte_size)->toBeGreaterThan(0)
        ->and(StagedSource::query()->count())->toBe(2);
});

test('corrected submissions create linked staged source versions', function () {
    $submitter = User::factory()->create();
    $grant = stagedSourceGrantFor($submitter);
    $service = app(SourceSubmissionService::class);
    $invalid = stagedSourceAttributes($grant);
    $invalid['source_name'] = null;
    $quarantined = $service->create($submitter, $invalid);
    $corrected = $service->create($submitter, stagedSourceAttributes($grant) + ['corrects_submission_id' => $quarantined->id]);

    expect($corrected->stagedSource)->toBeInstanceOf(StagedSource::class)
        ->and($corrected->corrects_submission_id)->toBe($quarantined->id)
        ->and($corrected->stagedSource->correction_of_submission_id)->toBe($quarantined->id)
        ->and($corrected->stagedSource->payload_manifest['metadata']['corrects_submission_id'])->toBe($quarantined->id);
});

test('staged sources cannot be edited or deleted', function () {
    $submitter = User::factory()->create();
    $grant = stagedSourceGrantFor($submitter);
    $stagedSource = app(SourceSubmissionService::class)->create($submitter, stagedSourceAttributes($grant))->stagedSource;

    expect(fn () => $stagedSource->update(['adapter_version' => '2.0.0']))->toThrow(LogicException::class)
        ->and(fn () => $stagedSource->delete())->toThrow(LogicException::class);
});

test('replay requests pin staged versions and active authorization', function () {
    $submitter = User::factory()->create();
    $grant = stagedSourceGrantFor($submitter);
    $stagedSource = app(SourceSubmissionService::class)->create($submitter, stagedSourceAttributes($grant))->stagedSource;

    $replay = app(SourceReplayService::class)->request($submitter, $stagedSource);

    expect($replay->status)->toBe(SourceReplayStatus::Completed)
        ->and($replay->input_checksum)->toBe($stagedSource->checksum)
        ->and($replay->output_checksum)->toBe($stagedSource->checksum)
        ->and($replay->version_bundle['adapter_version'])->toBe($stagedSource->adapter_version)
        ->and($replay->version_bundle['cross_walk_version'])->toBe($stagedSource->cross_walk_version);
});

test('replay is blocked after authorization revocation while staged history remains', function () {
    $submitter = User::factory()->create();
    $grant = stagedSourceGrantFor($submitter);
    $stagedSource = app(SourceSubmissionService::class)->create($submitter, stagedSourceAttributes($grant))->stagedSource;
    $administrator = User::query()->whereHas('roles', fn ($query) => $query->where('name', 'instance-administrator'))->latest('id')->firstOrFail();

    app(SourceAuthorizationGrantService::class)->revoke($grant, $administrator, 'Source authorization withdrawn.');
    $replay = app(SourceReplayService::class)->request($submitter, $stagedSource);

    expect($replay->status)->toBe(SourceReplayStatus::Blocked)
        ->and($replay->blocked_reason)->not->toBeNull()
        ->and($stagedSource->fresh())->not->toBeNull()
        ->and(SourceReplay::query()->count())->toBe(1);
});

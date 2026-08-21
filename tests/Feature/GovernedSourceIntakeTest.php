<?php

declare(strict_types=1);

use App\Enums\SourceReplayStatus;
use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\CanonicalShaFact;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\User;
use App\Services\CrossWalkService;
use App\Services\SourceAuthorizationGrantService;
use App\Services\SourceReplayService;
use App\Services\SourceSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function governedIntakeGrant(User $submitter, User $analyst): SourceAuthorizationGrant
{
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE',
        'concepts' => ['total_health_expenditure'],
        'periods' => ['2024'],
        'geographies' => ['national'],
        'grains' => ['national_total'],
        'operations' => ['staging', 'transformation', 'replay'],
    ]);
    $grant->authorizedUsers()->attach([$submitter->id, $analyst->id]);

    return $grant;
}

function governedIntakeAttributes(SourceAuthorizationGrant $grant, SourceSubmissionChannel $channel, string $payload): array
{
    return [
        'channel' => $channel->value,
        'grant_id' => $grant->id,
        'publisher' => 'Ministry of Finance',
        'source_name' => 'Ethiopia IFMIS health expenditure export',
        'source_system' => 'IFMIS',
        'concepts' => ['total_health_expenditure'],
        'period' => '2024',
        'period_type' => 'calendar_year',
        'geography' => 'national',
        'grain' => 'national_total',
        'format' => $channel === SourceSubmissionChannel::File ? 'CSV' : 'JSON',
        'units' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'vintage' => '2024 release',
        'extracted_at' => '2025-01-15 12:00:00',
        'contact' => 'health-financing@example.test',
        'provenance_uri' => 'https://example.test/ifmis-governed-intake',
        'payload' => $payload,
    ];
}

test('an API result preserves exact bytes and emits traceable source rows', function () {
    $submitter = User::factory()->create();
    $analyst = User::factory()->instanceAdministrator()->create();
    $grant = governedIntakeGrant($submitter, $analyst);
    $payload = json_encode(['records' => [[
        'concept' => 'total_health_expenditure',
        'source_code' => 'MEDICINES',
        'source_label' => 'Hospital medicines',
        'value' => 10000000,
    ]]], JSON_THROW_ON_ERROR);

    $submission = app(SourceSubmissionService::class)->create(
        $submitter,
        governedIntakeAttributes($grant, SourceSubmissionChannel::Api, $payload),
    );
    $row = SourceRow::query()->sole();

    expect($submission->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($submission->checksum)->toBe(hash('sha256', $payload))
        ->and($submission->payload_content)->toBe($payload)
        ->and($submission->stagedSource->payload_content)->toBe($payload)
        ->and($row->staged_source_id)->toBe($submission->stagedSource->id)
        ->and($row->concept)->toBe('total_health_expenditure')
        ->and($row->payload_locator)->toBe('/records/0')
        ->and($row->value)->toBe('10000000.00000000')
        ->and($row->raw_payload['source_code'])->toBe('MEDICINES');
});

test('the authenticated API intake boundary returns governed submission identity', function () {
    $submitter = User::factory()->create();
    $analyst = User::factory()->instanceAdministrator()->create();
    $grant = governedIntakeGrant($submitter, $analyst);
    $payload = json_encode(['records' => [[
        'concept' => 'total_health_expenditure',
        'source_code' => 'MEDICINES',
        'source_label' => 'Hospital medicines',
        'value' => 10000000,
    ]]], JSON_THROW_ON_ERROR);
    $attributes = governedIntakeAttributes($grant, SourceSubmissionChannel::Api, $payload);
    unset($attributes['channel']);

    $this->actingAs($submitter)
        ->postJson('/api/v1/source-submissions', $attributes)
        ->assertCreated()
        ->assertJsonPath('data.country_code', 'ETH')
        ->assertJsonPath('data.channel', 'api')
        ->assertJsonPath('data.status', 'STAGED')
        ->assertJsonPath('data.checksum', hash('sha256', $payload));

    expect(SourceRow::query()->count())->toBe(1);
});

test('a preserved CSV payload emits source rows without manual value entry', function () {
    Storage::fake(config('filesystems.default'));
    $submitter = User::factory()->create();
    $analyst = User::factory()->instanceAdministrator()->create();
    $grant = governedIntakeGrant($submitter, $analyst);
    $payload = "concept,source_code,source_label,value\ntotal_health_expenditure,MEDICINES,Hospital medicines,10000000\n";
    $file = UploadedFile::fake()->createWithContent('ifmis.csv', $payload);

    $submission = app(SourceSubmissionService::class)->create(
        $submitter,
        governedIntakeAttributes($grant, SourceSubmissionChannel::File, ''),
        $file,
    );

    expect($submission->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($submission->stagedSource->rows)->toHaveCount(1)
        ->and($submission->stagedSource->rows->first()->payload_locator)->toBe('row:2');
});

test('missing payload and grain outside the grant are quarantined with actionable findings', function () {
    $submitter = User::factory()->create();
    $analyst = User::factory()->instanceAdministrator()->create();
    $grant = governedIntakeGrant($submitter, $analyst);
    $attributes = governedIntakeAttributes($grant, SourceSubmissionChannel::ManualFallback, '');
    $attributes['grain'] = 'facility';

    $submission = app(SourceSubmissionService::class)->create($submitter, $attributes);
    $findingCodes = collect($submission->findings)->pluck('code')->all();

    expect($submission->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and($findingCodes)->toContain('payload_missing', 'authorization_failed')
        ->and($submission->stagedSource)->toBeNull();
});

test('revoked transformation authorization blocks canonical facts while preserving staged rows', function () {
    $submitter = User::factory()->create();
    $analyst = User::factory()->instanceAdministrator()->create();
    $grant = governedIntakeGrant($submitter, $analyst);
    $payload = json_encode(['records' => [[
        'concept' => 'total_health_expenditure',
        'source_code' => 'MEDICINES',
        'source_label' => 'Hospital medicines',
        'value' => 10000000,
    ]]], JSON_THROW_ON_ERROR);
    $submission = app(SourceSubmissionService::class)->create(
        $submitter,
        governedIntakeAttributes($grant, SourceSubmissionChannel::Api, $payload),
    );
    SourceDecision::factory()->create([
        'status' => 'APPROVED',
        'selected_staged_source_id' => $submission->stagedSource->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'grain' => 'national_total',
    ]);
    $rule = SourceMappingRule::factory()->create([
        'source_system' => 'IFMIS',
        'source_code' => 'MEDICINES',
        'source_label' => 'Hospital medicines',
    ]);
    app(SourceAuthorizationGrantService::class)->revoke($grant, $analyst, 'Transformation permission withdrawn.');

    expect(fn () => app(CrossWalkService::class)->mapRow(SourceRow::query()->sole(), $rule, $analyst))
        ->toThrow(AuthorizationException::class)
        ->and(SourceRow::query()->count())->toBe(1)
        ->and(CanonicalShaFact::query()->count())->toBe(0);
});

test('replay executes the pinned parser and detects changed staged rows', function () {
    $submitter = User::factory()->create();
    $analyst = User::factory()->instanceAdministrator()->create();
    $grant = governedIntakeGrant($submitter, $analyst);
    $payload = json_encode(['records' => [[
        'concept' => 'total_health_expenditure',
        'source_code' => 'MEDICINES',
        'source_label' => 'Hospital medicines',
        'value' => 10000000,
    ]]], JSON_THROW_ON_ERROR);
    $submission = app(SourceSubmissionService::class)->create(
        $submitter,
        governedIntakeAttributes($grant, SourceSubmissionChannel::Api, $payload),
    );
    SourceRow::query()->delete();

    $replay = app(SourceReplayService::class)->request($submitter, $submission->stagedSource);

    expect($replay->status)->toBe(SourceReplayStatus::Failed)
        ->and($replay->failure_details)->toContain('no longer reproduces');
});

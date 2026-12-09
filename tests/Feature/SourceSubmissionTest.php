<?php

use App\Enums\SourceSubmissionStatus;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\Warehouse\SourceSubmissionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function activeGrantFor(User $submitter): SourceAuthorizationGrant
{
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => 'ACTIVE',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
        'operations' => ['access', 'staging'],
        'concepts' => ['total_health_expenditure'],
        'periods' => ['2024'],
        'geographies' => ['national'],
    ]);
    $grant->authorizedUsers()->attach($submitter);

    return $grant;
}

test('source datasets render the governed intake workspace', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/workspace/sources')
        ->assertSuccessful()
        ->assertSee('Data-submission intake workspace');
});

test('staged datasets expose the transform action', function () {
    $administrator = User::factory()->administrator()->create();
    StagedSource::factory()->create();

    Livewire::actingAs($administrator)
        ->test('pages::data-ingestion.sources.submissions.index')
        ->assertSee('Transform');
});

function submissionAttributes(SourceAuthorizationGrant $grant): array
{
    return [
        'data_source_id' => $grant->data_source_id,
        'grant_id' => $grant->id,
        'publisher' => 'Ministry of Health',
        'source_name' => 'Ethiopia IFMIS health expenditure export',
        'source_system' => 'IFMIS',
        'concepts' => ['total_health_expenditure'],
        'period' => '2024',
        'period_type' => 'calendar_year',
        'geography' => 'national',
        'format' => 'CSV',
        'units' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'vintage' => '2024 release',
        'extracted_at' => '2025-01-15 12:00:00',
        'contact' => 'health-financing@example.test',
        'provenance_uri' => 'https://example.test/ifmis',
        'payload' => "concept,source_code,source_label,value\ntotal_health_expenditure,MEDICINES,Hospital medicines,10000000\n",
    ];
}

test('an active grant without an active ingestion pipeline is quarantined', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $grant->dataSource->ingestionPipelines()->delete();

    $submission = app(SourceSubmissionService::class)->create($submitter, submissionAttributes($grant));

    expect($submission->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and($submission->findings)->toContainEqual([
            'code' => 'pipeline_missing',
            'field' => 'data_source_id',
            'message' => 'The selected data source has no active ingestion pipeline.',
            'severity' => 'error',
        ])
        ->and($submission->stagedSource)->toBeNull();
});

test('an authorized submitter can stage a file with its metadata envelope', function () {
    Storage::fake(config('filesystems.default'));
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $file = UploadedFile::fake()->createWithContent('ifmis.csv', submissionAttributes($grant)['payload']);

    $submission = app(SourceSubmissionService::class)->create($submitter, submissionAttributes($grant), $file);

    expect($submission->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($submission->source_authorization_grant_id)->toBe($grant->id)
        ->and($submission->submitted_by_user_id)->toBe($submitter->id)
        ->and($submission->checksum)->toHaveLength(64)
        ->and($submission->original_filename)->toBe('ifmis.csv');

    Storage::disk(config('filesystems.default'))->assertExists($submission->file_path);
});

test('an authorized submitter stores source identity from the selected data source and grant', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $service = app(SourceSubmissionService::class);

    $submission = $service->create($submitter, submissionAttributes($grant), UploadedFile::fake()->createWithContent('source.csv', submissionAttributes($grant)['payload']));

    expect($submission->source_name)->toBe($grant->dataSource->name)
        ->and($submission->source_system)->toBe($grant->dataSource->code)
        ->and($submission->publisher)->toBe($grant->sourceOwner->name)
        ->and($submission->contact)->toBe($grant->sourceOwner->contact);
});

test('source submission derives publisher from the authorized data provider', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $attributes = submissionAttributes($grant);
    unset($attributes['publisher']);

    $submission = app(SourceSubmissionService::class)->create($submitter, $attributes, UploadedFile::fake()->createWithContent('source.csv', $attributes['payload']));

    expect($submission->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($submission->publisher)->toBe($grant->sourceOwner->name);
});

test('source submission quarantines failed staging authorization', function () {
    $submitter = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'REVOKED',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
    ]);

    $submission = app(SourceSubmissionService::class)->create($submitter, submissionAttributes($grant), UploadedFile::fake()->create('source.csv', 2, 'text/csv'));

    expect($submission->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and(collect($submission->findings)->pluck('code')->all())->toContain('authorization_failed')
        ->and(SourceSubmission::query()->staged()->count())->toBe(0);
});

test('source submission quarantines invalid country period unit and currency metadata', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $attributes = submissionAttributes($grant);
    $attributes['country_code'] = 'UGA';
    $attributes['period'] = 'not-a-period';
    $attributes['units'] = 'unknown-unit';
    $attributes['currency_basis'] = 'unknown-basis';

    $submission = app(SourceSubmissionService::class)->create($submitter, $attributes);
    $codes = collect($submission->findings)->pluck('code')->all();

    expect($submission->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and($codes)->toContain('invalid_country', 'invalid_period', 'invalid_units', 'invalid_currency_basis');
});

test('unreadable payloads are quarantined and preserved', function () {
    Storage::fake(config('filesystems.default'));
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $attributes = submissionAttributes($grant);
    $attributes['format'] = 'JSON';
    $file = UploadedFile::fake()->create('broken.json', 2, 'application/json');

    $submission = app(SourceSubmissionService::class)->create($submitter, $attributes, $file);

    expect($submission->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and(collect($submission->findings)->pluck('code')->all())->toContain('payload_schema_invalid');
    Storage::disk(config('filesystems.default'))->assertExists($submission->file_path);
});

test('missing file failures are recorded independently', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $service = app(SourceSubmissionService::class);
    $attributes = submissionAttributes($grant);
    $attributes['payload'] = '';

    $fileSubmission = $service->create($submitter, $attributes);

    expect(collect($fileSubmission->findings)->pluck('code')->all())->toContain('payload_missing');
});

test('unsupported payload types are quarantined', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);

    $submission = app(SourceSubmissionService::class)->create(
        $submitter,
        submissionAttributes($grant),
        UploadedFile::fake()->create('source.zip', 2, 'application/zip'),
    );

    expect($submission->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and(collect($submission->findings)->pluck('code')->all())->toContain('payload_type_unsupported');
});

test('duplicate submissions are quarantined without discarding the attempt', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $attributes = submissionAttributes($grant);
    $file = UploadedFile::fake()->createWithContent('source.csv', $attributes['payload']);
    $service = app(SourceSubmissionService::class);

    $first = $service->create($submitter, $attributes, $file);
    $duplicate = $service->create($submitter, $attributes, UploadedFile::fake()->createWithContent('source.csv', $attributes['payload']));

    expect($first->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($duplicate->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and($duplicate->duplicate_of_id)->toBe($first->id)
        ->and(collect($duplicate->findings)->pluck('code')->all())->toContain('duplicate_identity');
});

test('corrected submissions link to quarantined attempts without editing them', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $invalid = submissionAttributes($grant);
    $invalid['format'] = 'INVALID';
    $service = app(SourceSubmissionService::class);
    $quarantined = $service->create($submitter, $invalid);
    $corrected = $service->create($submitter, submissionAttributes($grant) + ['corrects_submission_id' => $quarantined->id], UploadedFile::fake()->createWithContent('source.csv', submissionAttributes($grant)['payload']));

    expect($quarantined->status)->toBe(SourceSubmissionStatus::Quarantined)
        ->and($corrected->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($corrected->corrects_submission_id)->toBe($quarantined->id)
        ->and($quarantined->fresh()->status)->toBe(SourceSubmissionStatus::Quarantined);
});

test('a corrected file submission can reuse the original bytes and provenance', function () {
    Storage::fake(config('filesystems.default'));
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $invalid = submissionAttributes($grant);
    $invalid['format'] = 'INVALID';
    $service = app(SourceSubmissionService::class);
    $firstFile = UploadedFile::fake()->createWithContent('source.csv', submissionAttributes($grant)['payload']);
    $quarantined = $service->create($submitter, $invalid, $firstFile);
    $corrected = $service->create($submitter, submissionAttributes($grant) + ['corrects_submission_id' => $quarantined->id], UploadedFile::fake()->createWithContent('source.csv', submissionAttributes($grant)['payload']));

    expect($corrected->status)->toBe(SourceSubmissionStatus::Staged)
        ->and($corrected->corrects_submission_id)->toBe($quarantined->id);
});

test('quarantined submissions are excluded from the staged source boundary', function () {
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $attributes = submissionAttributes($grant);
    $attributes['format'] = 'INVALID';

    $submission = app(SourceSubmissionService::class)->create($submitter, $attributes);

    expect(SourceSubmission::query()->staged()->whereKey($submission->id)->exists())->toBeFalse();
});

test('submitters see their own intake records and administrators see the Ethiopia queue', function () {
    $submitter = User::factory()->create();
    $otherSubmitter = User::factory()->create();
    $firstGrant = activeGrantFor($submitter);
    $secondGrant = activeGrantFor($otherSubmitter);
    $service = app(SourceSubmissionService::class);

    $first = $service->create($submitter, submissionAttributes($firstGrant));
    $second = $service->create($otherSubmitter, submissionAttributes($secondGrant));

    $this->actingAs($submitter)
        ->get('/workspace/sources')
        ->assertSuccessful()
        ->assertSee('Data-submission intake workspace')
        ->assertSee($first->submission_id)
        ->assertDontSee($second->submission_id);

    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/workspace/sources')
        ->assertSuccessful()
        ->assertSee($first->submission_id)
        ->assertSee($second->submission_id);
});

test('the intake workspace can submit through Livewire', function () {
    Storage::fake(config('filesystems.default'));
    $submitter = User::factory()->create();
    $grant = activeGrantFor($submitter);
    $attributes = submissionAttributes($grant);

    Livewire::actingAs($submitter)
        ->test('pages::data-ingestion.sources.submissions.index')
        ->assertSet('view', 'index')
        ->call('create')
        ->assertSet('view', 'create')
        ->assertSee('Data source')
        ->assertDontSee('Submission channel')
        ->set('dataSourceId', $grant->data_source_id)
        ->set('grantId', $grant->id)
        ->set('publisher', $attributes['publisher'])
        ->set('sourceName', $attributes['source_name'])
        ->set('sourceSystem', $attributes['source_system'])
        ->set('concepts', ['total_health_expenditure'])
        ->set('periods', [$attributes['period']])
        ->set('geographies', [$attributes['geography']])
        ->set('vintage', $attributes['vintage'])
        ->set('periodType', $attributes['period_type'])
        ->set('extractedAt', $attributes['extracted_at'])
        ->set('contact', $attributes['contact'])
        ->set('provenanceUri', $attributes['provenance_uri'])
        ->assertSee('Source file')
        ->set('file', UploadedFile::fake()->createWithContent('livewire.csv', $attributes['payload']))
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('view', 'index')
        ->assertSet('successMessage', 'Source dataset submitted and staged successfully.');

    expect(SourceSubmission::query()->where('source_name', $grant->dataSource->name)->exists())->toBeTrue();
});

test('the intake workspace defaults to the index and opens the form explicitly', function () {
    $submitter = User::factory()->create();

    Livewire::actingAs($submitter)
        ->test('pages::data-ingestion.sources.submissions.index')
        ->assertSet('view', 'index')
        ->assertSee('Data-submission intake workspace')
        ->assertDontSee('Data submission')
        ->call('create')
        ->assertSet('view', 'create')
        ->assertSee('Data submission')
        ->call('index')
        ->assertSet('view', 'index')
        ->assertSee('Data-submission intake workspace')
        ->assertDontSee('Data submission');
});

test('staged source submissions are immutable', function () {
    $submission = SourceSubmission::factory()->create();

    expect(fn () => $submission->update(['publisher' => 'Changed']))->toThrow(LogicException::class)
        ->and(fn () => $submission->delete())->toThrow(LogicException::class);
});

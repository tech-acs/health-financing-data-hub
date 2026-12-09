<?php

use App\Enums\CollectionRunStatus;
use App\Enums\SourceIngestionPipelineStatus;
use App\Enums\SourcePeriodType;
use App\Models\CollectionRun;
use App\Models\Geography;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceIngestionPipelineStep;
use App\Models\SourceSubmission;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourceIngestionPipelines\Pipes\ApiPullPipe;
use App\Services\SourceIngestionPipelines\SourceIngestionPipelineRunner;
use App\Services\Warehouse\SourceIngestionPipelineService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelWriter;

function pipelineGrant(User $administrator, string $status = 'ACTIVE'): SourceAuthorizationGrant
{
    return SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => $status,
        'operations' => ['access', 'staging'],
    ]);
}

test('an administrator can create a draft file pipeline for a source system', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator, 'DRAFT');

    $pipeline = app(SourceIngestionPipelineService::class)->create($administrator, [
        'data_source_id' => $grant->data_source_id,
        'name' => 'IFMIS file pipeline',
        'description' => 'Parse the governed IFMIS export.',
        'version' => 'v1',
        'steps' => [
            ['adapter_key' => 'file_upload', 'adapter_version' => '1.0.0', 'configuration' => []],
        ],
    ]);

    expect($pipeline->dataSource->is($grant->dataSource))->toBeTrue()
        ->and($pipeline->status)->toBe(SourceIngestionPipelineStatus::Draft)
        ->and($pipeline->steps)->toHaveCount(1)
        ->and($pipeline->steps->first()->adapter_key)->toBe('file_upload');
});

test('a new file collection pipeline requires an explicit upload adapter', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator, 'DRAFT');

    expect(fn () => app(SourceIngestionPipelineService::class)->create($administrator, [
        'data_source_id' => $grant->data_source_id, 'name' => 'Incomplete', 'version' => 'v1',
        'steps' => [['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []]],
    ]))->toThrow(ValidationException::class, 'Data Processing');
});

test('an active pipeline can parse a CSV through Laravel Pipeline', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $pipeline = $grant->dataSource->ingestionPipelines()->with('steps')->where('status', 'ACTIVE')->firstOrFail();

    $context = app(SourceIngestionPipelineRunner::class)->run($pipeline, new IngestionPipelineContext(
        actor: $administrator,
        payload: "concept,source_label,value,unit,period,geography\ntotal_health_expenditure,IFMIS,125,ETB,2024,national",
        metadata: [
            'format' => 'CSV',
            'concepts' => ['total_health_expenditure'],
            'units' => 'ETB',
            'period' => '2024',
            'geography' => 'national',
        ],
    ));

    expect($context->records)->toHaveCount(1)
        ->and($context->records[0]['value'])->toBe('125')
        ->and($context->manifest['pipeline_id'])->toBe($pipeline->pipeline_id);
});

test('a pipeline can be activated independently of authorization grants', function () {
    $administrator = User::factory()->administrator()->create();
    $pipeline = SourceIngestionPipeline::factory()->create(['version' => 'v2']);
    SourceIngestionPipelineStep::create([
        'source_ingestion_pipeline_id' => $pipeline->id,
        'position' => 1,
        'adapter_key' => 'file_parser',
        'adapter_version' => '1.0.0',
        'configuration' => [],
    ]);

    expect(app(SourceIngestionPipelineService::class)->activate($administrator, $pipeline)->status)
        ->toBe(SourceIngestionPipelineStatus::Active);
});

test('different pipelines for the same source can be active and uploads are assembled as an adapter', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $existing = $grant->dataSource->ingestionPipelines()->where('status', 'ACTIVE')->firstOrFail();
    $service = app(SourceIngestionPipelineService::class);
    $pipeline = $service->create($administrator, [
        'data_source_id' => $grant->data_source_id,
        'name' => 'Uploaded provider register', 'description' => null, 'version' => 'v2',
        'steps' => [
            ['adapter_key' => 'file_upload', 'adapter_version' => '1.0.0', 'configuration' => []],
        ],
    ]);

    $service->activate($administrator, $pipeline);

    expect($existing->fresh()->status)->toBe(SourceIngestionPipelineStatus::Active)
        ->and($pipeline->fresh()->status)->toBe(SourceIngestionPipelineStatus::Active)
        ->and($pipeline->steps->pluck('adapter_key')->all())->toBe(['file_upload']);
});

test('API pull preserves a payload without file parser decoding', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    config(['services.ingestion_api_connections.test' => ['base_url' => 'https://source.example.test', 'token' => 'secret-token']]);
    Http::preventStrayRequests();
    Http::fake(['source.example.test/api/data' => Http::response([
        'records' => [[
            'concept' => 'total_health_expenditure',
            'source_label' => 'API source',
            'value' => 125,
            'unit' => 'ETB',
            'period' => '2024',
            'geography' => 'national',
        ]],
    ])]);

    $pipeline = app(SourceIngestionPipelineService::class)->create($administrator, [
        'data_source_id' => $grant->data_source_id,
        'name' => 'API ingestion pipeline',
        'description' => 'Pull and parse source data.',
        'version' => 'v2',
        'steps' => [
            ['adapter_key' => 'api_pull', 'adapter_version' => '1.0.0', 'configuration' => ['connection' => 'test', 'path' => '/api/data', 'format' => 'JSON']],
        ],
    ]);

    $context = app(SourceIngestionPipelineRunner::class)->run($pipeline, new IngestionPipelineContext(
        actor: $administrator,
        payload: '',
        metadata: ['concepts' => ['total_health_expenditure'], 'units' => 'ETB', 'period' => '2024', 'geography' => 'national'],
    ));

    Http::assertSent(fn ($request): bool => $request->url() === 'https://source.example.test/api/data' && $request->hasHeader('Authorization', 'Bearer secret-token'));
    expect($context->records)->toBe([])
        ->and($context->payload)->toContain('API source')
        ->and($context->manifest['acquisition']['payload_checksum'])->toBe(hash('sha256', $context->payload));
});

test('an API collection pipeline does not require a parser', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);

    $pipeline = app(SourceIngestionPipelineService::class)->create($administrator, [
        'data_source_id' => $grant->data_source_id,
        'name' => 'Incomplete API pipeline',
        'description' => 'Acquire a payload without decoding it.',
        'version' => 'v2',
        'steps' => [[
            'adapter_key' => 'api_pull',
            'adapter_version' => '1.0.0',
            'configuration' => ['connection' => 'test', 'path' => '/api/data', 'format' => 'JSON'],
        ]],
    ]);
    expect($pipeline->steps->pluck('adapter_key')->all())->toBe(['api_pull']);
});

test('API pull supports Basic authentication and deployment-managed headers', function () {
    $administrator = User::factory()->administrator()->create();
    Http::preventStrayRequests();
    Http::fake([
        'source.example.test/api/data' => Http::response(['records' => []], 200, ['Content-Type' => 'application/json; charset=utf-8']),
    ]);
    config(['services.ingestion_api_connections.test' => [
        'base_url' => 'https://source.example.test',
        'basic_username' => 'client',
        'basic_password' => 'secret-password',
        'headers' => ['X-Client-Name' => 'health-hub'],
        'expected_content_type' => 'application/json',
    ]]);

    $context = (new ApiPullPipe([
        'connection' => 'test',
        'path' => '/api/data',
    ]))->handle(new IngestionPipelineContext($administrator, '', []), fn (IngestionPipelineContext $context): IngestionPipelineContext => $context);

    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Basic '.base64_encode('client:secret-password'))
        && $request->hasHeader('X-Client-Name', 'health-hub')
        && $request->hasHeader('Accept', 'application/json'));
    expect($context->manifest['acquisition']['content_type'])->toBe('application/json')
        ->and($context->manifest)->not->toHaveKey('token')
        ->and($context->manifest)->not->toHaveKey('headers');
});

test('API pull supports custom authentication headers', function () {
    $administrator = User::factory()->administrator()->create();
    Http::preventStrayRequests();
    Http::fake(['source.example.test/api/data' => Http::response(['records' => []])]);
    config(['services.ingestion_api_connections.test' => [
        'base_url' => 'https://source.example.test',
        'headers' => ['Authorization' => 'ApiToken deployment-token'],
    ]]);

    (new ApiPullPipe([
        'connection' => 'test',
        'path' => '/api/data',
    ]))->handle(new IngestionPipelineContext($administrator, '', []), fn (IngestionPipelineContext $context): IngestionPipelineContext => $context);

    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'ApiToken deployment-token'));
});

test('API pull rejects invalid authentication and response content type configuration', function () {
    $administrator = User::factory()->administrator()->create();
    Http::preventStrayRequests();
    Http::fake(['source.example.test/api/data' => Http::response('{"records":[]}', 200, ['Content-Type' => 'text/csv'])]);

    config(['services.ingestion_api_connections.test' => [
        'base_url' => 'https://source.example.test',
        'token' => 'bearer-token',
        'basic_username' => 'client',
        'basic_password' => 'secret-password',
        'expected_content_type' => 'application/json',
    ]]);

    expect(fn () => (new ApiPullPipe(['connection' => 'test', 'path' => '/api/data']))
        ->handle(new IngestionPipelineContext($administrator, '', []), fn (IngestionPipelineContext $context): IngestionPipelineContext => $context))
        ->toThrow(ValidationException::class);

    config(['services.ingestion_api_connections.test' => [
        'base_url' => 'https://source.example.test',
        'expected_content_type' => 'application/json',
    ]]);

    expect(fn () => (new ApiPullPipe(['connection' => 'test', 'path' => '/api/data']))
        ->handle(new IngestionPipelineContext($administrator, '', []), fn (IngestionPipelineContext $context): IngestionPipelineContext => $context))
        ->toThrow(ValidationException::class);

    Http::assertSentCount(1);
});

test('SFTP pickup preserves a file without file parser decoding', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    Storage::fake('source-pickup');
    Storage::disk('source-pickup')->put('exports/health.csv', "concept,source_label,value,unit,period,geography\ntotal_health_expenditure,SFTP source,125,ETB,2024,national");

    $pipeline = app(SourceIngestionPipelineService::class)->create($administrator, [
        'data_source_id' => $grant->data_source_id,
        'name' => 'SFTP ingestion pipeline',
        'description' => 'Pick up and parse source files.',
        'version' => 'v2',
        'steps' => [
            ['adapter_key' => 'sftp_pickup', 'adapter_version' => '1.0.0', 'configuration' => ['disk' => 'source-pickup', 'remote_path' => 'exports/health.csv', 'format' => 'CSV']],
        ],
    ]);

    $metadata = ['format' => 'CSV', 'concepts' => ['total_health_expenditure'], 'units' => 'ETB', 'period' => '2024', 'geography' => 'national'];
    $context = app(SourceIngestionPipelineRunner::class)->run($pipeline, new IngestionPipelineContext(actor: $administrator, payload: '', metadata: $metadata));
    expect($context->records)->toBe([])
        ->and($context->manifest['acquisition']['adapter'])->toBe('sftp_pickup')
        ->and($context->payload)->not->toBeEmpty();
});

test('an authorized operator can run an active acquisition pipeline now', function () {
    Storage::fake(config('filesystems.default'));
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $grant->authorizedUsers()->attach($administrator->id);
    config(['services.ingestion_api_connections.test' => ['base_url' => 'https://source.example.test', 'token' => 'secret-token']]);
    Http::fake(['source.example.test/api/data' => Http::response([
        'records' => [
            [
                'concept' => 'total_health_expenditure', 'source_label' => 'API source', 'value' => 125,
                'unit' => 'ETB', 'period' => '2024', 'geography' => 'national',
            ],
            [
                'concept' => 'total_health_expenditure', 'source_label' => 'API source', 'value' => 75,
                'unit' => 'ETB', 'period' => '2024', 'geography' => 'national',
            ],
        ],
    ])]);

    $pipeline = SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id,
        'version' => 'v2',
        'status' => 'ACTIVE',
    ]);
    $pipeline->steps()->createMany([
        ['position' => 1, 'adapter_key' => 'api_pull', 'adapter_version' => '1.0.0', 'configuration' => ['connection' => 'test', 'path' => '/api/data', 'format' => 'JSON']],
        ['position' => 2, 'adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []],
        ['position' => 3, 'adapter_key' => 'aggregation', 'adapter_version' => '1.0.0', 'configuration' => ['target_level' => 'national']],
    ]);

    $version = app(SourceIngestionPipelineService::class)->run($administrator, $pipeline, [
        'grant_id' => $grant->id, 'concepts' => ['total_health_expenditure'], 'period' => '2024',
        'geography' => 'national', 'period_type' => SourcePeriodType::CalendarYear->value, 'vintage' => '2024', 'extracted_at' => '2025-01-12 08:30:00',
        'provenance_uri' => 'https://source.example.test/api/data',
    ]);

    $payload = Storage::disk(config('filesystems.default'))->get($version->file_path);
    expect($version->status)->toBe('PRESERVED')
        ->and($payload)->toContain('API source')
        ->and($version->pipeline_manifest['acquisition']['adapter'])->toBe('api_pull')
        ->and($version->pipeline_manifest)->not->toHaveKey('aggregation')
        ->and($version->pipeline_manifest['source_metadata']['extracted_at'])->toBe('2025-01-12 08:30:00')
        ->and($version->source_ingestion_pipeline_id)->toBe($pipeline->id)
        ->and($version->source_authorization_grant_id)->toBe($grant->id)
        ->and($version->checksum)->toBe(hash('sha256', $payload));
    expect(CollectionRun::query()->sole()->status)->toBe(CollectionRunStatus::Collected)
        ->and(CollectionRun::query()->sole()->warehouse_dataset_version_id)->toBe($version->id)
        ->and(CollectionRun::query()->sole()->source_submission_id)->toBeNull();
    $this->actingAs($administrator)->get(route('warehouse.datasets.show', $version))
        ->assertSuccessful()->assertSee('Source extracted at')->assertSee('2025-01-12 08:30:00');

    Http::assertSentCount(1);

    Livewire::actingAs($administrator)->test('pages::data-ingestion.sources.submissions.index')
        ->call('create')
        ->set('dataSourceId', $grant->data_source_id)
        ->set('grantId', $grant->id)
        ->set('concepts', ['total_health_expenditure'])
        ->set('periods', ['2024'])
        ->set('geographies', ['national'])
        ->set('vintage', '2024')
        ->set('periodType', SourcePeriodType::CalendarYear->value)
        ->set('extractedAt', '2025-01-12T08:30')
        ->set('provenanceUri', 'https://source.example.test/api/data')
        ->call('runPipeline')
        ->assertHasNoErrors()
        ->assertRedirect(route('warehouse.datasets.show', $version));
    expect(SourceSubmission::query()->count())->toBe(0)
        ->and(WarehouseDatasetVersion::query()->count())->toBe(1)
        ->and(CollectionRun::query()->latest('id')->firstOrFail()->status)->toBe(CollectionRunStatus::Unchanged);
});

test('Run now preserves an SFTP pickup as a governed lake version', function () {
    Storage::fake(config('filesystems.default'));
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $grant->authorizedUsers()->attach($administrator->id);
    Storage::fake('source-pickup');
    Storage::disk('source-pickup')->put('exports/health.csv', "concept,source_label,value,unit,period,geography\ntotal_health_expenditure,SFTP source,125,ETB,2024,national");

    $pipeline = SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id,
        'version' => 'v2',
        'status' => 'ACTIVE',
    ]);
    $pipeline->steps()->createMany([
        ['position' => 1, 'adapter_key' => 'sftp_pickup', 'adapter_version' => '1.0.0', 'configuration' => ['disk' => 'source-pickup', 'remote_path' => 'exports/health.csv', 'format' => 'CSV']],
        ['position' => 2, 'adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []],
    ]);

    $version = app(SourceIngestionPipelineService::class)->run($administrator, $pipeline, [
        'grant_id' => $grant->id, 'concepts' => ['total_health_expenditure'], 'period' => '2024',
        'geography' => 'national', 'period_type' => SourcePeriodType::CalendarYear->value, 'vintage' => '2024', 'extracted_at' => now()->toDateTimeString(),
        'provenance_uri' => 'sftp://source.example.test/exports/health.csv',
    ]);

    expect($version->status)->toBe('PRESERVED')
        ->and($version->checksum)->toBe(hash('sha256', Storage::disk(config('filesystems.default'))->get($version->file_path)))
        ->and($version->pipeline_manifest['source_metadata']['vintage'])->toBe('2024');

    $unchanged = app(SourceIngestionPipelineService::class)->run($administrator, $pipeline, [
        'grant_id' => $grant->id, 'concepts' => ['total_health_expenditure'], 'period' => '2024',
        'geography' => 'national', 'period_type' => SourcePeriodType::CalendarYear->value, 'vintage' => '2024', 'extracted_at' => now()->toDateTimeString(),
        'provenance_uri' => 'sftp://source.example.test/exports/health.csv',
    ]);
    expect($unchanged->id)->toBe($version->id)
        ->and(CollectionRun::query()->latest('id')->firstOrFail()->status)->toBe(CollectionRunStatus::Unchanged);

    Storage::disk('source-pickup')->put('exports/health.csv', "concept,source_label,value,unit,period,geography\ntotal_health_expenditure,SFTP source,130,ETB,2024,national");
    $corrected = app(SourceIngestionPipelineService::class)->run($administrator, $pipeline, [
        'grant_id' => $grant->id, 'concepts' => ['total_health_expenditure'], 'period' => '2024',
        'geography' => 'national', 'period_type' => SourcePeriodType::CalendarYear->value, 'vintage' => '2024', 'extracted_at' => now()->toDateTimeString(),
        'provenance_uri' => 'sftp://source.example.test/exports/health.csv',
    ]);
    expect($corrected->id)->not->toBe($version->id)
        ->and($corrected->status)->toBe('PRESERVED')
        ->and(CollectionRun::query()->latest('id')->firstOrFail()->status)->toBe(CollectionRunStatus::Collected)
        ->and(CollectionRun::query()->count())->toBe(3);

    Storage::disk('source-pickup')->put('exports/health.csv', "concept,source_label,value,unit,period,geography\ntotal_health_expenditure,SFTP source,125,ETB,2024,national");
    $restored = app(SourceIngestionPipelineService::class)->run($administrator, $pipeline, [
        'grant_id' => $grant->id, 'concepts' => ['total_health_expenditure'], 'period' => '2024',
        'geography' => 'national', 'period_type' => SourcePeriodType::CalendarYear->value, 'vintage' => '2024', 'extracted_at' => now()->toDateTimeString(),
        'provenance_uri' => 'sftp://source.example.test/exports/health.csv',
    ]);
    expect($restored->id)->not->toBe($version->id)
        ->and($restored->version_number)->toBe(3)
        ->and(CollectionRun::query()->latest('id')->firstOrFail()->status)->toBe(CollectionRunStatus::Collected);

    Storage::disk('source-pickup')->delete('exports/health.csv');
    expect(fn () => app(SourceIngestionPipelineService::class)->run($administrator, $pipeline, [
        'grant_id' => $grant->id, 'concepts' => ['total_health_expenditure'], 'period' => '2024',
        'geography' => 'national', 'period_type' => SourcePeriodType::CalendarYear->value, 'vintage' => '2024', 'extracted_at' => now()->toDateTimeString(),
        'provenance_uri' => 'sftp://source.example.test/exports/health.csv',
    ]))->toThrow(ValidationException::class);
    expect(CollectionRun::query()->latest('id')->firstOrFail()->status)->toBe(CollectionRunStatus::Failed)
        ->and(CollectionRun::query()->latest('id')->firstOrFail()->failure_code)->toBe('ACQUISITION_FAILED')
        ->and(WarehouseDatasetVersion::query()->count())->toBe(3)
        ->and(SourceSubmission::query()->count())->toBe(0);
});

test('a malformed acquired payload is recorded separately from a missed delivery', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $grant->authorizedUsers()->attach($administrator->id);
    config(['services.ingestion_api_connections.test' => ['base_url' => 'https://source.example.test']]);
    Http::fake(['source.example.test/api/data' => Http::response('{invalid', 200)]);

    $pipeline = SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id, 'version' => 'v2', 'status' => 'ACTIVE',
    ]);
    $pipeline->steps()->createMany([
        ['position' => 1, 'adapter_key' => 'api_pull', 'adapter_version' => '1.0.0', 'configuration' => ['connection' => 'test', 'path' => '/api/data', 'format' => 'JSON']],
        ['position' => 2, 'adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []],
    ]);

    expect(fn () => app(SourceIngestionPipelineService::class)->run($administrator, $pipeline, [
        'grant_id' => $grant->id, 'concepts' => ['total_health_expenditure'], 'period' => '2024',
        'geography' => 'national', 'period_type' => SourcePeriodType::CalendarYear->value, 'vintage' => '2024',
        'extracted_at' => '2025-01-12 08:30:00', 'provenance_uri' => 'https://source.example.test/api/data',
    ]))->toThrow(ValidationException::class);

    expect(CollectionRun::query()->sole()->status)->toBe(CollectionRunStatus::Failed)
        ->and(CollectionRun::query()->sole()->failure_code)->toBe('PAYLOAD_INVALID')
        ->and(CollectionRun::query()->sole()->checksum)->toBe(hash('sha256', '{invalid'))
        ->and(SourceSubmission::query()->count())->toBe(0);
});

test('Run now requires source metadata before acquiring a payload', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $grant->authorizedUsers()->attach($administrator->id);
    config(['services.ingestion_api_connections.test' => ['base_url' => 'https://source.example.test', 'token' => 'secret-token']]);
    Http::fake();

    $pipeline = SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id,
        'version' => 'v2',
        'status' => 'ACTIVE',
    ]);
    $pipeline->steps()->create([
        'position' => 1,
        'adapter_key' => 'api_pull',
        'adapter_version' => '1.0.0',
        'configuration' => ['connection' => 'test', 'path' => '/api/data', 'format' => 'JSON'],
    ]);

    try {
        app(SourceIngestionPipelineService::class)->run($administrator, $pipeline, [
            'grant_id' => $grant->id,
            'concepts' => ['total_health_expenditure'],
            'period' => '2024',
            'geography' => 'national',
        ]);
        $this->fail('The pipeline accepted missing source metadata.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toContain('period_type', 'vintage', 'extracted_at', 'provenance_uri');
    }

    Http::assertNothingSent();
    $this->assertDatabaseCount('source_submissions', 0);
    expect(CollectionRun::query()->count())->toBe(0);
});

test('Run now rejects an operator who is not authorized by the active grant', function () {
    $administrator = User::factory()->administrator()->create();
    $operator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    config(['services.ingestion_api_connections.test' => ['base_url' => 'https://source.example.test', 'token' => 'secret-token']]);
    Http::fake(['source.example.test/api/data' => Http::response(['records' => []])]);

    $pipeline = SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id,
        'version' => 'v2',
        'status' => 'ACTIVE',
    ]);
    $pipeline->steps()->create([
        'position' => 1,
        'adapter_key' => 'api_pull',
        'adapter_version' => '1.0.0',
        'configuration' => ['connection' => 'test', 'path' => '/api/data', 'format' => 'JSON'],
    ]);

    expect(fn () => app(SourceIngestionPipelineService::class)->run($operator, $pipeline, [
        'grant_id' => $grant->id, 'concepts' => ['total_health_expenditure'], 'period' => '2024',
        'geography' => 'national', 'period_type' => SourcePeriodType::CalendarYear->value, 'vintage' => '2024', 'extracted_at' => now()->toDateTimeString(),
        'provenance_uri' => 'https://source.example.test/api/data',
    ]))
        ->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
    expect(CollectionRun::query()->count())->toBe(0);
});

test('file parser reads XLSX with declarative field mapping', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $path = tempnam(sys_get_temp_dir(), 'source-test-').'.xlsx';

    $writer = SimpleExcelWriter::create($path);
    $writer->addRow(['indicator_code' => 'total_health_expenditure', 'label' => 'IFMIS', 'amount' => 125, 'unit_code' => 'ETB', 'period_code' => '2024', 'geo_code' => 'national']);
    $writer->close();

    $pipeline = SourceIngestionPipeline::factory()->create(['data_source_id' => $grant->data_source_id, 'version' => 'v2']);
    $pipeline->steps()->create([
        'position' => 1,
        'adapter_key' => 'file_parser',
        'adapter_version' => '1.0.0',
        'configuration' => [
            'allowed_formats' => ['XLSX'],
            'field_mapping' => [
                'concept' => 'indicator_code',
                'source_label' => 'label',
                'value' => 'amount',
                'unit' => 'unit_code',
                'period' => 'period_code',
                'geography' => 'geo_code',
            ],
        ],
    ]);

    $context = app(SourceIngestionPipelineRunner::class)->run($pipeline, new IngestionPipelineContext(
        actor: $administrator,
        payload: file_get_contents($path),
        metadata: ['format' => 'XLSX', 'concepts' => ['total_health_expenditure'], 'units' => 'ETB', 'period' => '2024', 'geography' => 'national'],
    ));

    @unlink($path);

    expect($context->records)->toHaveCount(1)
        ->and($context->records[0]['concept'])->toBe('total_health_expenditure')
        ->and($context->records[0]['value'])->toBe(125);
});

test('a pipeline cannot place a decoder after a transformation', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $pipeline = SourceIngestionPipeline::factory()->create(['data_source_id' => $grant->data_source_id, 'version' => 'v2']);
    $pipeline->steps()->createMany([
        ['position' => 1, 'adapter_key' => 'aggregation', 'adapter_version' => '1.0.0', 'configuration' => ['target_level' => 'national']],
        ['position' => 2, 'adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []],
    ]);

    expect(fn () => app(SourceIngestionPipelineService::class)->activate($administrator, $pipeline))
        ->toThrow(ValidationException::class);
});

test('reserved adapters cannot be activated in this release', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $pipeline = SourceIngestionPipeline::factory()->create(['data_source_id' => $grant->data_source_id, 'version' => 'v2']);
    $pipeline->steps()->create([
        'position' => 1,
        'adapter_key' => 'openhim_gateway',
        'adapter_version' => 'reserved',
        'configuration' => [],
    ]);

    expect(fn () => app(SourceIngestionPipelineService::class)->activate($administrator, $pipeline))
        ->toThrow(ValidationException::class);
});

test('legacy aggregation configuration cannot execute semantic transformations during collection', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $national = Geography::query()->where('code', 'national')->firstOrFail();
    $region = Geography::factory()->create(['code' => 'region-one', 'level' => 'region', 'parent_id' => $national->id]);
    $woredaOne = Geography::factory()->create(['code' => 'woreda-one', 'level' => 'woreda', 'parent_id' => $region->id]);
    $woredaTwo = Geography::factory()->create(['code' => 'woreda-two', 'level' => 'woreda', 'parent_id' => $region->id]);
    $pipeline = SourceIngestionPipeline::factory()->create(['data_source_id' => $grant->data_source_id, 'version' => 'v2']);
    $pipeline->steps()->createMany([
        ['position' => 1, 'adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []],
        ['position' => 2, 'adapter_key' => 'aggregation', 'adapter_version' => '1.0.0', 'configuration' => ['target_level' => 'region']],
    ]);

    $input = new IngestionPipelineContext(
        actor: $administrator,
        payload: "concept,source_label,value,unit,period,geography\ntotal_health_expenditure,IFMIS,10.25,ETB,2024,{$woredaOne->code}\ntotal_health_expenditure,IFMIS,2.75,ETB,2024,{$woredaTwo->code}",
        metadata: ['format' => 'CSV', 'concepts' => ['total_health_expenditure'], 'units' => 'ETB', 'period' => '2024', 'geography' => 'national'],
    );
    $collected = app(SourceIngestionPipelineRunner::class)->collect($pipeline, clone $input);

    expect($collected->records)->toHaveCount(2)
        ->and(array_column($collected->records, 'value'))->toBe(['10.25', '2.75'])
        ->and($collected->payload)->toBe($input->payload)
        ->and($collected->manifest)->not->toHaveKey('aggregation');

    $context = app(SourceIngestionPipelineRunner::class)->run($pipeline, $input);

    expect($context->records)->toHaveCount(2)
        ->and(array_column($context->records, 'geography'))->toBe([$woredaOne->code, $woredaTwo->code])
        ->and($context->manifest)->not->toHaveKey('aggregation');
});

test('new collection configurations cannot claim aggregation', function () {
    $manager = User::factory()->administrator()->create();
    $grant = pipelineGrant($manager);

    expect(fn () => app(SourceIngestionPipelineService::class)->create($manager, [
        'data_source_id' => $grant->data_source_id, 'name' => 'Semantic collection', 'version' => 'v2',
        'steps' => [
            ['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []],
            ['adapter_key' => 'aggregation', 'adapter_version' => '1.0.0', 'configuration' => ['target_level' => 'national']],
        ],
    ]))->toThrow(ValidationException::class);
});

test('aggregation configuration must declare a valid target level', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $pipeline = SourceIngestionPipeline::factory()->create(['data_source_id' => $grant->data_source_id, 'version' => 'v2']);
    $pipeline->steps()->create(['position' => 1, 'adapter_key' => 'aggregation', 'adapter_version' => '1.0.0', 'configuration' => []]);

    expect(fn () => app(SourceIngestionPipelineService::class)->activate($administrator, $pipeline))
        ->toThrow(ValidationException::class);
});

test('pipeline administration is available in the system area', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.ingestion-pipelines'))
        ->assertSuccessful()
        ->assertSee('Ingestion pipelines')
        ->assertSee('System')
        ->assertSee('Add pipeline');

    $this->actingAs($administrator)
        ->get(route('administration.ingestion-pipelines.create'))
        ->assertSuccessful()
        ->assertSee('Build pipeline draft')
        ->assertSee('Adapter catalog')
        ->assertDontSee('Decoding')
        ->assertSee('Preserved Payload')
        ->assertDontSee('Source Records')
        ->assertSee('SFTP / file pickup')
        ->assertSee('bg-blue-50 text-info')
        ->assertDontSee('wire:click="addStep(\'file_parser\')"', false)
        ->assertSee('deployment-managed HTTP connection')
        ->assertDontSee('Roll records up to this geography level')
        ->assertSee('readonly')
        ->assertSee('Generated automatically per source system')
        ->assertSee('wire:model.change.live="dataSourceId"', false);
});

test('an administrator can inspect every pipeline adapter configuration and retire an active version', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = pipelineGrant($administrator);
    $pipeline = SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id,
        'version' => 'v2',
        'status' => 'ACTIVE',
    ]);
    $pipeline->steps()->createMany([
        [
            'position' => 1,
            'adapter_key' => 'api_pull',
            'adapter_version' => '1.0.0',
            'configuration' => ['connection' => 'dhis2', 'path' => '/api/data', 'format' => 'JSON', 'query' => ['country' => 'ET']],
        ],
        [
            'position' => 2,
            'adapter_key' => 'file_parser',
            'adapter_version' => '1.0.0',
            'configuration' => ['allowed_formats' => ['CSV'], 'field_mapping' => ['concept' => 'indicator_code']],
        ],
    ]);

    $this->actingAs($administrator)
        ->get(route('administration.ingestion-pipelines.show', $pipeline))
        ->assertSuccessful()
        ->assertSee('Pipeline definition')
        ->assertSee('API connection')
        ->assertSee('dhis2')
        ->assertSee('/api/data')
        ->assertSee('Query parameters')
        ->assertSee('country')
        ->assertSee('Retire pipeline');

    Livewire::actingAs($administrator)
        ->test('pages::administration.ingestion-pipelines.index')
        ->call('openRetireModal', $pipeline->id)
        ->set('retirementReason', 'Replaced by the 3.0.0 source contract.')
        ->call('retirePipeline')
        ->assertHasNoErrors()
        ->assertSee('Pipeline retired');

    expect($pipeline->refresh()->status)->toBe(SourceIngestionPipelineStatus::Retired)
        ->and($pipeline->retirement_reason)->toBe('Replaced by the 3.0.0 source contract.');
});

test('the pipeline builder creates a draft from Livewire', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => 'DRAFT',
    ]);

    Livewire::actingAs($administrator)
        ->test('pages::administration.ingestion-pipelines.index')
        ->assertSet('steps', [])
        ->set('view', 'create')
        ->call('addStep', 'file_upload')
        ->call('addStep', 'file_parser')
        ->call('addStep', 'aggregation')
        ->assertHasErrors('steps')
        ->assertSet('steps', [
            ['adapter_key' => 'file_upload', 'adapter_version' => '1.0.0', 'configuration' => []],
        ])
        ->set('dataSourceId', $grant->data_source_id)
        ->assertSet('version', 'v1')
        ->set('name', 'IFMIS file pipeline')
        ->set('description', 'Initial file parser pipeline.')
        ->set('version', 'v999')
        ->call('createPipeline')
        ->assertHasNoErrors()
        ->assertRedirect(route('administration.ingestion-pipelines', ['created' => '1']));

    expect(SourceIngestionPipeline::query()->where('data_source_id', $grant->data_source_id)->firstOrFail()->version)->toBe('v1');
    expect(SourceIngestionPipeline::query()->where('data_source_id', $grant->data_source_id)->firstOrFail()->steps()->where('adapter_key', 'aggregation')->exists())->toBeFalse();
});

test('pipeline version generation increments independently for each source system', function () {
    $administrator = User::factory()->administrator()->create();
    $firstGrant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id, 'status' => 'DRAFT']);
    $secondGrant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id, 'status' => 'DRAFT']);

    SourceIngestionPipeline::factory()->create([
        'data_source_id' => $firstGrant->data_source_id,
        'version' => 'v1',
    ]);
    SourceIngestionPipeline::factory()->create([
        'data_source_id' => $firstGrant->data_source_id,
        'version' => 'v3',
    ]);

    $component = Livewire::actingAs($administrator)
        ->test('pages::administration.ingestion-pipelines.index')
        ->set('view', 'create')
        ->set('dataSourceId', $firstGrant->data_source_id)
        ->assertSet('version', 'v4');

    $component->set('dataSourceId', $secondGrant->data_source_id)
        ->assertSet('version', 'v1');
});

test('the pipeline builder edits adapter configuration in a modal draft', function () {
    $administrator = User::factory()->administrator()->create();

    $component = Livewire::actingAs($administrator)
        ->test('pages::administration.ingestion-pipelines.index')
        ->set('view', 'create')
        ->call('addStep', 'api_pull')
        ->call('configureStep', 0)
        ->assertSet('configuringStep', 0)
        ->set('configurationDraft.connection', 'test')
        ->set('configurationDraft.path', '/api/data')
        ->set('jsonDraft', '{"country":"ET"}')
        ->call('applyConfiguration')
        ->assertSet('configuringStep', null);

    expect($component->get('steps.0.configuration.query'))->toBe(['country' => 'ET']);
});

test('the pipeline builder preserves the configured key for JSON adapter fields', function () {
    $administrator = User::factory()->administrator()->create();

    $component = Livewire::actingAs($administrator)
        ->test('pages::administration.ingestion-pipelines.index')
        ->set('view', 'create')
        ->call('addStep', 'api_pull')
        ->call('configureStep', 0)
        ->set('configurationDraft.connection', 'test')
        ->set('configurationDraft.path', '/api/data')
        ->set('jsonDraft', '{"country":"ET"}')
        ->call('applyConfiguration')
        ->assertHasNoErrors()
        ->assertSet('configuringStep', null);

    expect($component->get('steps.0.configuration.query'))->toBe(['country' => 'ET'])
        ->and($component->get('steps.0.configuration'))->not->toHaveKey('field_mapping');
});

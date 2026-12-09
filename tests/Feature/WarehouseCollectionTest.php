<?php

use App\Enums\CollectionRunStatus;
use App\Models\CollectionRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceIngestionPipelineStep;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\SourceAuthorizationGrantService;
use App\Services\Warehouse\SourceIngestionPipelineService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpKernel\Exception\HttpException;

function warehouseGrant(User $user): SourceAuthorizationGrant
{
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['staging', 'access'],
    ]);
    $grant->authorizedUsers()->attach($user);

    return $grant;
}

function warehouseInput(SourceAuthorizationGrant $grant): array
{
    return ['grant_id' => $grant->id, 'series_name' => 'Budget extract', 'coverage' => 'March 2024',
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
        'provenance_uri' => 'https://example.test/budget'];
}

test('collection runs pin their source and cannot be rewritten after completion', function () {
    $run = CollectionRun::factory()->create();

    expect($run->data_source_id)->toBe($run->pipeline->data_source_id);
    $run->update(['status' => CollectionRunStatus::Collected, 'completed_at' => now()]);

    expect(fn () => $run->update(['scope' => ['period' => 'changed']]))
        ->toThrow(LogicException::class);
});

test('source-wide grants permit collection without reporting dimensions', function () {
    Storage::fake(config('filesystems.default'));
    $collector = User::factory()->create();
    $grant = warehouseGrant($collector);
    $grant->update(['source_wide' => true, 'concepts' => [], 'periods' => [], 'geographies' => []]);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();

    Livewire::actingAs($collector)->test('pages::warehouse.datasets.create')
        ->set('grantId', $grant->id)->set('pipelineId', $pipeline->id)
        ->assertDontSee('Authorized concept')->assertDontSee('Authorized period')->assertDontSee('Authorized geography')
        ->set('seriesName', 'Register')->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic"))
        ->call('save')->assertHasNoErrors();

    $version = WarehouseDatasetVersion::query()->sole();
    expect($version->authorized_scope)->toBe(['concept' => '*', 'period' => '*', 'geography' => '*']);
    $this->actingAs($collector)->get(route('warehouse.datasets.show', $version))->assertSuccessful();
    expect(fn () => app(WarehouseCollectionService::class)->authorizeProcessing($collector, $version))->toThrow(AuthorizationException::class);
    $grant->update(['operations' => ['access', 'staging', 'transformation']]);
    app(WarehouseCollectionService::class)->authorizeProcessing($collector, $version);
    $grant->update(['status' => 'REVOKED']);
    $this->actingAs($collector)->get(route('warehouse.datasets.show', $version))->assertForbidden();
});

test('source-wide withdrawals block the selected operation across the source', function () {
    $administrator = User::factory()->administrator()->create();
    $collector = User::factory()->create();
    $grant = warehouseGrant($collector);
    $grant->update(['source_wide' => true, 'concepts' => [], 'periods' => [], 'geographies' => []]);
    $service = app(SourceAuthorizationGrantService::class);
    $scope = ['concept' => '*', 'period' => '*', 'geography' => '*'];

    $service->authorize($collector, ['grant_id' => $grant->id, ...$scope, 'operation' => 'staging']);
    $service->withdraw($administrator, $grant, [...$scope, 'operations' => ['staging']], 'Consent withdrawn by provider.');
    expect(fn () => $service->authorize($collector, ['grant_id' => $grant->id, ...$scope, 'operation' => 'staging']))
        ->toThrow(AuthorizationException::class);
    $service->authorize($collector, ['grant_id' => $grant->id, ...$scope, 'operation' => 'access']);
});

test('collection preserves raw generic rows without requiring an accounting round or starting processing', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $raw = "department,allocated,notes\nHospital,125,March\n";

    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', $raw));

    expect($version->status)->toBe('PRESERVED')
        ->and($version->preview)->toBe([])
        ->and($version->edition->current_version_id)->toBeNull()
        ->and($version->pipeline_manifest['pipeline_version'])->toBe('v1')
        ->and(WarehouseDatasetVersion::count())->toBe(1);
    expect(Storage::disk(config('filesystems.default'))->get($version->file_path))->toBe($raw);
    expect(CollectionRun::query()->sole()->status)->toBe(CollectionRunStatus::Collected)
        ->and(CollectionRun::query()->sole()->warehouse_dataset_version_id)->toBe($version->id);
});

test('repeating an unchanged lake collection reuses the latest version and records each attempt', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $service = app(WarehouseCollectionService::class);
    $input = warehouseInput($grant);

    $first = $service->collect($user, $input, UploadedFile::fake()->createWithContent('first.csv', "item,amount\nA,10"));
    $unchanged = $service->collect($user, $input, UploadedFile::fake()->createWithContent('again.csv', "item,amount\nA,10"));
    $corrected = $service->collect($user, $input, UploadedFile::fake()->createWithContent('corrected.csv', "item,amount\nA,11"));
    $repeatedCorrection = $service->collect($user, $input, UploadedFile::fake()->createWithContent('again.csv', "item,amount\nA,11"));

    expect($unchanged->id)->toBe($first->id)
        ->and($corrected->id)->not->toBe($first->id)
        ->and($corrected->version_number)->toBe(2)
        ->and($repeatedCorrection->id)->toBe($corrected->id)
        ->and(WarehouseDatasetVersion::query()->count())->toBe(2)
        ->and(CollectionRun::query()->orderBy('id')->pluck('status')->all())->toBe([
            CollectionRunStatus::Collected, CollectionRunStatus::Unchanged,
            CollectionRunStatus::Collected, CollectionRunStatus::Unchanged,
        ])
        ->and(CollectionRun::query()->latest('id')->firstOrFail()->warehouse_dataset_version_id)->toBe($corrected->id);
    Storage::disk(config('filesystems.default'))->assertExists([$first->file_path, $corrected->file_path]);
});

test('a collector can use the selected active pipeline for their authorized source', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $selected = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $other = SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id, 'status' => 'ACTIVE', 'version' => 'v2',
    ]);
    SourceIngestionPipelineStep::create([
        'source_ingestion_pipeline_id' => $other->id, 'position' => 1,
        'adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => [],
    ]);

    $version = app(WarehouseCollectionService::class)->collect($user, [
        ...warehouseInput($grant), 'pipeline_id' => $selected->id,
    ], UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,10"));

    expect($version->source_ingestion_pipeline_id)->toBe($selected->id);
});

test('a file upload adapter accepts a file through a configured collection pipeline', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id, 'status' => 'ACTIVE', 'version' => 'v2',
    ]);
    foreach (['file_upload', 'file_parser'] as $position => $adapter) {
        SourceIngestionPipelineStep::create([
            'source_ingestion_pipeline_id' => $pipeline->id, 'position' => $position + 1,
            'adapter_key' => $adapter, 'adapter_version' => '1.0.0', 'configuration' => [],
        ]);
    }

    $version = app(WarehouseCollectionService::class)->collect($user, [
        ...warehouseInput($grant), 'pipeline_id' => $pipeline->id,
    ], UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,10"));

    expect($version->status)->toBe('PRESERVED')->and($version->preview)->toBe([])
        ->and(Storage::disk(config('filesystems.default'))->get($version->file_path))->toBe("item,amount\nA,10");
});

test('a collector cannot run a pipeline belonging to a different source', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $otherPipeline = SourceIngestionPipeline::factory()->create(['status' => 'ACTIVE']);

    expect(fn () => app(WarehouseCollectionService::class)->collect($user, [
        ...warehouseInput($grant), 'pipeline_id' => $otherPipeline->id,
    ], UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,10")))
        ->toThrow(ValidationException::class);
    expect(CollectionRun::query()->count())->toBe(0);
});

test('a collector chooses an authorized source and pipeline on the collection page', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $pipeline->steps()->update(['position' => 2]);
    SourceIngestionPipelineStep::create([
        'source_ingestion_pipeline_id' => $pipeline->id, 'position' => 1,
        'adapter_key' => 'file_upload', 'adapter_version' => '1.0.0', 'configuration' => [],
    ]);

    Livewire::actingAs($user)->test('pages::warehouse.datasets.create')
        ->set('grantId', $grant->id)->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Budget extract')->set('coverage', '2024')
        ->set('concept', 'budget')->set('period', '2024')->set('geography', 'national')
        ->set('file', UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,10"))
        ->call('save')->assertHasNoErrors();

    $version = WarehouseDatasetVersion::query()->sole();
    expect($version->source_ingestion_pipeline_id)->toBe($pipeline->id);
    $this->actingAs($user)->get(route('warehouse.datasets.show', $version))
        ->assertSuccessful()->assertSee('Budget extract')->assertDontSee('Dataset editions');
    $this->get(route('warehouse.datasets.index'))
        ->assertSuccessful()->assertSee('Budget extract')->assertSee('Collect correction')
        ->assertSee(route('warehouse.datasets.correction', $version))->assertDontSee('Parsing preview');
});

test('a manager builds a file upload pipeline for an authorized collector to use', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $collector = User::factory()->create();
    $grant = warehouseGrant($collector);
    $pipelines = app(SourceIngestionPipelineService::class);
    $pipeline = $pipelines->create($manager, [
        'data_source_id' => $grant->data_source_id, 'name' => 'Manual register', 'version' => 'v2',
        'steps' => [
            ['adapter_key' => 'file_upload', 'adapter_version' => '1.0.0', 'configuration' => []],
        ],
    ]);
    $pipelines->activate($manager, $pipeline);

    Livewire::actingAs($collector)->test('pages::warehouse.datasets.create')
        ->set('grantId', $grant->id)->assertSee('Manual register')
        ->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Register')->set('coverage', '2024')
        ->set('concept', 'budget')->set('period', '2024')->set('geography', 'national')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic"))
        ->call('save')->assertHasNoErrors();

    expect(WarehouseDatasetVersion::query()->sole()->source_ingestion_pipeline_id)->toBe($pipeline->id);
});

test('an upload-only pipeline preserves arbitrary bytes and defers parsing to processing', function (string $filename, string $bytes, bool $canParse) {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $collector = User::factory()->create();
    $grant = warehouseGrant($collector);
    $grant->update(['operations' => ['access', 'staging', 'transformation']]);
    $pipelines = app(SourceIngestionPipelineService::class);
    $pipeline = $pipelines->create($manager, [
        'data_source_id' => $grant->data_source_id, 'name' => 'Preserve original', 'version' => 'v2',
        'steps' => [['adapter_key' => 'file_upload', 'adapter_version' => '1.0.0', 'configuration' => []]],
    ]);
    $pipelines->activate($manager, $pipeline);
    $lake = app(WarehouseCollectionService::class);
    $version = $lake->collect($collector, [...warehouseInput($grant), 'pipeline_id' => $pipeline->id],
        UploadedFile::fake()->createWithContent($filename, $bytes));

    expect($version->status)->toBe('PRESERVED')
        ->and($version->preview)->toBe([])
        ->and($version->findings)->toBe([])
        ->and($version->checksum)->toBe(hash('sha256', $bytes))
        ->and($version->pipeline_manifest['byte_size'])->toBe(strlen($bytes))
        ->and(Storage::disk(config('filesystems.default'))->get($version->file_path))->toBe($bytes);
    if ($canParse) {
        expect($lake->processingRecords($collector, $version))->toHaveCount(1);
    } else {
        expect(fn () => $lake->processingRecords($collector, $version))->toThrow(ValidationException::class);
    }
    expect($version->fresh()->status)->toBe('PRESERVED');
})->with([
    'valid CSV' => ['register.csv', "id,name\n1,Clinic", true],
    'malformed JSON' => ['extract.json', '{not valid JSON', false],
    'PDF' => ['document.pdf', "%PDF-1.4\x00original", false],
    'binary file' => ['archive.bin', "\x00\xff\x01", false],
]);

test('a collector cannot submit without an authorized source or pipeline', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::warehouse.datasets.create')
        ->set('seriesName', 'Unassigned')->set('coverage', '2024')
        ->set('file', UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,10"))
        ->call('save')->assertHasErrors(['grantId', 'pipelineId']);

    expect(WarehouseDatasetVersion::query()->count())->toBe(0);
});

test('a collector cannot use a source grant assigned to someone else', function () {
    Storage::fake(config('filesystems.default'));
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $grant = warehouseGrant($owner);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();

    Livewire::actingAs($other)->test('pages::warehouse.datasets.create')
        ->set('grantId', $grant->id)->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Budget')->set('coverage', '2024')
        ->set('concept', 'budget')->set('period', '2024')->set('geography', 'national')
        ->set('file', UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,10"))
        ->call('save')->assertForbidden();

    expect(WarehouseDatasetVersion::query()->count())->toBe(0);
});

test('a correction uses an authorized pipeline and preserves the original edition', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $original = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant),
        UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,10"));

    Livewire::actingAs($user)->test('pages::warehouse.datasets.correction', ['corrects' => $original->id])
        ->set('pipelineId', $pipeline->id)
        ->set('concept', 'tampered')
        ->set('file', UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,11"))
        ->call('save')->assertHasNoErrors();

    $correction = WarehouseDatasetVersion::query()->latest('id')->firstOrFail();
    expect($correction->warehouse_dataset_edition_id)->toBe($original->warehouse_dataset_edition_id)
        ->and($correction->version_number)->toBe(2)
        ->and(Storage::disk(config('filesystems.default'))->get($original->file_path))->toBe("item,amount\nA,10");
});

test('corrections stay in their coverage edition without replacing other editions or selecting current automatically', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $service = app(WarehouseCollectionService::class);
    $march = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('march.csv', "item,amount\nA,10"));
    $april = $service->collect($user, [...warehouseInput($grant), 'coverage' => 'April 2024'], UploadedFile::fake()->createWithContent('april.csv', "item,amount\nA,20"));
    $correction = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('march-fixed.csv', "item,amount\nA,11"));

    expect($correction->version_number)->toBe(2)
        ->and($correction->warehouse_dataset_edition_id)->toBe($march->warehouse_dataset_edition_id)
        ->and($april->warehouse_dataset_edition_id)->not->toBe($march->warehouse_dataset_edition_id)
        ->and(Storage::disk(config('filesystems.default'))->get($march->file_path))->toBe("item,amount\nA,10")
        ->and(Storage::disk(config('filesystems.default'))->get($april->file_path))->toBe("item,amount\nA,20")
        ->and($march->edition->fresh()->current_version_id)->toBeNull();
    expect(fn () => $march->update(['status' => 'UNREADABLE']))->toThrow(LogicException::class);
});

test('collected dataset listings distinguish edition versions from unique workflow input version IDs', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $service = app(WarehouseCollectionService::class);
    $march = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('march.csv', "department,amount\nClinic,3"));
    $april = $service->collect($user, [...warehouseInput($grant), 'coverage' => 'April 2024'], UploadedFile::fake()->createWithContent('april.csv', "department,amount\nClinic,4"));

    expect($march->version_number)->toBe(1)
        ->and($april->version_number)->toBe(1)
        ->and($march->id)->not->toBe($april->id);

    $this->actingAs($user)->get(route('warehouse.datasets.index'))
        ->assertSuccessful()
        ->assertSee('Edition version')
        ->assertSee('Version ID #'.$march->id)
        ->assertSee('Version ID #'.$april->id);
    $this->get(route('warehouse.datasets.show', $april))
        ->assertSuccessful()
        ->assertSee('Version ID #'.$april->id);
});

test('messy and unsupported inputs are preserved without attempting to parse them', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $service = app(WarehouseCollectionService::class);
    $messy = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('messy.csv', "item,amount\nA,10\nB"));
    $unsupported = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('document.pdf', '%PDF-1.4'));

    expect($messy->status)->toBe('PRESERVED')->and($messy->preview)->toBe([])
        ->and($messy->findings)->toBe([])
        ->and($unsupported->status)->toBe('PRESERVED');
    expect(Storage::disk(config('filesystems.default'))->get($unsupported->file_path))->toBe('%PDF-1.4');
});

test('legacy aggregation is surfaced for reconfiguration and never changes collected rows', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    SourceIngestionPipelineStep::create(['source_ingestion_pipeline_id' => $pipeline->id, 'position' => 2,
        'adapter_key' => 'aggregation', 'adapter_version' => '1.0.0', 'configuration' => ['target_level' => 'national']]);

    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,5\nA,6"));

    expect($version->status)->toBe('PRESERVED')->and($version->preview)->toBe([])
        ->and(Storage::disk(config('filesystems.default'))->get($version->file_path))->toBe("item,amount\nA,5\nA,6");
});

test('unauthorized and cross-country actors cannot collect or read versions', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $service = app(WarehouseCollectionService::class);
    $version = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,5"));

    expect(fn () => $service->collect(User::factory()->create(), warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,5")))->toThrow(AuthorizationException::class);
    expect(fn () => $service->view(User::factory()->create(), $version))->toThrow(HttpException::class);
    expect(fn () => $service->selectCurrent($user, $version->edition, $version))->toThrow(HttpException::class);
});

test('warehouse screens expose assigned collections but deny unassigned version details and downloads', function () {
    Storage::fake(config('filesystems.default'));
    $contributor = User::factory()->create();
    $grant = warehouseGrant($contributor);
    $version = app(WarehouseCollectionService::class)->collect($contributor, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,5"));

    $this->actingAs($contributor)->get(route('warehouse.datasets.index'))
        ->assertSuccessful()->assertSee('Collected datasets')->assertDontSee('>Preserved<', false);
    $this->get(route('warehouse.datasets.show', $version->id))
        ->assertSuccessful()->assertSee('Preview data')
        ->assertSee('Processing runs using this version')
        ->assertSee('No processing runs you can access have used this version yet.')
        ->assertDontSee('Standardize this version')
        ->assertDontSee('>Preserved<', false);
    $this->get(route('warehouse.datasets.download', $version->id))->assertSuccessful();
    $this->actingAs(User::factory()->create())->get(route('warehouse.datasets.show', $version->id))->assertForbidden();
    $this->get(route('warehouse.datasets.download', $version->id))->assertForbidden();
});

test('the original download link uses a browser download instead of Livewire navigation', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant),
        UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,5"));

    $this->actingAs($user);
    $html = $this->get(route('warehouse.datasets.show', $version))->assertSuccessful()->getContent();
    preg_match('/<a\b[^>]*href="'.preg_quote(route('warehouse.datasets.download', $version), '/').'"[^>]*>/', $html, $links);

    expect($links)->toHaveCount(1)
        ->and($links[0])->not->toContain('wire:navigate');
    $this->get(route('warehouse.datasets.download', $version))->assertSuccessful()->assertDownload('budget.csv');
});

test('a collector can see the collect source action on the dataset index', function () {
    $collector = User::factory()->create();

    $this->actingAs($collector)->get(route('warehouse.datasets.index'))
        ->assertSuccessful()
        ->assertSee('Collect a source')
        ->assertSee(route('warehouse.datasets.create'));
});

test('a manager can explicitly select preserved versions without requiring structural validation', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $grant = warehouseGrant($manager);
    $service = app(WarehouseCollectionService::class);
    $ready = $service->collect($manager, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,5"));
    $blocked = $service->collect($manager, warehouseInput($grant), UploadedFile::fake()->createWithContent('bad.csv', "item,amount\nA,5\nB"));

    $service->selectCurrent($manager, $ready->edition, $blocked);
    expect($ready->edition->fresh()->current_version_id)->toBe($blocked->id);
    $service->selectCurrent($manager, $ready->edition, $ready);
    expect($ready->edition->fresh()->current_version_id)->toBe($ready->id);
});

test('an assigned API pipeline acquires and preserves structured data without requiring NHA fields', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $pipeline->steps()->delete();
    SourceIngestionPipelineStep::create(['source_ingestion_pipeline_id' => $pipeline->id, 'position' => 1,
        'adapter_key' => 'api_pull', 'adapter_version' => '1.0.0', 'configuration' => ['connection' => 'warehouse', 'path' => '/budget', 'format' => 'JSON']]);
    SourceIngestionPipelineStep::create(['source_ingestion_pipeline_id' => $pipeline->id, 'position' => 2,
        'adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []]);
    config(['services.ingestion_api_connections.warehouse' => ['base_url' => 'https://source.example.test']]);
    Http::preventStrayRequests();
    Http::fake(['source.example.test/budget' => Http::response(['records' => [['department' => 'Hospital', 'allocated' => 125]]])]);

    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), sourceMetadata: [
        'period_type' => 'calendar_year', 'vintage' => '2024', 'extracted_at' => '2025-01-12 08:30:00',
        'format' => 'JSON', 'concepts' => ['budget'], 'period' => '2024', 'geography' => 'national',
    ]);

    expect($version->status)->toBe('PRESERVED')->and($version->preview)->toBe([])
        ->and($version->pipeline_manifest['acquisition']['adapter'])->toBe('api_pull');
    Storage::disk(config('filesystems.default'))->assertExists($version->file_path);
    expect(app(WarehouseCollectionService::class)->previewSample($user, $version)['rows'][0]['department'])->toBe('Hospital');

    $unchanged = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), sourceMetadata: [
        'period_type' => 'calendar_year', 'vintage' => '2024', 'extracted_at' => '2025-01-12 08:30:00',
        'format' => 'JSON', 'concepts' => ['budget'], 'period' => '2024', 'geography' => 'national',
    ]);
    expect($unchanged->id)->toBe($version->id)
        ->and(WarehouseDatasetVersion::query()->count())->toBe(1)
        ->and(CollectionRun::query()->latest('id')->firstOrFail()->status)->toBe(CollectionRunStatus::Unchanged);
    Http::assertSentCount(2);
});

test('a failed API collection records its attempt without creating a lake version', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $pipeline->steps()->delete();
    $pipeline->steps()->create([
        'position' => 1, 'adapter_key' => 'api_pull', 'adapter_version' => '1.0.0',
        'configuration' => ['connection' => 'warehouse', 'path' => '/budget', 'format' => 'JSON'],
    ]);
    config(['services.ingestion_api_connections.warehouse' => ['base_url' => 'https://source.example.test']]);
    Http::fake(['source.example.test/budget' => Http::response('unavailable', 503)]);

    expect(fn () => app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), sourceMetadata: [
        'period_type' => 'calendar_year', 'vintage' => '2024', 'extracted_at' => '2025-01-12 08:30:00',
        'format' => 'JSON', 'concepts' => ['budget'], 'period' => '2024', 'geography' => 'national',
    ]))
        ->toThrow(ValidationException::class);
    expect(WarehouseDatasetVersion::query()->count())->toBe(0)
        ->and(CollectionRun::query()->sole()->status)->toBe(CollectionRunStatus::Failed)
        ->and(CollectionRun::query()->sole()->failure_code)->toBe('ACQUISITION_FAILED')
        ->and(CollectionRun::query()->sole()->completed_at)->not->toBeNull();
});

test('a direct API collection without source metadata cannot acquire data or record an attempt', function () {
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $pipeline->steps()->delete();
    $pipeline->steps()->create([
        'position' => 1, 'adapter_key' => 'api_pull', 'adapter_version' => '1.0.0',
        'configuration' => ['connection' => 'warehouse', 'path' => '/budget', 'format' => 'JSON'],
    ]);
    Http::fake();

    expect(fn () => app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant)))
        ->toThrow(ValidationException::class);
    expect(fn () => app(WarehouseCollectionService::class)->collect($user, [
        ...warehouseInput($grant), 'provenance_uri' => null,
    ], sourceMetadata: [
        'provenance_uri' => 'https://untrusted.example.test',
        'period_type' => 'calendar_year', 'vintage' => '2024', 'extracted_at' => '2025-01-12',
        'format' => 'JSON', 'concepts' => ['budget'], 'period' => '2024', 'geography' => 'national',
    ]))->toThrow(ValidationException::class);
    Http::assertNothingSent();
    expect(CollectionRun::query()->count())->toBe(0);

    Livewire::actingAs($user)->test('pages::warehouse.datasets.create')
        ->set('grantId', $grant->id)->set('pipelineId', $pipeline->id)
        ->assertSee('Go to source intake')
        ->assertDontSee('Collect source</button>', false);
});

test('a contributor can execute the assigned pipeline from the warehouse screen', function () {
    Storage::fake(config('filesystems.default'));
    $contributor = User::factory()->create();
    $grant = warehouseGrant($contributor);

    Livewire::actingAs($contributor)->test('pages::warehouse.datasets.create')
        ->set('grantId', $grant->id)->set('pipelineId', $grant->dataSource->ingestionPipelines()->firstOrFail()->id)
        ->set('seriesName', 'Budget extract')->set('coverage', 'March 2024')
        ->set('concept', 'budget')->set('period', '2024')->set('geography', 'national')
        ->set('file', UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nHospital,125"))
        ->call('save')->assertHasNoErrors();

    expect(WarehouseDatasetVersion::query()->firstOrFail()->status)->toBe('PRESERVED');

    $version = WarehouseDatasetVersion::query()->sole();
    Livewire::actingAs($contributor)->test('pages::warehouse.datasets.create')
        ->set('grantId', $grant->id)->set('pipelineId', $grant->dataSource->ingestionPipelines()->firstOrFail()->id)
        ->set('seriesName', 'Budget extract')->set('coverage', 'March 2024')
        ->set('concept', 'budget')->set('period', '2024')->set('geography', 'national')
        ->set('file', UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nHospital,125"))
        ->call('save')->assertHasNoErrors()->assertRedirect(route('warehouse.datasets.show', $version));
    $this->actingAs($contributor)->get(route('warehouse.datasets.show', $version))
        ->assertSuccessful()->assertSee('No new data');
});

test('quoted multiline CSV and late structural errors do not affect preservation', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $service = app(WarehouseCollectionService::class);
    $multiline = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('quoted.csv', "item,notes\nA,\"one\ntwo\""));
    $rows = implode('', array_fill(0, 11, "A,5\n"));
    $lateError = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('late.csv', "item,amount\n".$rows.'B'));

    expect($multiline->status)->toBe('PRESERVED')->and($multiline->preview)->toBe([])
        ->and($lateError->status)->toBe('PRESERVED')->and($lateError->preview)->toBe([]);
});

test('a file with a misleading supported extension cannot become ready', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('fake.csv', '%PDF-1.4 invalid'));

    expect($version->status)->toBe('PRESERVED')->and($version->findings)->toBe([]);
});

test('an XLSX extract remains intact without a collection preview', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $temporaryPath = tempnam('/tmp/opencode', 'warehouse-');
    $path = $temporaryPath.'.xlsx';
    $writer = SimpleExcelWriter::create($path);
    foreach (range(1, 12) as $number) {
        $writer->addRow(['department' => 'Hospital '.$number, 'allocation' => $number * 10]);
    }
    $writer->close();
    $original = file_get_contents($path);
    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.xlsx', $original));
    unlink($path);
    unlink($temporaryPath);

    expect($version->status)->toBe('PRESERVED')->and($version->preview)->toBe([])
        ->and(Storage::disk(config('filesystems.default'))->get($version->file_path))->toBe($original);
    expect(app(WarehouseCollectionService::class)->previewSample($user, $version)['rows'])->toHaveCount(10);
});

test('withdrawn source authorization removes catalogue and blocks preview and original download', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,5"));
    $grant->update(['status' => 'REVOKED']);

    expect(app(WarehouseCollectionService::class)->catalogue($user))->toBeEmpty();
    $this->actingAs($user)->get(route('warehouse.datasets.show', $version->id))->assertForbidden();
    $this->get(route('warehouse.datasets.download', $version->id))->assertForbidden();
    Storage::disk(config('filesystems.default'))->assertExists($version->file_path);
});

test('legacy parser configuration is retained for processing but not executed during collection', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $pipeline->steps()->firstOrFail()->update(['configuration' => [
        'allowed_formats' => ['CSV'], 'header_row' => 2, 'field_mapping' => ['label' => 'department'],
    ]]);

    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', "Report title\ndepartment,allocated\nHospital,125"));

    expect($version->status)->toBe('PRESERVED')->and($version->preview)->toBe([])
        ->and($version->pipeline_manifest['parser_configuration']['header_row'])->toBe(2);
});

test('a grant-backed source shows a bounded sample only after requesting a preview', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $rows = implode('', array_fill(0, 12, "Hospital,125\n"));
    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant),
        UploadedFile::fake()->createWithContent('budget.csv', "department,allocated\n".$rows));

    $this->actingAs($user)->get(route('warehouse.datasets.index'))
        ->assertSuccessful()->assertSee('Preview')->assertSee('Budget extract');
    $this->get(route('warehouse.datasets.show', $version))->assertSuccessful()
        ->assertSee('Preview data')->assertDontSee('Hospital')->assertDontSee('Data preview');

    Livewire::actingAs($user)->test('pages::warehouse.datasets.show', ['version' => $version->id])
        ->call('openPreview')->assertSee('Preview: Budget extract')->assertSee('Hospital')->assertSee('125')
        ->call('closePreview')->assertDontSee('Preview: Budget extract');
    Livewire::actingAs($user)->test('pages::warehouse.datasets.index')
        ->call('openPreview', $version->id, 'desktop')->assertSee('Preview: Budget extract')->assertSee('Hospital')
        ->call('closePreview')->assertDontSee('Preview: Budget extract')
        ->call('openPreview', $version->id, 'mobile')->assertSee('Hospital');
    Livewire::actingAs(User::factory()->create())->test('pages::warehouse.datasets.index')
        ->call('openPreview', $version->id)->assertForbidden();

    expect(app(WarehouseCollectionService::class)->previewSample($user, $version)['rows'])->toHaveCount(10)
        ->and($version->fresh()->preview)->toBe([]);
});

test('a requested sample uses the saved parser configuration', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $pipeline->steps()->firstOrFail()->update(['configuration' => [
        'header_row' => 2, 'field_mapping' => ['label' => 'department'],
    ]]);
    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant),
        UploadedFile::fake()->createWithContent('budget.csv', "Report title\ndepartment,allocated\nHospital,125"));

    $sample = app(WarehouseCollectionService::class)->previewSample($user, $version);
    expect($sample['rows'][0]['label'])->toBe('Hospital')
        ->and($sample['rows'][0]['allocated'])->toBe('125');
});

test('a withdrawn or oversized source never exposes sample rows', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $grant = warehouseGrant($manager);
    $version = app(WarehouseCollectionService::class)->collect($manager, warehouseInput($grant),
        UploadedFile::fake()->createWithContent('budget.csv', "department,allocated\nHospital,125"));
    $service = app(WarehouseCollectionService::class);

    Storage::disk($version->storageDisk())->put($version->file_path, str_repeat('x', 5 * 1024 * 1024 + 1));
    expect($service->previewSample($manager, $version)['reason'])->toContain('too large');

    $grant->update(['status' => 'REVOKED']);
    expect($service->previewSample($manager, $version)['rows'])->toBe([])
        ->and($service->previewSample($manager, $version)['reason'])->toContain('withdrawn');
    $this->actingAs($manager)->get(route('warehouse.datasets.show', $version))
        ->assertSuccessful()->assertSee('Preview data')->assertDontSee('Download original');
    Livewire::actingAs($manager)->test('pages::warehouse.datasets.show', ['version' => $version->id])
        ->call('openPreview')->assertSee('Preview unavailable')->assertDontSee('Hospital');
});

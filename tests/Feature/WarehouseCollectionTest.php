<?php

use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipelineStep;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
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

test('collection preserves raw generic rows without requiring an accounting round or starting processing', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $raw = "department,allocated,notes\nHospital,125,March\n";

    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', $raw));

    expect($version->status)->toBe('READY')
        ->and($version->preview[0]['allocated'])->toBe('125')
        ->and($version->edition->current_version_id)->toBeNull()
        ->and($version->pipeline_manifest['pipeline_version'])->toBe('v1')
        ->and(WarehouseDatasetVersion::count())->toBe(1);
    expect(Storage::disk(config('filesystems.default'))->get($version->file_path))->toBe($raw);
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
        ->and($march->fresh()->preview[0]['amount'])->toBe('10')
        ->and($april->fresh()->preview[0]['amount'])->toBe('20')
        ->and($march->edition->fresh()->current_version_id)->toBeNull();
    expect(fn () => $march->update(['status' => 'UNREADABLE']))->toThrow(LogicException::class);
});

test('messy inputs retain readable preview and findings while unsupported inputs cannot be ready', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = warehouseGrant($user);
    $service = app(WarehouseCollectionService::class);
    $messy = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('messy.csv', "item,amount\nA,10\nB"));
    $unsupported = $service->collect($user, warehouseInput($grant), UploadedFile::fake()->createWithContent('document.pdf', '%PDF-1.4'));

    expect($messy->status)->toBe('NEEDS_ATTENTION')->and($messy->preview)->toHaveCount(1)
        ->and($messy->findings[0])->toContain('column count')
        ->and($unsupported->status)->toBe('UNREADABLE');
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

    expect($version->status)->toBe('NEEDS_ATTENTION')->and($version->preview)->toHaveCount(2)
        ->and(implode(' ', $version->findings))->toContain('reconfigure');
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

    $this->actingAs($contributor)->get(route('warehouse.datasets.index'))->assertSuccessful()->assertSee('Collected datasets');
    $this->get(route('warehouse.datasets.show', $version->id))->assertSuccessful()->assertSee('Parsing preview');
    $this->get(route('warehouse.datasets.download', $version->id))->assertSuccessful();
    $this->actingAs(User::factory()->create())->get(route('warehouse.datasets.show', $version->id))->assertForbidden();
    $this->get(route('warehouse.datasets.download', $version->id))->assertForbidden();
});

test('a manager explicitly selects a ready version and cannot select a structurally blocked one', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $grant = warehouseGrant($manager);
    $service = app(WarehouseCollectionService::class);
    $ready = $service->collect($manager, warehouseInput($grant), UploadedFile::fake()->createWithContent('budget.csv', "item,amount\nA,5"));
    $blocked = $service->collect($manager, warehouseInput($grant), UploadedFile::fake()->createWithContent('bad.csv', "item,amount\nA,5\nB"));

    expect(fn () => $service->selectCurrent($manager, $ready->edition, $blocked))->toThrow(ValidationException::class);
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

    $version = app(WarehouseCollectionService::class)->collect($user, warehouseInput($grant));

    expect($version->status)->toBe('READY')->and($version->preview[0]['department'])->toBe('Hospital')
        ->and($version->pipeline_manifest['acquisition']['adapter'])->toBe('api_pull');
    Storage::disk(config('filesystems.default'))->assertExists($version->file_path);
});

test('a contributor can execute the assigned pipeline from the warehouse screen', function () {
    Storage::fake(config('filesystems.default'));
    $contributor = User::factory()->create();
    $grant = warehouseGrant($contributor);

    Livewire::actingAs($contributor)->test('pages::warehouse.datasets.index')
        ->set('grantId', $grant->id)
        ->set('seriesName', 'Budget extract')->set('coverage', 'March 2024')
        ->set('concept', 'budget')->set('period', '2024')->set('geography', 'national')
        ->set('file', UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nHospital,125"))
        ->call('collect')->assertHasNoErrors()->assertSee('Parsing preview');

    expect(WarehouseDatasetVersion::query()->firstOrFail()->status)->toBe('READY');
});

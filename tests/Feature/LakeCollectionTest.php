<?php

use App\Models\DataSource;
use App\Models\SourceIngestionPipeline;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\SourceIngestionPipelineService;
use Database\Seeders\ApplicationRolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('a configured acquisition pipeline collects original data without a grant or accounting round', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    Http::preventStrayRequests();
    $contents = "provider,name\r\n1,Clinic A\r\n";
    Http::fake(['source.example.test/register' => Http::response($contents)]);
    config(['services.ingestion_api_connections.register' => ['base_url' => 'https://source.example.test']]);
    $user = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['country_code' => $user->country_code]);
    $service = app(SourceIngestionPipelineService::class);
    $pipeline = $service->create($user, [
        'data_source_id' => $source->id, 'name' => 'Register collection', 'description' => null, 'version' => 'v1',
        'steps' => [
            ['adapter_key' => 'api_pull', 'adapter_version' => '1.0.0', 'configuration' => ['connection' => 'register', 'path' => '/register', 'format' => 'CSV']],
            ['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []],
        ],
    ]);
    $service->activate($user, $pipeline);

    $this->actingAs($user);
    Livewire::test('pages::warehouse.datasets.create')
        ->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Provider register')
        ->set('coverage', '2026')
        ->call('save')
        ->assertHasNoErrors();

    $version = WarehouseDatasetVersion::query()->sole();
    expect(Storage::disk('local')->get($version->file_path))->toBe($contents)
        ->and($version->source_authorization_grant_id)->toBeNull()
        ->and($version->pipeline_manifest['acquisition']['adapter'])->toBe('api_pull')
        ->and($version->pipeline_manifest)->toHaveKey('parser_version')
        ->and($version->preview[0]['name'])->toBe('Clinic A');
    $this->get(route('warehouse.datasets.show', $version))->assertSuccessful()->assertSee('Provider register');

    Livewire::test('pages::warehouse.datasets.create')
        ->set('pipelineId', $pipeline->id)->set('seriesName', 'Provider register')
        ->set('coverage', '2026')->call('save')->assertHasNoErrors();
    expect(WarehouseDatasetVersion::query()->orderBy('version_number')->pluck('version_number')->all())->toBe([1, 2]);
});

test('pipeline retrieval failures are reported without creating a lake dataset', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake(['source.example.test/*' => Http::response('Unavailable', 503)]);
    config(['services.ingestion_api_connections.register' => ['base_url' => 'https://source.example.test']]);
    $user = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['country_code' => $user->country_code]);
    $service = app(SourceIngestionPipelineService::class);
    $pipeline = $service->create($user, [
        'data_source_id' => $source->id, 'name' => 'Unavailable register', 'description' => null, 'version' => 'v1',
        'steps' => [
            ['adapter_key' => 'api_pull', 'adapter_version' => '1.0.0', 'configuration' => ['connection' => 'register', 'path' => '/register', 'format' => 'CSV']],
            ['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []],
        ],
    ]);
    $service->activate($user, $pipeline);
    $this->actingAs($user);
    Livewire::test('pages::warehouse.datasets.create')->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Register')->set('coverage', '2026')->call('save')
        ->assertHasErrors(['payload'])->assertSee('The API source could not be retrieved.');
    expect(WarehouseDatasetVersion::query()->count())->toBe(0);
});

test('a pipeline rejects a source format excluded by its configuration', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['country_code' => $user->country_code]);
    $service = app(SourceIngestionPipelineService::class);
    $pipeline = $service->create($user, [
        'data_source_id' => $source->id, 'name' => 'JSON only', 'description' => null, 'version' => 'v1',
        'steps' => [['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => ['allowed_formats' => ['JSON']]]],
    ]);
    $service->activate($user, $pipeline);
    $this->actingAs($user);

    Livewire::test('pages::warehouse.datasets.create')->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Register')->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "a\n1\n"))
        ->call('save')->assertHasErrors(['file']);
    expect(WarehouseDatasetVersion::query()->count())->toBe(0);
});

test('a file pipeline applies its parser configuration while preserving original bytes', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['country_code' => $user->country_code]);
    $service = app(SourceIngestionPipelineService::class);
    $pipeline = $service->create($user, [
        'data_source_id' => $source->id, 'name' => 'Register parser', 'description' => null, 'version' => 'v1',
        'steps' => [['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => [
            'header_row' => 2, 'field_mapping' => ['facility' => 'name'],
        ]]],
    ]);
    $service->activate($user, $pipeline);
    $this->actingAs($user);
    $contents = "Register export\nid,name\n1,Clinic A\n";

    Livewire::test('pages::warehouse.datasets.create')->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Register')->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', $contents))
        ->call('save')->assertHasNoErrors();

    $version = WarehouseDatasetVersion::query()->sole();
    expect(Storage::disk('local')->get($version->file_path))->toBe($contents)
        ->and($version->preview[0]['facility'])->toBe('Clinic A')
        ->and($version->pipeline_manifest)->toHaveKey('parser_version');
    $this->get(route('warehouse.datasets.show', $version))->assertSee('Clinic A')->assertSee('facility');
});

test('a pipeline collected source can be corrected using the same collection pipeline', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['country_code' => $user->country_code]);
    $service = app(SourceIngestionPipelineService::class);
    $pipeline = $service->create($user, [
        'data_source_id' => $source->id, 'name' => 'Register parser', 'description' => null, 'version' => 'v1',
        'steps' => [['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => ['field_mapping' => ['facility' => 'name']]]],
    ]);
    $service->activate($user, $pipeline);
    $this->actingAs($user);
    Livewire::test('pages::warehouse.datasets.create')->set('pipelineId', $pipeline->id)->set('seriesName', 'Register')->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Old\n"))->call('save')->assertHasNoErrors();
    $first = WarehouseDatasetVersion::query()->sole();
    $this->get(route('warehouse.datasets.show', $first))->assertSee('Collect a correction');
    Livewire::test('pages::warehouse.datasets.create', ['corrects' => $first->id])
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,New\n"))->call('save')->assertHasNoErrors();
    $second = WarehouseDatasetVersion::query()->latest('id')->firstOrFail();
    expect($second->warehouse_dataset_edition_id)->toBe($first->warehouse_dataset_edition_id)
        ->and($second->version_number)->toBe(2)->and($second->preview[0]['facility'])->toBe('New')
        ->and(Storage::disk('local')->get($first->file_path))->toBe("id,name\n1,Old\n");
});

test('a correction uses the current pipeline when the original pipeline is retired', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['country_code' => $user->country_code]);
    $service = app(SourceIngestionPipelineService::class);
    $definition = ['data_source_id' => $source->id, 'name' => 'Register parser', 'description' => null, 'version' => 'v1', 'steps' => [['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []]]];
    $originalPipeline = $service->create($user, $definition);
    $service->activate($user, $originalPipeline);
    $this->actingAs($user);
    Livewire::test('pages::warehouse.datasets.create')->set('pipelineId', $originalPipeline->id)->set('seriesName', 'Register')->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Old\n"))->call('save')->assertHasNoErrors();
    $first = WarehouseDatasetVersion::query()->sole();
    $newPipeline = $service->create($user, [...$definition, 'version' => 'v2']);
    $service->activate($user, $newPipeline);
    Livewire::test('pages::warehouse.datasets.create', ['corrects' => $first->id])
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,New\n"))->call('save')->assertHasNoErrors();
    $second = WarehouseDatasetVersion::query()->latest('id')->firstOrFail();
    expect($second->warehouse_dataset_edition_id)->toBe($first->warehouse_dataset_edition_id)
        ->and($second->source_ingestion_pipeline_id)->toBe($newPipeline->id);
});

test('parser findings are visible without losing the collected original', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['country_code' => $user->country_code]);
    $service = app(SourceIngestionPipelineService::class);
    $pipeline = $service->create($user, [
        'data_source_id' => $source->id, 'name' => 'Register parser', 'description' => null, 'version' => 'v1',
        'steps' => [['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []]],
    ]);
    $service->activate($user, $pipeline);
    $this->actingAs($user);
    $contents = "id,name\n1\n";

    Livewire::test('pages::warehouse.datasets.create')->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Register')->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', $contents))
        ->call('save')->assertHasNoErrors();

    $version = WarehouseDatasetVersion::query()->sole();
    expect(Storage::disk('local')->get($version->file_path))->toBe($contents);
    $this->get(route('warehouse.datasets.show', $version))->assertSee('Row 2 has a different column count.');
});

test('a parser preview that cannot be encoded does not prevent preserving original source bytes', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['country_code' => $user->country_code]);
    $service = app(SourceIngestionPipelineService::class);
    $pipeline = $service->create($user, [
        'data_source_id' => $source->id, 'name' => 'Register parser', 'description' => null, 'version' => 'v1',
        'steps' => [['adapter_key' => 'file_parser', 'adapter_version' => '1.0.0', 'configuration' => []]],
    ]);
    $service->activate($user, $pipeline);
    $this->actingAs($user);
    $contents = "name\nCaf\xe9\n";

    Livewire::test('pages::warehouse.datasets.create')->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Register')->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', $contents))
        ->call('save')->assertHasNoErrors();

    $version = WarehouseDatasetVersion::query()->sole();
    expect(Storage::disk('local')->get($version->file_path))->toBe($contents);
    $this->get(route('warehouse.datasets.show', $version))->assertSee('The parser preview contains text that is not UTF-8.');
});

test('a user cannot execute a managed pipeline without permission', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    $manager = User::factory()->administrator()->create();
    $pipeline = SourceIngestionPipeline::factory()->create(['created_by_user_id' => $manager->id]);
    $this->actingAs(User::factory()->create(['country_code' => config('health_financing.instance.country_code')]));
    Livewire::test('pages::warehouse.datasets.create')->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Register')->set('coverage', '2026')->call('save')->assertForbidden();
});

test('a user collects and inspects original source material without a round or grant', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $contents = "provider,name\r\n1,Clinic A\r\n";
    $this->actingAs($user);

    Livewire::test('pages::warehouse.datasets.create')
        ->set('sourceName', 'Health facility register')
        ->set('seriesName', 'Provider register')
        ->set('coverage', '2026')
        ->set('provenanceUri', 'https://example.test/register')
        ->set('file', UploadedFile::fake()->createWithContent('providers.csv', $contents))
        ->call('save')
        ->assertHasNoErrors();

    $version = WarehouseDatasetVersion::query()->sole();
    $this->get(route('warehouse.datasets.show', $version))->assertSee('Provider register')->assertSee(hash('sha256', $contents));
    $this->get(route('warehouse.datasets.download', $version))->assertSuccessful()->assertDownload('providers.csv');
    $this->get('/data-lake/datasets/'.$version->id)->assertSuccessful()->assertSee('Provider register');
    $this->get('/data-lake/datasets/'.$version->id.'/download')->assertSuccessful()->assertDownload('providers.csv');
    expect(Storage::disk('local')->get($version->file_path))->toBe($contents);
});

test('original collections are private to their collector', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $collector = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $other = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $this->get(route('warehouse.datasets.index'))->assertRedirect();
    $this->actingAs($collector);
    Livewire::test('pages::warehouse.datasets.create')
        ->set('sourceName', 'Private register')
        ->set('seriesName', 'Private dataset')
        ->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "header\nvalue\n"))
        ->call('save')->assertHasNoErrors();
    $version = WarehouseDatasetVersion::query()->sole();

    $this->actingAs($other)->get(route('warehouse.datasets.show', $version))->assertForbidden();
    $this->get(route('warehouse.datasets.download', $version))->assertForbidden();
    $this->get('/data-lake/datasets/'.$version->id)->assertForbidden();
    $this->get('/data-lake/datasets/'.$version->id.'/download')->assertForbidden();
    $this->followingRedirects()->get('/warehouse/datasets/'.$version->id.'/download')->assertForbidden();
    $this->get(route('warehouse.datasets.index'))->assertDontSee('Private dataset');
});

test('unsafe and empty uploads produce an error without collecting a dataset', function (string $name, string $content) {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $this->actingAs(User::factory()->create(['country_code' => config('health_financing.instance.country_code')]));

    Livewire::test('pages::warehouse.datasets.create')
        ->set('sourceName', 'Source')
        ->set('seriesName', 'Dataset')
        ->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent($name, $content))
        ->call('save')->assertHasErrors(['file']);
    expect(WarehouseDatasetVersion::query()->count())->toBe(0);
})->with([
    'empty file' => ['empty.csv', ''],
    'unsupported type' => ['script.php', '<?php echo 1;'],
    'malformed json' => ['broken.json', '{"incomplete":'],
    'non-spreadsheet zip' => ['broken.xlsx', "PK\x05\x06".str_repeat("\x00", 18)],
]);

test('private collections belonging to others do not hide a managers own dataset', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $manager = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $manager->assignRole('administrator');
    $other = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $this->actingAs($manager);
    Livewire::test('pages::warehouse.datasets.create')
        ->set('sourceName', 'My source')
        ->set('seriesName', 'My dataset')
        ->set('coverage', '2026')
        ->set('file', UploadedFile::fake()->createWithContent('file.csv', "a\n1\n"))
        ->call('save')->assertHasNoErrors();
    $version = WarehouseDatasetVersion::query()->sole();
    for ($number = 2; $number <= 102; $number++) {
        $copy = $version->replicate();
        $copy->collected_by_user_id = $other->id;
        $copy->version_number = $number;
        $copy->save();
    }

    $this->get(route('warehouse.datasets.index'))->assertSuccessful()->assertSee('My dataset');
});

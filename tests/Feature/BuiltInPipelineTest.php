<?php

use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeDataset;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\BuiltInPipelineService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Warehouse\WarehouseCollectionService;
use Database\Seeders\ApplicationRolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('a collected version links to its eligible built-in processing input and warehouse result', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $this->actingAs($user);

    $this->get(route('warehouse.datasets.show', $version))
        ->assertSee('Prepare this version')
        ->assertSeeHtml('<span class="min-w-0 break-all">SHA-256:')
        ->assertSee(route('processing.pipelines.index', ['version' => $version->id]));
    $this->get(route('processing.pipelines.index', ['version' => $version->id]))
        ->assertSuccessful()->assertSee('configured collection pipelines')->assertSee('built-in');
    Livewire::withQueryParams(['version' => $version->id])
        ->test('pages::processing.pipelines.index')
        ->assertSet('versionId', $version->id)
        ->set('idColumn', 'id')->set('nameColumn', 'name')
        ->call('execute')->assertSee('Clinic')
        ->call('admit')->assertHasNoErrors()->assertSee('Inspect the dataset');
    $run = BuiltInPipelineRun::query()->sole();
    $dataset = ExchangeDataset::query()->sole();
    $this->get(route('processing.pipelines.runs.show', $run))
        ->assertSee(route('exchange.datasets.show', $dataset));
});

test('unavailable lake inputs are not preselected or disclosed by processing links', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $version = app(WarehouseCollectionService::class)->collectOriginal($owner, ['source_name' => 'Source', 'series_name' => 'Private providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $available = app(WarehouseCollectionService::class)->collectOriginal($other, ['source_name' => 'Source', 'series_name' => 'Available providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n2,Clinic\n"));
    $this->actingAs($other);

    Livewire::withQueryParams(['version' => $version->id])
        ->test('pages::processing.pipelines.index')
        ->assertSet('versionId', null)->assertSee('Lake version unavailable')->assertDontSee('Private providers')
        ->set('versionId', $available->id)->assertDontSee('Lake version unavailable');
    $this->get(route('warehouse.datasets.show', $version))->assertForbidden();
});

test('a user admits and discovers a prepared provider register without an accounting round', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $user->assignRole('exchange-analyst');
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n001,Clinic A\n"));
    $run = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);

    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index', ['run' => $run->id])
        ->call('admit')
        ->assertHasNoErrors()
        ->assertSee('Admitted to the Data warehouse');

    $this->get(route('exchange.datasets.index'))->assertSuccessful()->assertSee('Providers');
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->firstOrFail();
    $this->get(route('exchange.datasets.show', $dataset))->assertSuccessful()
        ->assertSee('Clinic A')->assertSee('provider_id')->assertSee($version->checksum)
        ->assertSee('not publicly published')->assertSee('fitness');
});

test('a user collects and explicitly prepares a correction without changing earlier results', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $grant->authorizedUsers()->attach($user);
    $pipeline = $grant->dataSource->ingestionPipelines()->firstOrFail();
    $this->actingAs($user);

    Livewire::test('pages::warehouse.datasets.create')
        ->set('grantId', $grant->id)->set('pipelineId', $pipeline->id)
        ->set('seriesName', 'Providers')->set('coverage', '2026')
        ->set('concept', 'budget')->set('period', '2024')->set('geography', 'national')
        ->set('fieldDescriptions', '[{"name":"id","meaning":"Identifier"},{"name":"name","meaning":"Name"}]')
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Old clinic\n"))
        ->call('save')->assertHasNoErrors();
    $first = WarehouseDatasetVersion::query()->sole();
    $firstRun = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $first->id, ['id_column' => 'id', 'name_column' => 'name']);
    Livewire::test('pages::processing.pipelines.index', ['run' => $firstRun->id])->call('admit')->assertHasNoErrors();
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $firstRun->id)->firstOrFail();

    $this->get(route('warehouse.datasets.show', $first))->assertSee('Collect a correction')->assertSee('Run #'.$firstRun->id);
    $this->get(route('warehouse.datasets.correction', $first->id))->assertSuccessful()->assertSee('New version of Providers');
    Livewire::test('pages::warehouse.datasets.correction', ['corrects' => $first->id])
        ->set('pipelineId', $pipeline->id)
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,New clinic\n"))
        ->call('save')->assertHasNoErrors();
    $second = WarehouseDatasetVersion::query()->latest('id')->firstOrFail();
    expect($second->warehouse_dataset_edition_id)->toBe($first->warehouse_dataset_edition_id)
        ->and($second->version_number)->toBe(2)
        ->and(Storage::disk(config('filesystems.default'))->get($first->file_path))->toBe("id,name\n1,Old clinic\n")
        ->and(BuiltInPipelineRun::query()->count())->toBe(1)
        ->and(ExchangeDataset::query()->count())->toBe(1);
    $this->get(route('exchange.datasets.show', $dataset))->assertSee('Old clinic')->assertDontSee('New clinic');

    Livewire::test('pages::processing.pipelines.index')->set('versionId', $second->id)
        ->set('idColumn', 'id')->set('nameColumn', 'name')->call('execute')->assertHasNoErrors()->assertSee('New clinic');
    $secondRun = BuiltInPipelineRun::query()->latest('id')->firstOrFail();
    $this->get(route('processing.pipelines.runs.show', $firstRun))->assertSee('Old clinic')->assertDontSee('New clinic');
    $this->get(route('exchange.datasets.show', $dataset))->assertSee('Old clinic')->assertDontSee('New clinic');
    $this->get(route('warehouse.datasets.index'))->assertSee('v1')->assertSee('v2');
    $this->get(route('warehouse.datasets.show', $second))->assertSee('Run #'.$secondRun->id);
});

test('an authorized user collects a grant backed correction with the original scope', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $first = app(WarehouseCollectionService::class)->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Providers', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'id', 'meaning' => 'Identifier'], ['name' => 'name', 'meaning' => 'Name']]], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Old\n"));
    $this->actingAs($user)->get(route('warehouse.datasets.show', $first))->assertSee('Collect a correction');
    Livewire::test('pages::warehouse.datasets.correction', ['corrects' => $first->id])
        ->set('pipelineId', $grant->dataSource->ingestionPipelines()->firstOrFail()->id)
        ->set('file', UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,New\n"))->call('save')->assertHasNoErrors();
    $second = WarehouseDatasetVersion::query()->latest('id')->firstOrFail();
    expect($second->warehouse_dataset_edition_id)->toBe($first->warehouse_dataset_edition_id)
        ->and($second->version_number)->toBe(2)->and($second->authorized_scope)->toBe($first->authorized_scope)
        ->and($second->source_authorization_grant_id)->toBe($grant->id);
    $grant->update(['operations' => ['access']]);
    $this->get(route('warehouse.datasets.show', $first))->assertDontSee('Collect a correction');
    $grant->update(['status' => 'REVOKED']);
    Livewire::test('pages::warehouse.datasets.correction', ['corrects' => $first->id])->assertForbidden();
});

test('a private correction cannot be collected by another user', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $first = app(WarehouseCollectionService::class)->collectOriginal($owner, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $this->actingAs($other)->get(route('warehouse.datasets.correction', $first->id))->assertForbidden();
    Livewire::test('pages::warehouse.datasets.correction', ['corrects' => $first->id])->assertForbidden();
});

test('failed and malformed outputs cannot be admitted', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $failed = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'missing', 'name_column' => 'name']);
    $malformed = BuiltInPipelineRun::create([
        'country_code' => $user->country_code, 'executed_by_user_id' => $user->id, 'warehouse_dataset_version_id' => $version->id,
        'pipeline' => 'provider-register', 'pipeline_version' => '1.0.0', 'configuration_version' => str_repeat('a', 64),
        'input_checksum' => $version->checksum, 'status' => 'SUCCEEDED', 'configuration' => ['id_column' => 'id', 'name_column' => 'name'], 'output' => [['data' => ['provider_id' => '', 'provider_name' => 'Clinic'], 'lineage' => ['record' => 1]]], 'findings' => [],
    ]);
    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index', ['run' => $failed->id])->call('admit')->assertHasErrors('admission');
    Livewire::test('pages::processing.pipelines.index', ['run' => $malformed->id])->call('admit')->assertHasErrors('admission');
    $this->get(route('exchange.datasets.index'))->assertDontSee('Providers');
});

test('admission is idempotent and private source access is enforced', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $owner = User::factory()->create();
    $owner->assignRole('exchange-analyst');
    $other = User::factory()->create(['country_code' => $owner->country_code]);
    $other->assignRole('exchange-analyst');
    $version = app(WarehouseCollectionService::class)->collectOriginal($owner, ['source_name' => 'Source', 'series_name' => 'Private providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $run = app(BuiltInPipelineService::class)->execute($owner, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    $this->actingAs($owner);
    Livewire::test('pages::processing.pipelines.index', ['run' => $run->id])->call('admit')->call('admit')->assertHasNoErrors();
    expect(ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->count())->toBe(1);
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->firstOrFail();
    expect(fn () => app(ExchangeDatasetService::class)->processingInput($owner, $dataset->id))->toThrow(ValidationException::class);
    $this->actingAs($other)->get(route('exchange.datasets.index'))->assertDontSee('Private providers');
    $this->get(route('exchange.datasets.show', $dataset))->assertForbidden();
    $this->get(route('exchange.datasets.export', $dataset))->assertForbidden();
    $this->get(route('processing.pipelines.runs.show', $run->id))->assertForbidden();
    expect(fn () => app(ExchangeDatasetService::class)->admitBuiltIn($other, $run))->toThrow(HttpException::class);
});

test('historical warehouse input runs remain inspectable only while source access is permitted', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $owner = User::factory()->create();
    $owner->assignRole('exchange-analyst');
    $other = User::factory()->create();
    $other->assignRole('exchange-analyst');
    $lakeVersion = app(WarehouseCollectionService::class)->collectOriginal($owner, ['source_name' => 'Source', 'series_name' => 'Private providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $builtInRun = app(BuiltInPipelineService::class)->execute($owner, 'provider-register', $lakeVersion->id, ['id_column' => 'id', 'name_column' => 'name']);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($owner, $builtInRun);
    $workflow = ProcessingWorkflow::create([
        'country_code' => $owner->country_code, 'created_by_user_id' => $owner->id, 'name' => 'Historical workflow', 'version' => 1,
        'inputs' => [['name' => 'providers', 'source' => 'exchange', 'default_version_id' => $dataset->id]],
        'steps' => [], 'outputs' => [], 'exchange' => [],
    ]);
    $run = ProcessingRun::create([
        'processing_workflow_id' => $workflow->id, 'executed_by_user_id' => $owner->id, 'country_code' => $owner->country_code,
        'status' => 'SUCCEEDED', 'configuration' => ['name' => $workflow->name, 'version' => 1, 'steps' => [], 'outputs' => []],
        'inputs' => ['providers' => ['source' => 'exchange', 'version_id' => $dataset->id, 'checksum' => 'historical']],
        'parameters' => [], 'processor_versions' => [], 'results' => ['providers' => $dataset->records], 'findings' => [],
    ]);

    $this->actingAs($owner)->get(route('processing.runs.show', $run))->assertSuccessful()->assertSee('Clinic');
    $this->actingAs($other)->get(route('processing.runs.show', $run))->assertForbidden();
    expect(fn () => app(ProcessingWorkflowService::class)->execute($owner, $workflow, []))
        ->toThrow(ValidationException::class, 'Data lake');
});

test('grant backed admission requires reuse and respects later revocation', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $version = app(WarehouseCollectionService::class)->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Grant providers', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $run = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index', ['run' => $run->id])->call('admit')->assertForbidden();
    $grant->update(['operations' => ['staging', 'access', 'transformation', 'reuse']]);
    Livewire::test('pages::processing.pipelines.index', ['run' => $run->id])->call('admit')->assertHasNoErrors();
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->firstOrFail();
    $this->get(route('exchange.datasets.show', $dataset))->assertSuccessful()->assertSee('Clinic');
    $grant->update(['status' => 'REVOKED']);
    $this->get(route('exchange.datasets.index'))->assertDontSee('Grant providers');
    $this->get(route('exchange.datasets.show', $dataset))->assertForbidden();
});

test('admitted corrections retain their prior contents and pinned provenance', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $lake = app(WarehouseCollectionService::class);
    $pipeline = app(BuiltInPipelineService::class);
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($user);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Providers', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'id', 'meaning' => 'Identifier'], ['name' => 'name', 'meaning' => 'Name']]];
    $first = $lake->collect($user, $attributes, UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Old clinic\n"));
    $firstRun = $pipeline->execute($user, 'provider-register', $first->id, ['id_column' => 'id', 'name_column' => 'name']);
    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index', ['run' => $firstRun->id])->call('admit')->assertHasNoErrors();
    $firstDataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $firstRun->id)->firstOrFail();

    $second = $lake->collect($user, $attributes, UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,New clinic\n"));
    $secondRun = $pipeline->execute($user, 'provider-register', $second->id, ['id_column' => 'id', 'name_column' => 'name']);
    Livewire::test('pages::processing.pipelines.index', ['run' => $secondRun->id])->call('admit')->assertHasNoErrors();
    $secondDataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $secondRun->id)->firstOrFail();

    $this->get(route('exchange.datasets.show', $firstDataset))->assertSuccessful()->assertSee('Old clinic')->assertDontSee('New clinic')->assertSee($first->checksum)->assertSee('Prepared 1 provider records.');
    $this->get(route('exchange.datasets.show', $secondDataset))->assertSuccessful()->assertSee('New clinic')->assertSee($second->checksum);
    expect($secondDataset->version_number)->toBe($firstDataset->version_number + 1);
});

test('catalogue permission is required and all admitted rows can be browsed without export permission', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create();
    $csv = "id,name\n".implode("\n", array_map(fn (int $number): string => "$number,Clinic $number", range(1, 26)))."\n";
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', $csv));
    $run = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index', ['run' => $run->id])->assertSee('requires dataset catalogue permission')->call('admit')->assertForbidden();
    $this->get(route('exchange.datasets.index'))->assertForbidden();

    $user->assignRole('exchange-analyst');
    $user->roles->firstWhere('name', 'exchange-analyst')->revokePermissionTo('export:exchange-datasets');
    Livewire::test('pages::processing.pipelines.index', ['run' => $run->id])->call('admit')->assertHasNoErrors();
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->firstOrFail();
    Livewire::test('pages::exchange.datasets.index', ['dataset' => $dataset->id])
        ->assertSee('Clinic 1')->assertDontSee('Clinic 26')->assertSee('Export is not permitted')
        ->call('changePreviewPage', 2)->assertSee('Clinic 26');
    $this->get(route('exchange.datasets.export', $dataset))->assertForbidden();
});

test('updated input notices do not expose another collectors private versions', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $owner = User::factory()->create();
    $owner->assignRole('exchange-analyst');
    $other = User::factory()->create();
    $first = app(WarehouseCollectionService::class)->collectOriginal($owner, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $run = app(BuiltInPipelineService::class)->execute($owner, 'provider-register', $first->id, ['id_column' => 'id', 'name_column' => 'name']);
    $this->actingAs($owner);
    Livewire::test('pages::processing.pipelines.index', ['run' => $run->id])->call('admit')->assertHasNoErrors();
    $dataset = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->firstOrFail();
    $attributes = $first->only(['country_code', 'status', 'format', 'original_filename', 'file_path', 'checksum', 'preview', 'findings', 'pipeline_manifest']);
    $private = $first->edition->versions()->create([...$attributes, 'collected_by_user_id' => $other->id, 'version_number' => 2]);
    $accessible = $first->edition->versions()->create([...$attributes, 'collected_by_user_id' => $owner->id, 'version_number' => 3]);

    $this->get(route('exchange.datasets.show', $dataset))->assertSuccessful()
        ->assertSee('Data lake #'.$accessible->id)->assertDontSee('Data lake #'.$private->id);
});

test('a user explicitly prepares a pinned provider register and inspects the run', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $file = UploadedFile::fake()->createWithContent('register.csv', "facility_id,facility_name\n001,Clinic A\n");
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], $file);

    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index')
        ->set('versionId', $version->id)
        ->set('idColumn', 'facility_id')
        ->set('nameColumn', 'facility_name')
        ->call('execute')
        ->assertHasNoErrors()
        ->assertSee('SUCCEEDED')
        ->assertSee('Clinic A')
        ->assertSee('facility_id')
        ->assertSee($version->checksum);
});

test('unsuitable inputs and mappings produce retained processing findings', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,other\n1,Clinic\n"));

    $this->actingAs($user);
    Livewire::test('pages::processing.pipelines.index')
        ->set('versionId', $version->id)
        ->set('idColumn', 'id')
        ->set('nameColumn', 'name')
        ->call('execute')
        ->assertHasNoErrors()
        ->assertSee('FAILED')
        ->assertSee('configured columns must exist');
});

test('lake originals and their runs remain private to the collector', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $owner = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $other = User::factory()->create(['country_code' => $owner->country_code]);
    $version = app(WarehouseCollectionService::class)->collectOriginal($owner, ['source_name' => 'Source', 'series_name' => 'Private providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $run = app(BuiltInPipelineService::class)->execute($owner, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);

    $this->get(route('processing.pipelines.index'))->assertRedirect();
    $this->actingAs($other)->get(route('processing.pipelines.index'))->assertDontSee('Private providers');
    $this->get(route('processing.pipelines.runs.show', $run->id))->assertForbidden();
    Livewire::test('pages::processing.pipelines.index')->set('versionId', $version->id)->set('idColumn', 'id')->set('nameColumn', 'name')->call('execute')->assertForbidden();
});

test('processing preserves each explicitly selected version and configuration', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $lake = app(WarehouseCollectionService::class);
    $pipeline = app(BuiltInPipelineService::class);
    $attributes = ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'];
    $first = $lake->collectOriginal($user, $attributes, UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Old clinic\n"));
    expect($pipeline->runs($user))->toHaveCount(0);
    $run = $pipeline->execute($user, 'provider-register', $first->id, ['id_column' => 'id', 'name_column' => 'name']);
    $second = $lake->collectOriginal($user, $attributes, UploadedFile::fake()->createWithContent('register.csv', "code,title\n2,New clinic\n"));
    expect($pipeline->runs($user))->toHaveCount(1);
    $newRun = $pipeline->execute($user, 'provider-register', $second->id, ['id_column' => 'code', 'name_column' => 'title']);

    expect($pipeline->view($user, $run->fresh())->output[0]['data']['provider_name'])->toBe('Old clinic')
        ->and($pipeline->view($user, $newRun)->output[0]['data']['provider_name'])->toBe('New clinic')
        ->and($run->configuration_version)->not->toBe($newRun->configuration_version);
});

test('processing records a failure if the preserved bytes no longer match the pinned checksum', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    Storage::disk('local')->put($version->file_path, "id,name\n1,Changed\n");

    $run = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    expect($run->status)->toBe('FAILED')
        ->and($run->findings)->toContain('The original file checksum does not match the pinned version.')
        ->and($run->output)->toBeEmpty();
});

test('multiline fields retain logical source record numbers', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    Storage::fake('local');
    $user = User::factory()->create(['country_code' => config('health_financing.instance.country_code')]);
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,\"Clinic\nA\"\n2,Clinic B\n"));
    $run = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);

    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->output[1]['lineage']['record'])->toBe(2)
        ->and($run->output[1]['data']['provider_name'])->toBe('Clinic B');
});

test('preparation and admission use the originals disk even when the default disk changes', function (bool $private) {
    Storage::fake('local');
    Storage::fake('source-originals');
    Storage::fake('other-default');
    config(['filesystems.default' => 'source-originals']);
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $lake = app(WarehouseCollectionService::class);
    $bytes = "id,name\n0007,\" Clinic\nA \"\n";
    $file = UploadedFile::fake()->createWithContent('register.csv', $bytes);
    if ($private) {
        $version = $lake->collectOriginal($user, ['source_name' => 'Private source', 'series_name' => 'Providers', 'coverage' => '2024'], $file);
    } else {
        $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
        $grant->authorizedUsers()->attach($user);
        $version = $lake->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Providers', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], $file);
    }
    config(['filesystems.default' => 'other-default']);
    Storage::disk('other-default')->put($version->file_path, "id,name\n9,Wrong disk\n");

    $service = app(BuiltInPipelineService::class);
    $run = $service->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($service->view($user, $run)->output)->toBe([
            ['data' => ['provider_id' => '0007', 'provider_name' => "Clinic\nA"], 'lineage' => ['version_id' => $version->id, 'record' => 1]],
        ]);
    $dataset = app(ExchangeDatasetService::class)->admitBuiltIn($user, $run);
    expect($dataset->records[0]['data'])->toBe(['provider_id' => '0007', 'provider_name' => "Clinic\nA"])
        ->and(Storage::disk($private ? 'local' : 'source-originals')->get($version->file_path))->toBe($bytes);
    $this->actingAs($user)->get(route('warehouse.datasets.download', $version))->assertDownload('register.csv');
})->with(['private original' => true, 'grant-backed original' => false]);

test('authorized users can process grant-backed lake inputs and lose access when authorization changes', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $other = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $version = app(WarehouseCollectionService::class)->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Provider register', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $service = app(BuiltInPipelineService::class);
    expect($service->inputs($user)->pluck('id'))->toContain($version->id)
        ->and($service->inputs($other)->pluck('id'))->not->toContain($version->id);
    $this->actingAs($user)->get(route('processing.pipelines.index'))->assertSee('Provider register');
    expect(fn () => $service->execute($other, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']))->toThrow(HttpException::class);
    $run = $service->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($service->view($user, $run)->output[0]['data']['provider_name'])->toBe('Clinic');
    $grant->update(['operations' => ['staging', 'access']]);
    expect($service->inputs($user)->pluck('id'))->not->toContain($version->id);
    expect(fn () => $service->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']))->toThrow(AuthorizationException::class);
    $grant->update(['status' => 'REVOKED']);
    expect(fn () => $service->view($user, $run->fresh()))->toThrow(HttpException::class);
});

test('an interrupted run is failed when its owner inspects the history after the execution deadline', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $this->travelTo(now()->subMinutes(20));
    $run = BuiltInPipelineRun::create([
        'country_code' => $user->country_code, 'executed_by_user_id' => $user->id, 'warehouse_dataset_version_id' => $version->id,
        'pipeline' => 'provider-register', 'pipeline_version' => '1.0.0', 'configuration_version' => str_repeat('a', 64),
        'input_checksum' => $version->checksum, 'status' => 'RUNNING', 'configuration' => ['id_column' => 'id', 'name_column' => 'name'],
        'output' => [], 'findings' => [],
    ]);
    $this->travelBack();

    $this->actingAs($user)->get(route('processing.pipelines.runs.show', $run->id))
        ->assertSuccessful()->assertSee('FAILED')->assertSee('execution deadline');
    expect($run->fresh()->status)->toBe('FAILED');
});

test('reconciliation preserves recent running and old completed runs', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $service = app(BuiltInPipelineService::class);
    $this->travelTo(now()->subMinutes(20));
    $completed = $service->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    $this->travelBack();
    $running = BuiltInPipelineRun::create([
        'country_code' => $user->country_code, 'executed_by_user_id' => $user->id, 'warehouse_dataset_version_id' => $version->id,
        'pipeline' => 'provider-register', 'pipeline_version' => '1.0.0', 'configuration_version' => str_repeat('a', 64),
        'input_checksum' => $version->checksum, 'status' => 'RUNNING', 'configuration' => ['id_column' => 'id', 'name_column' => 'name'],
        'output' => [], 'findings' => [],
    ]);
    $service->runs($user);

    expect($running->fresh()->status)->toBe('RUNNING')
        ->and($completed->fresh()->status)->toBe('SUCCEEDED')
        ->and($completed->fresh()->output[0]['data']['provider_name'])->toBe('Clinic');
});

test('a late worker cannot overwrite a run already marked interrupted', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $version = app(WarehouseCollectionService::class)->collectOriginal($user, ['source_name' => 'Source', 'series_name' => 'Providers', 'coverage' => '2026'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $service = app(BuiltInPipelineService::class);
    $disk = Storage::disk('local');
    $interruptedDisk = Mockery::mock($disk)->makePartial();
    $interruptedDisk->shouldReceive('get')->once()->andReturnUsing(function (string $path) use ($disk, $service, $user): string {
        $this->travel(16)->minutes();
        $service->runs($user);

        return $disk->get($path);
    });
    Storage::shouldReceive('disk')->with('local')->andReturn($interruptedDisk);

    $run = $service->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    expect($run->status)->toBe('FAILED')
        ->and($run->output)->toBeEmpty()
        ->and($run->findings[0])->toContain('execution deadline');
});

test('a grant changed during execution prevents storing derived output', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $version = app(WarehouseCollectionService::class)->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Providers', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('register.csv', "id,name\n1,Clinic\n"));
    $disk = Storage::disk(config('filesystems.default'));
    $changedDisk = Mockery::mock($disk)->makePartial();
    $changedDisk->shouldReceive('get')->once()->andReturnUsing(function (string $path) use ($disk, $grant): string {
        $grant->update(['operations' => ['staging', 'access']]);

        return $disk->get($path);
    });
    Storage::shouldReceive('disk')->with(config('filesystems.default'))->andReturn($changedDisk);

    $run = app(BuiltInPipelineService::class)->execute($user, 'provider-register', $version->id, ['id_column' => 'id', 'name_column' => 'name']);
    expect($run->status)->toBe('FAILED')
        ->and($run->output)->toBeEmpty()
        ->and($run->findings[0])->toContain('authorization changed');
});

<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\Geography;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\Role;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\ProcessingMappingService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('a manager configures a budget workflow and an authorized contributor explicitly processes pinned full inputs', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $contributor = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($contributor);
    $rows = "department,amount\n".implode('', array_fill(0, 11, "Clinic,2\n"))."Hospital,5\n";
    $version = app(WarehouseCollectionService::class)->collect($contributor, [
        'grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('budget.csv', $rows));
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, [
        'name' => 'Budget totals',
        'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']],
        'outputs' => ['totals'],
    ]);

    expect($processing->runs($contributor))->toBeEmpty()->and(ProcessingRun::count())->toBe(0);
    $run = $processing->execute($contributor, $workflow, [], ['period' => '2024']);

    expect($run->findings)->toBe([])
        ->and($run->status)->toBe('SUCCEEDED')
        ->and($run->inputs['budget']['version_id'])->toBe($version->id)
        ->and($run->inputs['budget']['checksum'])->toBe($version->checksum)
        ->and($run->results['totals'])->toBe([
            ['data' => ['department' => 'Clinic', 'amount' => '22'], 'lineage' => array_map(fn (int $row): array => ['version_id' => $version->id, 'row' => $row, 'payload_locator' => 'csv:byte:'.(18 + ($row - 1) * 9)], range(1, 11))],
            ['data' => ['department' => 'Hospital', 'amount' => '5'], 'lineage' => [['version_id' => $version->id, 'row' => 12, 'payload_locator' => 'csv:byte:117']]],
        ])
        ->and($run->processor_versions['aggregate'])->toBe('1.0.0')
        ->and($run->parameters['period'])->toBe('2024')
        ->and($processing->viewRun($contributor, $run)->id)->toBe($run->id);
    expect(fn () => $run->update(['results' => []]))->toThrow(LogicException::class);
});

test('configuration and execution enforce manager and source access independently', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $processing = app(ProcessingWorkflowService::class);
    $definition = ['name' => 'Budget totals', 'inputs' => [['name' => 'budget']], 'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals']];

    expect(fn () => $processing->configure($user, $definition))->toThrow(AuthorizationException::class);
    $workflow = $processing->configure($manager, $definition);
    expect(fn () => $processing->execute($user, $workflow, []))->toThrow(ValidationException::class);
    expect(fn () => $processing->execute($user, $workflow, [], ['invalid' => []]))->toThrow(ValidationException::class);
});

test('unimplemented external processing cannot be configured as a supported workflow', function () {
    $manager = User::factory()->administrator()->create();
    $processing = app(ProcessingWorkflowService::class);

    expect(fn () => $processing->configure($manager, [
        'name' => 'External preparation',
        'inputs' => [['name' => 'source']],
        'steps' => [['type' => 'external', 'input' => 'source', 'output' => 'prepared']],
        'outputs' => ['prepared'],
    ]))->toThrow(ValidationException::class);

    expect($processing->workflows($manager))->toBeEmpty()
        ->and(ProcessingRun::count())->toBe(0);
});

test('processing workflow configuration rejects admitted warehouse inputs', function () {
    $manager = User::factory()->administrator()->create();

    expect(fn () => app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Reprocess warehouse dataset',
        'inputs' => [['name' => 'source', 'source' => 'exchange']],
        'steps' => [['type' => 'aggregate', 'input' => 'source', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']],
        'outputs' => ['totals'],
    ]))->toThrow(ValidationException::class);
});

test('the workflow creation screen only offers lake dataset inputs', function () {
    $manager = User::factory()->administrator()->create();

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->assertSee('Data lake')
        ->assertSee('Built-in pipelines')
        ->assertDontSee('value="exchange"', false);
});

test('workflow creation starts with only the fields for one aggregation and reveals other setups on demand', function () {
    $manager = User::factory()->administrator()->create();

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->assertSee('Type of workflow')
        ->assertSee('Group by fields')
        ->assertDontSee('id="processing-second-input"', false)
        ->assertDontSee('id="processing-steps"', false)
        ->assertDontSee('id="processing-mapping"', false)
        ->set('setupMode', 'mapping')
        ->assertSee('Mapping version')
        ->assertDontSee('Group by fields')
        ->set('setupMode', 'union')
        ->assertSee('Second input name')
        ->assertDontSee('Group by fields')
        ->set('setupMode', 'append')
        ->assertSee('Second input name')
        ->assertSee('Group by fields')
        ->set('setupMode', 'join')
        ->assertSee('First input join field')
        ->assertDontSee('Group by fields')
        ->set('setupMode', 'advanced')
        ->assertSee('Ordered workflow steps');
});

test('new workflows do not assume input aliases, source columns, or output names', function () {
    $manager = User::factory()->administrator()->create();

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->assertSet('inputName', '')
        ->assertSet('groupBy', '')
        ->assertSet('valueField', '')
        ->assertSet('outputName', '')
        ->assertSet('joinLeftField', '')
        ->assertSet('joinRightField', '')
        ->assertSee('For example, budget')
        ->assertSee('For example, department')
        ->set('name', 'Budget totals')
        ->call('configure')
        ->assertHasErrors(['inputName', 'outputName']);
});

test('choosing mapping mode saves a workflow with a pinned mapping and matching selected output', function () {
    $manager = User::factory()->administrator()->create();
    $mapping = app(ProcessingMappingService::class)->configure($manager, [
        'name' => 'Budget headings',
        'fields' => [['source' => 'Dept', 'target' => 'department', 'required' => true]],
    ]);

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'mapping')
        ->assertSee('Budget headings')
        ->set('name', 'Map budget headings')
        ->set('inputName', 'source')
        ->set('mappingId', $mapping->id)
        ->set('outputName', 'mapped_rows')
        ->call('configure')->assertHasNoErrors()->assertRedirect(route('processing.workflows.index'));

    $workflow = ProcessingWorkflow::query()->sole();
    expect($workflow->steps[0]['type'])->toBe('map')
        ->and($workflow->steps[0]['mapping']['id'])->toBe($mapping->id)
        ->and($workflow->outputs)->toBe(['mapped_rows'])
        ->and($workflow->exchange)->toBe([]);
});

test('a missing processing input directs the user to a data lake version', function () {
    $manager = User::factory()->administrator()->create();
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, [
        'name' => 'Prepare budget',
        'inputs' => [['name' => 'budget']],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']],
        'outputs' => ['totals'],
    ]);

    expect(fn () => $processing->execute($manager, $workflow, []))
        ->toThrow(ValidationException::class, 'Bind a Data lake version before execution.');
});

test('invalid admission contracts identify the data warehouse', function () {
    $manager = User::factory()->administrator()->create();

    expect(fn () => app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Prepare budget',
        'inputs' => [['name' => 'budget']],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']],
        'outputs' => ['totals'],
        'exchange' => ['other' => [
            'dataset_key' => 'budget', 'name' => 'Budget', 'coverage' => '2024', 'requires_review' => false,
            'fields' => [['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget']],
        ]],
    ]))->toThrow(ValidationException::class, 'Every Data warehouse contract');
});

test('existing workflows cannot execute admitted warehouse inputs', function () {
    $user = User::factory()->create();
    $workflow = ProcessingWorkflow::create([
        'country_code' => $user->country_code,
        'created_by_user_id' => $user->id,
        'name' => 'Existing warehouse workflow',
        'version' => 1,
        'inputs' => [['name' => 'source', 'source' => 'exchange']],
        'steps' => [['type' => 'aggregate', 'input' => 'source', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']],
        'outputs' => ['totals'],
        'exchange' => [],
    ]);

    expect(fn () => app(ProcessingWorkflowService::class)->execute($user, $workflow, []))
        ->toThrow(ValidationException::class, 'Data lake');
    expect(fn () => app(ProcessingWorkflowService::class)->execute($user, $workflow, ['source' => 1]))
        ->toThrow(ValidationException::class, 'Data lake')
        ->and(ProcessingRun::count())->toBe(0);
});

test('multiple exact inputs are pinned, failed runs retain findings and revoked access prevents inspection', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $warehouse = app(WarehouseCollectionService::class);
    $collect = fn (string $coverage, string $csv) => $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => $coverage, 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', $csv));
    $march = $collect('March', "department,amount\nClinic,10");
    $april = $collect('April', "department,amount\nClinic,7");
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Monthly budgets', 'inputs' => [['name' => 'march', 'default_version_id' => $march->id], ['name' => 'april', 'default_version_id' => $april->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'march', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals'],
            ['type' => 'aggregate', 'input' => 'april', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'april_totals']],
        'outputs' => ['totals'],
    ]);
    $service = app(ProcessingWorkflowService::class);
    $success = $service->execute($user, $workflow, []);
    expect($success->inputs)->toHaveKeys(['march', 'april'])
        ->and($success->results['april_totals'][0]['data']['amount'])->toBe('7')
        ->and($success->configuration['outputs'])->toBe(['totals']);
    expect(fn () => $service->viewRun(User::factory()->create(), $success))->toThrow(HttpException::class);

    $bad = $collect('May', "department,amount\nClinic,not-a-number");
    $failed = $service->execute($user, $workflow, ['march' => $bad->id]);
    expect($failed->status)->toBe('FAILED')->and($failed->findings['steps'][0])->toContain('non-numeric')
        ->and($service->viewRun($user, $success)->results['totals'][0]['data']['amount'])->toBe('10');
    $messy = $collect('June', "department,amount\nClinic,3\nHospital");
    expect($service->resolveInputs($user, $workflow, ['march' => $messy->id])['march']['message'])->toContain('column count');
    expect(fn () => $service->execute($user, $workflow, ['march' => $messy->id]))->toThrow(ValidationException::class);
    $grant->update(['operations' => ['staging', 'access']]);
    expect(fn () => $service->execute($user, $workflow, []))->toThrow(AuthorizationException::class);
    $grant->update(['operations' => ['staging', 'access', 'transformation']]);
    $grant->update(['status' => 'REVOKED']);
    expect(fn () => $service->execute($user, $workflow, []))->toThrow(AuthorizationException::class);
    expect($service->viewRun($user, $success->fresh())->audit_redacted)->toBeTrue()
        ->and($service->viewRun($user, $success->fresh())->results)->toBe([]);
    expect(ProcessingRun::count())->toBe(2);
});

test('ordinary users see execution but cannot configure through Livewire or inspect another user run', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $other = User::factory()->create();
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Budget totals', 'inputs' => [['name' => 'budget']],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals'],
    ]);
    $this->actingAs($user)->get(route('processing.workflows.index'))->assertSuccessful()->assertSee('Run workflow')->assertDontSee('New workflow');
    $this->actingAs($user)->get(route('processing.workflows.create'))->assertForbidden();
    Livewire::actingAs($user)->test('pages::processing.workflows.create')->set('name', 'Forbidden')->call('configure')->assertForbidden();
    $this->actingAs($manager)->get(route('processing.workflows.create'))->assertSuccessful()->assertSee('Configure a processing workflow');
    $this->actingAs($other)->get(route('processing.runs.show', 999999))->assertNotFound();
});

test('custom workflow index links to separate create, mapping, and run pages with manager-only setup', function () {
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Budget recipe',
        'inputs' => [['name' => 'budget']],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']],
        'outputs' => ['totals'],
    ]);

    $this->actingAs($manager)->get(route('processing.workflows.index'))
        ->assertSuccessful()->assertSee('Budget recipe')
        ->assertSee(route('processing.workflows.create'))
        ->assertSee(route('processing.workflows.mappings.index'))
        ->assertSee(route('processing.workflows.start', $workflow))
        ->assertDontSee('First input required fields');
    $this->get(route('processing.workflows.mappings.index'))->assertSuccessful()
        ->assertSee(route('processing.workflows.mappings.create'));
    $this->actingAs($user)->get(route('processing.workflows.index'))
        ->assertSuccessful()->assertSee(route('processing.workflows.start', $workflow))
        ->assertDontSee(route('processing.workflows.create'))
        ->assertDontSee(route('processing.workflows.mappings.index'));
    $this->get(route('processing.workflows.mappings.index'))->assertForbidden();
    $this->get(route('processing.workflows.mappings.create'))->assertForbidden();
    $this->get(route('processing.workflows.start', $workflow))->assertSuccessful()->assertSee('Bind inputs and run');
});

test('manager configuration and ordinary execution work from their respective screens', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $version = app(WarehouseCollectionService::class)->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,3\nClinic,4"));

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->assertSee('id="processing-default" wire:model="defaultVersionId"', false)
        ->assertSee('value="'.$version->id.'"', false)
        ->set('name', 'Clinic budget')->set('inputName', 'budget')->set('defaultVersionId', $version->id)
        ->set('groupBy', 'department')->set('valueField', 'amount')->set('outputName', 'totals')
        ->call('configure')->assertHasNoErrors()->assertRedirect(route('processing.workflows.index'));
    $workflow = app(ProcessingWorkflowService::class)->workflows($user)->firstOrFail();
    Livewire::actingAs($user)->test('pages::processing.workflows.start', ['workflow' => $workflow])
        ->assertSee('id="binding-budget" wire:model.live="bindings.budget"', false)
        ->assertSee('value="'.$version->id.'"', false)
        ->assertSee('Resolved inputs before execution')
        ->call('execute')->assertHasNoErrors();
    $run = app(ProcessingWorkflowService::class)->runs($user)->firstOrFail();
    $this->actingAs($user)->get(route('processing.runs.show', $run->id))->assertSuccessful()->assertSee('Clinic budget')->assertSee('Selected output')->assertSee('7');
});

test('the run selector offers transformable versions and can override an unusable saved default', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $restrictedGrant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['staging', 'access'],
    ]);
    $allowedGrant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['staging', 'access', 'transformation'],
    ]);
    $restrictedGrant->authorizedUsers()->attach($user);
    $allowedGrant->authorizedUsers()->attach($user);
    $lake = app(WarehouseCollectionService::class);
    $collect = fn (SourceAuthorizationGrant $grant, string $name) => $lake->collect($user, [
        'grant_id' => $grant->id, 'series_name' => $name, 'coverage' => '2024',
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent($name.'.csv', "department,amount\nClinic,7"));
    $restricted = $collect($restrictedGrant, 'Restricted budget');
    $allowed = $collect($allowedGrant, 'Clinic budget');
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Budget totals',
        'inputs' => [['name' => 'budget', 'default_version_id' => $restricted->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']],
        'outputs' => ['totals'],
    ]);

    Livewire::actingAs($user)->test('pages::processing.workflows.start', ['workflow' => $workflow])
        ->assertSee('Clinic budget.csv')
        ->assertDontSee('Restricted budget.csv')
        ->set('bindings.budget', $allowed->id)
        ->call('execute')->assertHasNoErrors();

    $run = app(ProcessingWorkflowService::class)->runs($user)->sole()->fresh();
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->inputs['budget']['version_id'])->toBe($allowed->id)
        ->and($run->results['totals'][0]['data']['amount'])->toBe('7');
});

test('processing rolls up descendant geographies without changing collected source rows', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $national = Geography::query()->where('code', 'national')->firstOrFail();
    $region = Geography::factory()->create(['code' => 'region-budget', 'level' => 'region', 'parent_id' => $national->id]);
    $one = Geography::factory()->create(['code' => 'woreda-budget-one', 'level' => 'woreda', 'parent_id' => $region->id]);
    $two = Geography::factory()->create(['code' => 'woreda-budget-two', 'level' => 'woreda', 'parent_id' => $region->id]);
    $version = app(WarehouseCollectionService::class)->collect($user,
        ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('budget.csv', "geography,amount\n{$one->code},10.25\n{$two->code},2.75"));
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, ['name' => 'Regional budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['geography'], 'value_field' => 'amount', 'target_level' => 'region', 'output' => 'regions']], 'outputs' => ['regions']]);

    expect($version->preview)->toBe([])->and($version->status)->toBe('PRESERVED');
    $run = $processing->execute($user, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED')->and($run->results['regions'][0]['data']['geography'])->toBe($region->code)
        ->and($run->results['regions'][0]['data']['amount'])->toBe('13')
        ->and($run->results['regions'][0]['lineage'])->toHaveCount(2)
        ->and($version->fresh()->preview)->toBe([])
        ->and(Storage::disk(config('filesystems.default'))->get($version->file_path))->toBe("geography,amount\n{$one->code},10.25\n{$two->code},2.75");
});

test('a workflow rolls one lake version to multiple selected geography levels using a mapped source column', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $reviewer->id]);
    $national = Geography::query()->where('code', 'national')->firstOrFail();
    $region = Geography::factory()->create(['code' => 'et01', 'level' => 'region', 'parent_id' => $national->id]);
    $zone = Geography::factory()->create(['code' => 'et0101', 'level' => 'zone', 'parent_id' => $region->id]);
    $one = Geography::factory()->create(['code' => 'et010101', 'level' => 'woreda', 'parent_id' => $zone->id]);
    $two = Geography::factory()->create(['code' => 'et010102', 'level' => 'woreda', 'parent_id' => $zone->id]);
    $version = app(WarehouseCollectionService::class)->collect($user,
        ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('budget.csv', "place_code,year,amount\n{$one->code},2024,10.25\n{$two->code},2024,2.75\n{$one->code},2025,3"));
    $contracts = [];
    foreach (['region', 'zone'] as $level) {
        $contracts['totals_'.$level] = ['dataset_key' => 'budget-'.$level, 'name' => 'Budget by '.$level,
            'coverage' => '2024', 'requires_review' => true, 'fields' => [
                ['name' => 'geography', 'type' => 'string', 'meaning' => 'Geography code at '.$level.' level'],
                ['name' => 'year', 'type' => 'string', 'meaning' => 'Calendar year'],
                ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget amount'],
            ]];
    }
    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('name', 'Invalid roll-up')->set('inputName', 'budget')->set('outputName', 'totals')
        ->set('multiLevelRollup', true)->call('configure')
        ->assertHasErrors(['rollupLevels']);
    expect(ProcessingWorkflow::count())->toBe(0);

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('name', 'Geographic budget')->set('inputName', 'budget')->set('outputName', 'totals')
        ->set('defaultVersionId', $version->id)
        ->set('multiLevelRollup', true)->set('geographyField', 'place_code')
        ->set('groupBy', 'year')->set('valueField', 'amount')
        ->set('rollupLevels', ['region', 'zone'])->set('exchangeContract', json_encode($contracts))
        ->call('configure')
        ->assertHasNoErrors();

    $workflow = app(ProcessingWorkflowService::class)->workflows($user)->firstOrFail();
    expect($workflow->outputs)->toBe(['totals_region', 'totals_zone']);
    $run = app(ProcessingWorkflowService::class)->execute($user, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['totals_region'])->toHaveCount(2)
        ->and($run->results['totals_region'][0]['data'])->toBe(['geography' => $region->code, 'year' => '2024', 'amount' => '13'])
        ->and($run->results['totals_zone'][0]['data'])->toBe(['geography' => $zone->code, 'year' => '2024', 'amount' => '13'])
        ->and($run->results['totals_region'][0]['lineage'])->toHaveCount(2)
        ->and(ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->pluck('output_name')->sort()->values()->all())->toBe(['totals_region', 'totals_zone'])
        ->and(ExchangeDataset::count())->toBe(0)
        ->and(Storage::disk(config('filesystems.default'))->get($version->file_path))->toContain('place_code,year,amount');
    $regionReview = ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->where('output_name', 'totals_region')->sole();
    app(ExchangeDatasetService::class)->decide($reviewer, $regionReview, 'APPROVED', 'Verified the regional budget aggregation.');
    expect(ExchangeDataset::query()->sole()->output_name)->toBe('totals_region')
        ->and(ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->where('status', 'PENDING')->sole()->output_name)->toBe('totals_zone');
});

test('an unreachable selected geography level fails the run before any output is submitted', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($user);
    $national = Geography::query()->where('code', 'national')->firstOrFail();
    $region = Geography::factory()->create(['code' => 'et01', 'level' => 'region', 'parent_id' => $national->id]);
    $version = app(WarehouseCollectionService::class)->collect($user,
        ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('budget.csv', "place_code,amount\n{$region->code},7"));
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Geographic budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]],
        'steps' => [
            ['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['geography'], 'geography_field' => 'place_code', 'target_level' => 'region', 'value_field' => 'amount', 'output' => 'totals_region'],
            ['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['geography'], 'geography_field' => 'place_code', 'target_level' => 'zone', 'value_field' => 'amount', 'output' => 'totals_zone'],
        ],
        'outputs' => ['totals_region', 'totals_zone'],
        'exchange' => ['totals_region' => ['dataset_key' => 'budget-region', 'name' => 'Regional budget', 'coverage' => '2024', 'requires_review' => true,
            'fields' => [['name' => 'geography', 'type' => 'string', 'meaning' => 'Geography code at region level'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget amount']]]],
    ]);
    $run = app(ProcessingWorkflowService::class)->execute($user, $workflow, []);

    expect($run->status)->toBe('FAILED')
        ->and($run->findings['pipeline'][0])->toContain('cannot be aggregated to [zone]')
        ->and(ExchangeAdmissionReview::count())->toBe(0)
        ->and(ExchangeDataset::count())->toBe(0);
    expect(fn () => app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Invalid geography mapping', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['geography', 'place_code'], 'geography_field' => 'place_code', 'target_level' => 'region', 'value_field' => 'amount', 'output' => 'totals_region']],
        'outputs' => ['totals_region'],
    ]))->toThrow(ValidationException::class, 'mapped geography column');
});

test('configuration follows the granted capability rather than a hard-coded administrator role', function () {
    $manager = User::factory()->create();
    Role::findByName('approver', 'web')->givePermissionTo('manage:ingestion-pipelines');
    $manager->assignRole('approver');

    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Scoped budget', 'inputs' => [['name' => 'budget']],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals'],
    ]);

    expect($workflow->created_by_user_id)->toBe($manager->id);
    $this->actingAs($manager)->get(route('processing.workflows.create'))->assertSuccessful()->assertSee('Configure a processing workflow');
});

test('a workflow combines two pinned budget editions before aggregating their values', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $warehouse = app(WarehouseCollectionService::class);
    $collect = fn (string $coverage, string $value) => $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => $coverage,
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,{$value}"));
    $march = $collect('March', '10.25');
    $april = $collect('April', '2.75');
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, ['name' => 'Combined budget', 'inputs' => [
        ['name' => 'march', 'default_version_id' => $march->id], ['name' => 'april', 'default_version_id' => $april->id],
    ], 'steps' => [
        ['type' => 'union', 'input' => 'march', 'with' => 'april', 'output' => 'combined'],
        ['type' => 'aggregate', 'input' => 'combined', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals'],
    ], 'outputs' => ['totals']]);

    $run = $processing->execute($user, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED')->and($run->results['combined'])->toHaveCount(2)
        ->and($run->results['totals'][0]['data']['amount'])->toBe('13')
        ->and(array_column($run->results['totals'][0]['lineage'], 'version_id'))->toBe([$march->id, $april->id]);

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('name', 'Combined budget from screen')
        ->set('inputName', 'march')->set('defaultVersionId', $march->id)
        ->set('secondInputName', 'april')->set('secondDefaultVersionId', $april->id)
        ->set('groupBy', 'department')->set('valueField', 'amount')->set('outputName', 'totals')
        ->set('combineInputs', true)->call('configure')->assertHasNoErrors();
    $screenWorkflow = $processing->workflows($user)->firstOrFail();
    expect($processing->execute($user, $screenWorkflow, [])->results['totals'][0]['data']['amount'])->toBe('13');
});

test('a guided append workflow retains every row and both source versions without totaling', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2025', '2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach($user);
    $lake = app(WarehouseCollectionService::class);
    $collect = fn (string $year, string $csv) => $lake->collect($user, [
        'grant_id' => $grant->id, 'series_name' => 'Annual budget', 'coverage' => $year,
        'concept' => 'budget', 'period' => $year, 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent($year.'.csv', $csv));
    $historical = $collect('2025', "year,amount\n2025,4\n2025,6");
    $newYear = $collect('2026', "year,amount\n2026,5");

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'union')
        ->assertSee('Append rows (no totaling)')
        ->assertDontSee('Group by fields')
        ->set('name', 'Annual budget series')
        ->set('inputName', 'historical')->set('defaultVersionId', $historical->id)
        ->set('secondInputName', 'new_year')->set('secondDefaultVersionId', $newYear->id)
        ->set('outputName', 'combined')
        ->call('configure')->assertHasNoErrors();

    $workflow = ProcessingWorkflow::query()->sole();
    expect($workflow->steps)->toEqual([['type' => 'union', 'input' => 'historical', 'with' => 'new_year', 'output' => 'combined']])
        ->and($workflow->outputs)->toBe(['combined']);
    $run = app(ProcessingWorkflowService::class)->execute($user, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['combined'])->toHaveCount(3)
        ->and(array_column(array_column($run->results['combined'], 'data'), 'year'))->toBe(['2025', '2025', '2026'])
        ->and(array_column($run->results['combined'][0]['lineage'], 'version_id'))->toBe([$historical->id])
        ->and(array_column($run->results['combined'][2]['lineage'], 'version_id'))->toBe([$newYear->id])
        ->and(ExchangeDataset::count())->toBe(0);

    $contract = ['combined' => [
        'dataset_key' => 'annual-budget-series', 'name' => 'Annual budget series', 'coverage' => '2025-2026',
        'requires_review' => false, 'fields' => [
            ['name' => 'year', 'type' => 'string', 'meaning' => 'Calendar year'],
            ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget amount'],
        ],
    ]];
    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'union')->set('name', 'Annual budget series')
        ->set('inputName', 'historical')->set('defaultVersionId', $historical->id)
        ->set('secondInputName', 'new_year')->set('secondDefaultVersionId', $newYear->id)
        ->set('outputName', 'combined')->set('exchangeContract', json_encode($contract))
        ->call('configure')->assertHasNoErrors();
    $contractedWorkflow = ProcessingWorkflow::query()->latest('id')->firstOrFail();
    expect($contractedWorkflow->version)->toBe(2);
    $admittedRun = app(ProcessingWorkflowService::class)->execute($user, $contractedWorkflow, []);
    expect(ExchangeDataset::count())->toBe(0);
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant->authorizedUsers()->attach($reviewer);
    app(ExchangeDatasetService::class)->decide(
        $reviewer, ExchangeAdmissionReview::query()->where('processing_run_id', $admittedRun->id)->sole(),
        'APPROVED', 'Verified combined time series and source lineage.',
    );
    $admitted = ExchangeDataset::query()->sole();
    expect($admittedRun->status)->toBe('SUCCEEDED')
        ->and($admitted->records)->toHaveCount(3)
        ->and(array_column($admitted->records[2]['lineage'], 'version_id'))->toBe([$newYear->id])
        ->and(array_column($admitted->metadata['provenance']['inputs'], 'version_id'))->toBe([$historical->id, $newYear->id]);
});

test('a guided column join adds a new year by shared key without totaling or aligning rows by position', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2025', '2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation'],
    ]);
    $grant->authorizedUsers()->attach($user);
    $lake = app(WarehouseCollectionService::class);
    $collect = fn (string $year, string $csv) => $lake->collect($user, [
        'grant_id' => $grant->id, 'series_name' => 'Regional budget', 'coverage' => $year,
        'concept' => 'budget', 'period' => $year, 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent($year.'.csv', $csv));
    $historical = $collect('2025', "geography,2025\nNorth,4\nSouth,6");
    $newYear = $collect('2026', "geography,2026\nSouth,8\nNorth,5");

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'join')
        ->assertSee('Add columns by shared key')
        ->assertDontSee('Group by fields')
        ->set('name', 'Budget columns')
        ->set('inputName', 'historical')->set('defaultVersionId', $historical->id)
        ->set('secondInputName', 'new_year')->set('secondDefaultVersionId', $newYear->id)
        ->set('joinLeftField', 'geography')->set('joinRightField', 'geography')
        ->set('joinKeyMeaning', 'Geography code')
        ->assertSee('Column from second input to add')
        ->assertDontSee('id="processing-join-select"', false)
        ->set('joinField', '2026')
        ->set('outputName', 'combined')
        ->call('configure')->assertHasNoErrors();

    $workflow = ProcessingWorkflow::query()->sole();
    expect($workflow->steps)->toHaveCount(1)
        ->and($workflow->steps[0]['type'])->toBe('join')
        ->and($workflow->outputs)->toBe(['combined']);
    $run = app(ProcessingWorkflowService::class)->execute($user, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['combined'])->toHaveCount(2)
        ->and($run->results['combined'][0]['data'])->toBe(['geography' => 'North', '2025' => '4', '2026' => '5'])
        ->and($run->results['combined'][1]['data'])->toBe(['geography' => 'South', '2025' => '6', '2026' => '8'])
        ->and(array_column($run->results['combined'][0]['lineage'], 'version_id'))->toBe([$historical->id, $newYear->id]);
});

test('a guided check reports declared missing values, duplicate keys and unexpected periods without changing rows', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach([$user->id, $reviewer->id]);
    $version = app(WarehouseCollectionService::class)->collect($user, [
        'grant_id' => $grant->id, 'series_name' => 'Annual amounts', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('amounts.csv', "region,year,amount\nNorth,2025,4\nNorth,2025,\nSouth,2026,5"));

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'check')->assertSee('Unique key fields')
        ->assertDontSee('Group by fields')
        ->set('name', 'Check annual amounts')->set('inputName', 'source')
        ->set('defaultVersionId', $version->id)->set('outputName', 'checked')
        ->set('checkRequiredFields', 'amount')->set('checkUniqueBy', 'region, year')
        ->set('checkAllowedField', 'year')->set('checkAllowedValues', '2025')
        ->set('checkSeverity', 'blocking')->call('configure')->assertHasNoErrors();

    $workflow = ProcessingWorkflow::query()->sole();
    expect($workflow->steps[0])->toMatchArray([
        'type' => 'check', 'input' => 'source', 'output' => 'checked',
        'required_fields' => ['amount'], 'unique_by' => ['region', 'year'],
        'allowed_field' => 'year', 'allowed_values' => ['2025'], 'severity' => 'blocking',
    ]);
    $processing = app(ProcessingWorkflowService::class);
    $blocked = $processing->execute($user, $workflow, []);
    expect($blocked->status)->toBe('FAILED')
        ->and($blocked->results['checked'])->toHaveCount(3)
        ->and($blocked->results['checked'][1]['data']['amount'])->toBe('')
        ->and(implode(' ', $blocked->findings['check_warnings']))->toContain('amount', 'region, year', 'outside allowed list for year')
        ->and(ExchangeAdmissionReview::count())->toBe(0);

    $advisory = $processing->configure($manager, [
        'name' => 'Check annual amounts', 'inputs' => [['name' => 'source', 'default_version_id' => $version->id]],
        'steps' => [[...$workflow->steps[0], 'severity' => 'warning']], 'outputs' => ['checked'],
        'exchange' => ['checked' => [
            'dataset_key' => 'checked-annual-amounts', 'name' => 'Checked annual amounts',
            'coverage' => '2025-2026', 'fields' => [
                ['name' => 'region', 'type' => 'string', 'meaning' => 'Region'],
                ['name' => 'year', 'type' => 'string', 'meaning' => 'Year'],
                ['name' => 'amount', 'type' => 'string', 'meaning' => 'Amount'],
            ],
        ]],
    ]);
    $run = $processing->execute($user, $advisory, []);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['checked'])->toBe($blocked->results['checked'])
        ->and(array_column($run->results['checked'][0]['lineage'], 'version_id'))->toBe([$version->id])
        ->and($run->findings['check_warnings'])->not->toBeEmpty()
        ->and(ExchangeDataset::count())->toBe(0);
    $review = ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->sole();
    $this->actingAs($reviewer)->get(route('exchange.reviews.show', $review))
        ->assertSuccessful()->assertSee('Check findings')->assertSee('region, year');
    app(ExchangeDatasetService::class)->decide($reviewer, $review, 'APPROVED', '');
    expect(ExchangeDataset::query()->sole()->metadata['quality'])->toMatchArray([
        'status' => 'WARNING', 'findings' => $run->findings['check_warnings'],
    ]);
    $this->actingAs($reviewer)->get(route('exchange.datasets.show', ExchangeDataset::query()->sole()))
        ->assertSuccessful()->assertSee('Admitted · WARNING')->assertSee('duplicate key region, year');
});

test('a check workflow needs a declared rule and supports a key-only check', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $form = Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'check')->set('name', 'Check identifiers')
        ->set('inputName', 'source')->set('outputName', 'checked')
        ->call('configure')->assertHasErrors(['steps']);
    $form->set('checkUniqueBy', 'organization_id')
        ->call('configure')->assertHasNoErrors()->assertRedirect();

    expect(ProcessingWorkflow::query()->sole()->steps[0])->toMatchArray([
        'type' => 'check', 'required_fields' => [], 'unique_by' => ['organization_id'],
        'severity' => 'blocking',
    ]);
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2025'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation'],
    ]);
    $grant->authorizedUsers()->attach($user);
    $version = app(WarehouseCollectionService::class)->collect($user, [
        'grant_id' => $grant->id, 'series_name' => 'Organizations', 'coverage' => '2025',
        'concept' => 'budget', 'period' => '2025', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('organizations.csv', "organization_id,name\nA,Clinic\nB,Hospital"));
    $run = app(ProcessingWorkflowService::class)->execute($user, ProcessingWorkflow::query()->sole(), ['source' => $version->id]);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['checked'])->toHaveCount(2)
        ->and($run->findings['checks'][0])->toContain('declared checks passed')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
});

test('unit conversion adds an exact decimal column with pinned units and queues a contracted result for review', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach([$user->id, $reviewer->id]);
    $collection = [
        'grant_id' => $grant->id, 'series_name' => 'Quantities', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
        'field_descriptions' => [
            ['name' => 'item', 'meaning' => 'Item'],
            ['name' => 'amount', 'meaning' => 'Quantity', 'unit' => 'kg'],
        ],
    ];
    $version = app(WarehouseCollectionService::class)->collect($user, $collection,
        UploadedFile::fake()->createWithContent('weights.csv', "item,amount\nA,1.2345\nB,0.0001"));

    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('setupMode', 'convert_unit')->assertSee('Source unit (from lake field description)')
        ->assertDontSee('Group by fields')
        ->set('name', 'Convert weights')->set('inputName', 'source')
        ->set('defaultVersionId', $version->id)->set('outputName', 'converted')
        ->set('conversionValueField', 'amount')->set('conversionTargetField', 'amount_g')
        ->set('conversionSourceUnit', 'kg')->set('conversionTargetUnit', 'g')
        ->set('conversionFactor', '1000')->call('configure')->assertHasNoErrors();

    $workflow = ProcessingWorkflow::query()->sole();
    expect($workflow->steps[0])->toMatchArray([
        'type' => 'convert_unit', 'value_field' => 'amount', 'target_field' => 'amount_g',
        'source_unit' => 'kg', 'target_unit' => 'g', 'factor' => '1000',
    ]);
    $contracted = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Convert weights', 'inputs' => $workflow->inputs, 'steps' => $workflow->steps,
        'outputs' => ['converted'], 'exchange' => ['converted' => [
            'dataset_key' => 'converted-weights', 'name' => 'Converted weights', 'coverage' => '2026',
            'fields' => [
                ['name' => 'item', 'type' => 'string', 'meaning' => 'Item'],
                ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Quantity', 'unit' => 'kg'],
                ['name' => 'amount_g', 'type' => 'decimal', 'meaning' => 'Quantity', 'unit' => 'g'],
            ],
        ]],
    ]);
    $processing = app(ProcessingWorkflowService::class);
    $run = $processing->execute($user, $contracted, []);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['converted'][0]['data'])->toMatchArray(['amount' => '1.2345', 'amount_g' => '1234.5'])
        ->and($run->results['converted'][1]['data']['amount_g'])->toBe('0.1')
        ->and($run->results['converted'][0]['lineage'])->toBe($run->results['source'][0]['lineage'])
        ->and(ExchangeDataset::count())->toBe(0);
    $review = ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->sole();
    $this->actingAs($reviewer)->get(route('exchange.reviews.show', $review))
        ->assertSuccessful()->assertSee('Unit conversion')->assertSee('amount_g');
    app(ExchangeDatasetService::class)->decide($reviewer, $review, 'APPROVED', '');
    expect(ExchangeDataset::query()->sole()->records[0]['data']['amount_g'])->toBe('1234.5');

    $other = app(WarehouseCollectionService::class)->collect($user, [
        ...$collection, 'series_name' => 'Other quantities', 'field_descriptions' => [
            ['name' => 'item', 'meaning' => 'Item'],
            ['name' => 'amount', 'meaning' => 'Quantity', 'unit' => 'lb'],
        ],
    ], UploadedFile::fake()->createWithContent('pounds.csv', "item,amount\nA,3"));
    $mismatched = $processing->execute($user, $contracted, ['source' => $other->id]);
    expect($mismatched->status)->toBe('FAILED')
        ->and(implode(' ', $mismatched->findings['steps']))->toContain('declared source unit')
        ->and(ExchangeAdmissionReview::count())->toBe(1);
});

test('unit conversion rejects nonpositive factors, unchanged units and nonnumeric source values', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2026'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation'],
    ]);
    $grant->authorizedUsers()->attach($user);
    $version = app(WarehouseCollectionService::class)->collect($user, [
        'grant_id' => $grant->id, 'series_name' => 'Weights', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
        'field_descriptions' => [['name' => 'amount', 'meaning' => 'Quantity', 'unit' => 'kg']],
    ], UploadedFile::fake()->createWithContent('weights.csv', "amount\nnot-a-number"));
    $definition = ['name' => 'Convert', 'inputs' => [['name' => 'source', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'convert_unit', 'input' => 'source', 'output' => 'converted',
            'value_field' => 'amount', 'target_field' => 'amount_g', 'source_unit' => 'kg',
            'target_unit' => 'g', 'factor' => '1000']], 'outputs' => ['converted']];
    foreach (['factor' => '0', 'target_unit' => 'kg', 'target_field' => 'amount'] as $field => $invalid) {
        expect(fn () => app(ProcessingWorkflowService::class)->configure($manager, [
            ...$definition, 'steps' => [[...$definition['steps'][0], $field => $invalid]],
        ]))->toThrow(ValidationException::class);
    }
    $workflow = app(ProcessingWorkflowService::class)->configure($manager, $definition);
    $run = app(ProcessingWorkflowService::class)->execute($user, $workflow, []);
    expect($run->status)->toBe('FAILED')
        ->and(implode(' ', $run->findings['steps']))->toContain('needs a decimal')
        ->and($run->results)->not->toHaveKey('converted')
        ->and(ExchangeAdmissionReview::count())->toBe(0);

    $undocumented = app(WarehouseCollectionService::class)->collect($user, [
        'grant_id' => $grant->id, 'series_name' => 'Undocumented weights', 'coverage' => '2026',
        'concept' => 'budget', 'period' => '2026', 'geography' => 'national',
    ], UploadedFile::fake()->createWithContent('unlabeled.csv', "amount\n2"));
    $unverified = app(ProcessingWorkflowService::class)->execute($user, $workflow, ['source' => $undocumented->id]);
    expect($unverified->status)->toBe('FAILED')
        ->and(implode(' ', $unverified->findings['steps']))->toContain('pinned source field description')
        ->and(ExchangeAdmissionReview::count())->toBe(0);
});

test('source columns named lineage and locator do not overwrite processing provenance', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $grant->dataSource->ingestionPipelines()->firstOrFail()->steps()->firstOrFail()->update(['configuration' => [
        'field_mapping' => ['__processing_locator' => 'lineage'],
    ]]);
    $version = app(WarehouseCollectionService::class)->collect($user,
        ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'],
        UploadedFile::fake()->createWithContent('budget.csv', "lineage,__processing_locator,amount\nsource-tag,original,2"));
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, ['name' => 'Source columns', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['lineage'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals']]);

    $run = $processing->execute($user, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->results['budget'][0]['data']['lineage'])->toBe('source-tag')
        ->and($run->results['budget'][0]['data']['__processing_locator'])->toBe('source-tag')
        ->and($run->results['totals'][0]['data']['lineage'])->toBe('source-tag')
        ->and($run->results['totals'][0]['lineage'][0]['payload_locator'])->toBe('csv:byte:36');
});

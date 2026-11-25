<?php

use App\Models\Geography;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\Role;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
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

test('the workflow screen only offers lake dataset inputs', function () {
    $manager = User::factory()->administrator()->create();

    Livewire::actingAs($manager)->test('pages::processing.workflows.index')
        ->assertSee('Data lake')
        ->assertSee('grant-backed')
        ->assertSee('Built-in pipelines')
        ->assertDontSee('value="exchange"', false);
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
    $this->actingAs($user)->get(route('processing.workflows.index'))->assertSuccessful()->assertSee('Configuration is manager-only')->assertSee('Run processing');
    Livewire::actingAs($user)->test('pages::processing.workflows.index')->set('name', 'Forbidden')->call('configure')->assertForbidden();
    $this->actingAs($manager)->get(route('processing.workflows.index'))->assertSuccessful()->assertSee('Configure a processing workflow');
    $this->actingAs($other)->get(route('processing.runs.show', 999999))->assertNotFound();
});

test('manager configuration and ordinary execution work from their respective screens', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $version = app(WarehouseCollectionService::class)->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,3\nClinic,4"));

    Livewire::actingAs($manager)->test('pages::processing.workflows.index')
        ->set('name', 'Clinic budget')->set('defaultVersionId', $version->id)
        ->call('configure')->assertHasNoErrors()->assertSee('Workflow version saved');
    $workflow = app(ProcessingWorkflowService::class)->workflows($user)->firstOrFail();
    Livewire::actingAs($user)->test('pages::processing.workflows.index')
        ->set('workflowId', $workflow->id)->call('execute')
        ->assertHasNoErrors()->assertSee('Processing completed')->assertSee('Selected output')
        ->assertSee('7');
    $run = app(ProcessingWorkflowService::class)->runs($user)->firstOrFail();
    $this->actingAs($user)->get(route('processing.runs.show', $run->id))->assertSuccessful()->assertSee('Clinic budget');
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

test('configuration follows the granted capability rather than a hard-coded administrator role', function () {
    $manager = User::factory()->create();
    Role::findByName('approver', 'web')->givePermissionTo('manage:ingestion-pipelines');
    $manager->assignRole('approver');

    $workflow = app(ProcessingWorkflowService::class)->configure($manager, [
        'name' => 'Scoped budget', 'inputs' => [['name' => 'budget']],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals'],
    ]);

    expect($workflow->created_by_user_id)->toBe($manager->id);
    $this->actingAs($manager)->get(route('processing.workflows.index'))->assertSuccessful()->assertSee('Configure a processing workflow');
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

    Livewire::actingAs($manager)->test('pages::processing.workflows.index')
        ->set('name', 'Combined budget from screen')
        ->set('inputName', 'march')->set('defaultVersionId', $march->id)
        ->set('secondInputName', 'april')->set('secondDefaultVersionId', $april->id)
        ->set('combineInputs', true)->call('configure')->assertHasNoErrors();
    $screenWorkflow = $processing->workflows($user)->firstOrFail();
    expect($processing->execute($user, $screenWorkflow, [])->results['totals'][0]['data']['amount'])->toBe('13');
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

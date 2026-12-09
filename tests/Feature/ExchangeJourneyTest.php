<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\ProcessingRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\ProcessingMappingService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('a steward explicitly processes a budget extract and an authorized analyst discovers and exports its admitted version without an accounting round', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $steward = User::factory()->create();
    $analyst = User::factory()->create();
    $analyst->assignRole('exchange-analyst');
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export'], 'data_usage_terms' => 'Internal analysis only']);
    $grant->authorizedUsers()->attach([$steward->id, $analyst->id, $reviewer->id]);
    $version = app(WarehouseCollectionService::class)->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,3\nClinic,4"));
    $processing = app(ProcessingWorkflowService::class);
    $exchange = app(ExchangeDatasetService::class);
    $workflow = $processing->configure($manager, ['name' => 'Budget totals', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]], 'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals'], 'exchange' => ['totals' => ['dataset_key' => 'budget-department', 'name' => 'Budget by department', 'coverage' => '2024', 'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Responsible department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Allocated budget', 'unit' => 'ETB']], 'requires_review' => false]]]);

    expect($exchange->catalogue($analyst))->toBeEmpty();
    $run = $processing->execute($steward, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED');
    expect($exchange->catalogue($analyst))->toBeEmpty();
    $exchange->decide($reviewer, $exchange->reviews($reviewer)->firstWhere('processing_run_id', $run->id), 'APPROVED', 'Checked original budget extract and aggregated output.');
    $dataset = $exchange->catalogue($analyst)->sole();
    expect($dataset->metadata['fields'][1]['unit'])->toBe('ETB')
        ->and($dataset->metadata['access_conditions'][0]['terms'])->toBe('Internal analysis only')
        ->and($dataset->metadata['provenance']['inputs']['budget']['version_id'])->toBe($version->id)
        ->and($exchange->preview($analyst, $dataset)[0]['data'])->toBe(['department' => 'Clinic', 'amount' => '7']);
    ob_start();
    $exchange->export($analyst, $dataset)->sendContent();
    expect(ob_get_clean())->toContain('Clinic,7');
    $this->actingAs($analyst)->get(route('exchange.datasets.show', $dataset))->assertSuccessful()->assertSee('Budget by department');
    $this->actingAs($analyst)->get(route('exchange.datasets.export', $dataset))->assertSuccessful();
    $this->get('/data-warehouse/datasets/'.$dataset->id)->assertSuccessful()
        ->assertSee('Budget by department')->assertSee('budget: Data lake version #'.$version->id);
    $this->get('/data-warehouse/datasets/'.$dataset->id.'/export')->assertSuccessful()->assertDownload('warehouse-dataset-'.$dataset->id.'.csv');
    $historicalRun = ProcessingRun::create([
        'processing_workflow_id' => $workflow->id, 'executed_by_user_id' => $analyst->id,
        'country_code' => $analyst->country_code, 'status' => 'SUCCEEDED', 'configuration' => $run->configuration,
        'inputs' => ['previous' => ['source' => 'exchange', 'version_id' => $dataset->id, 'checksum' => 'historical']],
        'parameters' => [], 'processor_versions' => [], 'results' => $run->results, 'findings' => [],
    ]);
    expect($processing->viewRun($analyst, $historicalRun)->getAttribute('audit_redacted'))->toBeFalse();

    $outsider = User::factory()->create();
    expect(fn () => $exchange->catalogue($outsider))->toThrow(HttpException::class);
    $this->actingAs($outsider)->get(route('exchange.datasets.index'))->assertForbidden();
    expect(fn () => $exchange->preview($outsider, $dataset))->toThrow(HttpException::class);
    $this->actingAs($outsider)->get(route('exchange.datasets.show', $dataset))->assertForbidden();
    $this->actingAs($outsider)->get(route('exchange.datasets.export', $dataset))->assertForbidden();
    $this->get('/data-warehouse/datasets/'.$dataset->id)->assertForbidden();
    $this->get('/data-warehouse/datasets/'.$dataset->id.'/export')->assertForbidden();
    $this->followingRedirects()->get('/exchange/datasets/'.$dataset->id.'/export')->assertForbidden();
    $grant->authorizedUsers()->attach($outsider);
    $this->actingAs($outsider)->get(route('exchange.datasets.show', $dataset))->assertForbidden();
    $this->actingAs($outsider)->get(route('exchange.datasets.export', $dataset))->assertForbidden();
    $grant->update(['operations' => ['staging', 'access', 'transformation', 'reuse']]);
    expect($exchange->catalogue($analyst))->toHaveCount(1);
    $this->actingAs($analyst)->get(route('exchange.datasets.export', $dataset))->assertForbidden();
    $this->actingAs($analyst)->get(route('exchange.datasets.show', $dataset))->assertSuccessful()->assertDontSee('Export CSV');
    $grant->update(['operations' => ['staging', 'access', 'transformation']]);
    expect($exchange->catalogue($analyst))->toBeEmpty();
    $this->actingAs($analyst)->get(route('exchange.datasets.export', $dataset))->assertForbidden();
    $grant->update(['status' => 'REVOKED']);
    $this->actingAs($analyst)->get(route('exchange.datasets.show', $dataset))->assertForbidden();
    expect($processing->viewRun($analyst, $historicalRun)->getAttribute('audit_redacted'))->toBeTrue();
});

test('an organization register and a budget extract share the lifecycle but keep independent contracts and reusable mapping history', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $steward = User::factory()->create();
    $analyst = User::factory()->create();
    $analyst->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['organizations', 'budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $grant->authorizedUsers()->attach([$steward->id, $analyst->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $organizations = $warehouse->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Organization register', 'coverage' => '2024', 'concept' => 'organizations', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('orgs.csv', "Org ID,Kind,Title\n001,HC,North Clinic\n002,HC,South Clinic"));
    $correction = $warehouse->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Organization register', 'coverage' => '2024', 'concept' => 'organizations', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('orgs.csv', "Org ID,Kind,Title\n001,HC,North Clinic updated"));
    $budget = $warehouse->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,7"));
    expect($correction->warehouse_dataset_edition_id)->toBe($organizations->warehouse_dataset_edition_id)
        ->and($correction->version_number)->toBe(2)
        ->and($budget->warehouse_dataset_edition_id)->not->toBe($organizations->warehouse_dataset_edition_id);

    $mappings = app(ProcessingMappingService::class);
    $fields = [
        ['source' => 'Org ID', 'target' => 'organization_id', 'required' => true],
        ['source' => 'Kind', 'target' => 'category', 'required' => true, 'replacements' => ['HC' => 'Health centre']],
        ['source' => 'Title', 'target' => 'name', 'required' => true],
    ];
    $first = $mappings->configure($manager, ['name' => 'Organization fields', 'fields' => $fields]);
    $processing = app(ProcessingWorkflowService::class);
    $exchange = app(ExchangeDatasetService::class);
    $contract = ['dataset_key' => 'organizations', 'name' => 'Organizations', 'coverage' => '2024', 'requires_review' => false, 'fields' => [
        ['name' => 'organization_id', 'type' => 'string', 'meaning' => 'Source organization identifier'],
        ['name' => 'category', 'type' => 'string', 'meaning' => 'Organization category'],
        ['name' => 'name', 'type' => 'string', 'meaning' => 'Organization title'],
    ]];
    $definition = ['name' => 'Prepare organizations', 'inputs' => [['name' => 'register', 'default_version_id' => $organizations->id]], 'steps' => [['type' => 'map', 'input' => 'register', 'mapping_id' => $first->id, 'output' => 'organizations']], 'outputs' => ['organizations'], 'exchange' => ['organizations' => $contract]];
    $workflow = $processing->configure($manager, $definition);
    $run = $processing->execute($steward, $workflow, []);
    approveJourneyRun($run, $grant);
    $organizationDataset = $exchange->catalogue($analyst)->sole();
    expect($run->status)->toBe('SUCCEEDED')
        ->and($exchange->preview($analyst, $organizationDataset)[0]['data'])->toBe(['organization_id' => '001', 'category' => 'Health centre', 'name' => 'North Clinic'])
        ->and($organizationDataset->metadata['provenance']['mappings'][0]['version'])->toBe(1)
        ->and($run->configuration['steps'][0]['mapping']['version'])->toBe(1);
    ob_start();
    $exchange->export($analyst, $organizationDataset)->sendContent();
    expect(ob_get_clean())->toContain('organization_id,category,name')->toContain('001,"Health centre","North Clinic"');

    $second = $mappings->configure($manager, ['name' => 'Organization fields', 'fields' => [...array_slice($fields, 0, 1), [...$fields[1], 'replacements' => ['HC' => 'Clinic']], $fields[2]]]);
    $secondWorkflow = $processing->configure($manager, [...$definition, 'name' => 'Prepare organization categories', 'steps' => [['type' => 'map', 'input' => 'register', 'mapping_id' => $second->id, 'output' => 'organizations']]]);
    $secondRun = $processing->execute($steward, $secondWorkflow, []);
    approveJourneyRun($secondRun, $grant);
    expect($second->version)->toBe(2)
        ->and($secondRun->status)->toBe('SUCCEEDED')
        ->and($run->fresh()->results['organizations'][0]['data']['category'])->toBe('Health centre')
        ->and($secondRun->results['organizations'][0]['data']['category'])->toBe('Clinic')
        ->and($run->inputs)->toBe($secondRun->inputs)
        ->and($secondRun->configuration['steps'][0]['mapping']['version'])->toBe(2);

    $budgetWorkflow = $processing->configure($manager, ['name' => 'Budget totals', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id]], 'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals'], 'exchange' => ['totals' => ['dataset_key' => 'budget', 'name' => 'Budget', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget amount']]]]]);
    $budgetRun = $processing->execute($steward, $budgetWorkflow, []);
    approveJourneyRun($budgetRun, $grant);
    expect($budgetRun->status)->toBe('SUCCEEDED')
        ->and($exchange->catalogue($analyst))->toHaveCount(3);
    $this->actingAs($analyst)->get(route('exchange.datasets.show', $organizationDataset))->assertSuccessful()->assertSee('Organizations');
    $this->actingAs($analyst)->get(route('exchange.datasets.export', $organizationDataset))->assertSuccessful();
    $this->actingAs($steward)->get(route('processing.runs.show', $run))->assertSuccessful()->assertSee('Organization fields')->assertSee('Health centre');
    expect(fn () => $mappings->configure($steward, ['name' => 'Unauthorized', 'fields' => $fields]))->toThrow(HttpException::class);
    $analyst->update(['country_code' => 'KEN']);
    $this->actingAs($analyst)->get(route('exchange.datasets.show', $organizationDataset))->assertForbidden();
});

test('a register mapping reports a missing required source without changing unrelated admitted datasets', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $steward = User::factory()->create();
    $analyst = User::factory()->create();
    $analyst->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['organizations'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$steward->id, $analyst->id]);
    $version = app(WarehouseCollectionService::class)->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Organizations', 'coverage' => '2024', 'concept' => 'organizations', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('orgs.csv', "Org ID,Title\n001,North Clinic"));
    $mappings = app(ProcessingMappingService::class);
    $processing = app(ProcessingWorkflowService::class);
    $good = $mappings->configure($manager, ['name' => 'Register identifier', 'fields' => [['source' => 'Org ID', 'target' => 'organization_id', 'required' => true]]]);
    $contract = ['dataset_key' => 'identifiers', 'name' => 'Identifiers', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'organization_id', 'type' => 'string', 'meaning' => 'Identifier']]];
    $base = ['inputs' => [['name' => 'register', 'default_version_id' => $version->id]], 'outputs' => ['organizations']];
    $passing = $processing->configure($manager, ['name' => 'Identifiers', ...$base, 'steps' => [['type' => 'map', 'input' => 'register', 'output' => 'organizations', 'mapping_id' => $good->id]], 'exchange' => ['organizations' => $contract]]);
    $passingRun = $processing->execute($steward, $passing, []);
    approveJourneyRun($passingRun, $grant);
    expect($passingRun->status)->toBe('SUCCEEDED');
    $dataset = app(ExchangeDatasetService::class)->catalogue($analyst)->sole();
    $mapping = $mappings->configure($manager, ['name' => 'Register category', 'fields' => [['source' => 'Kind', 'target' => 'category', 'required' => true]]]);
    $workflow = $processing->configure($manager, ['name' => 'Categories', ...$base, 'steps' => [['type' => 'map', 'input' => 'register', 'output' => 'organizations', 'mapping_id' => $mapping->id]], 'exchange' => ['organizations' => ['dataset_key' => 'categories', 'name' => 'Categories', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'category', 'type' => 'string', 'meaning' => 'Category']]]]]);
    $failed = $processing->execute($steward, $workflow, []);
    expect($failed->status)->toBe('FAILED')->and($failed->findings['steps'][0])->toContain('Kind')
        ->and(app(ExchangeDatasetService::class)->catalogue($analyst))->toHaveCount(1)
        ->and(app(ExchangeDatasetService::class)->preview($analyst, $dataset)[0]['data'])->toBe(['organization_id' => '001']);
    $wrongContract = $processing->configure($manager, ['name' => 'Incompatible register contract', ...$base,
        'steps' => [['type' => 'map', 'input' => 'register', 'output' => 'organizations', 'mapping_id' => $good->id]],
        'exchange' => ['organizations' => ['dataset_key' => 'unrelated-schema', 'name' => 'Unrelated schema', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'sha_code', 'type' => 'string', 'meaning' => 'Wrong requirement']]]]]);
    $contractFailure = $processing->execute($steward, $wrongContract, []);
    expect($contractFailure->findings['admission'][0])->toContain('Missing: sha_code')->toContain('unexpected: organization_id')
        ->and(app(ExchangeDatasetService::class)->catalogue($analyst))->toHaveCount(1)
        ->and(app(ExchangeDatasetService::class)->preview($analyst, $dataset)[0]['data'])->toBe(['organization_id' => '001']);
});

test('independent output contracts admit unlike schemas while invalid and review-required outputs stay in their runs', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $steward = User::factory()->create();
    $analyst = User::factory()->create();
    $analyst->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$steward->id, $analyst->id]);
    $version = app(WarehouseCollectionService::class)->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Insurance', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('premiums.csv', "scheme,premium,households\nCommunity,5,2\nCommunity,8,3"));
    $processing = app(ProcessingWorkflowService::class);
    $exchange = app(ExchangeDatasetService::class);
    $base = ['inputs' => [['name' => 'source', 'default_version_id' => $version->id]], 'steps' => [['type' => 'aggregate', 'input' => 'source', 'group_by' => ['scheme'], 'value_field' => 'premium', 'output' => 'premiums']], 'outputs' => ['premiums']];
    $contract = ['dataset_key' => 'insurance-premiums', 'name' => 'Insurance premiums', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'scheme', 'type' => 'string', 'meaning' => 'Insurance scheme'], ['name' => 'premium', 'type' => 'decimal', 'meaning' => 'Collected premiums', 'unit' => 'ETB']]];
    $households = ['dataset_key' => 'covered-households', 'name' => 'Covered households', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'scheme', 'type' => 'string', 'meaning' => 'Insurance scheme'], ['name' => 'households', 'type' => 'integer', 'meaning' => 'Households covered']]];
    $workflow = $processing->configure($manager, ['name' => 'Insurance', ...$base, 'steps' => [...$base['steps'], ['type' => 'aggregate', 'input' => 'source', 'group_by' => ['scheme'], 'value_field' => 'households', 'output' => 'coverage']], 'outputs' => ['premiums', 'coverage'], 'exchange' => ['premiums' => $contract, 'coverage' => $households]]);
    $run = $processing->execute($steward, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($exchange->catalogue($analyst))->toBeEmpty();
    approveJourneyRun($run, $grant);
    expect($run->status)->toBe('SUCCEEDED')
        ->and($exchange->catalogue($analyst))->toHaveCount(2)
        ->and($exchange->catalogue($analyst)->map(fn ($dataset) => $dataset->metadata['fields'][1]['name'])->all())->toContain('households', 'premium');

    $review = $processing->configure($manager, ['name' => 'Reviewed insurance', ...$base, 'exchange' => ['premiums' => [...$contract, 'requires_review' => true]]]);
    $reviewRun = $processing->execute($steward, $review, []);
    expect($reviewRun->status)->toBe('SUCCEEDED')->and($reviewRun->findings['admission'][0])->toContain('queued for review')
        ->and($exchange->catalogue($analyst))->toHaveCount(2);

    $badReview = $processing->configure($manager, ['name' => 'Invalid review output', ...$base, 'exchange' => ['premiums' => [...$contract, 'requires_review' => true, 'fields' => [['name' => 'missing', 'type' => 'string', 'meaning' => 'Missing']]]]]);
    expect($processing->execute($steward, $badReview, [])->findings['admission'][0])->toContain('does not match');

    $invalid = $processing->configure($manager, ['name' => 'Wrong schema', ...$base, 'exchange' => ['premiums' => [...$contract, 'fields' => [['name' => 'sha_code', 'type' => 'string', 'meaning' => 'Wrong required field']]]]]);
    $failed = $processing->execute($steward, $invalid, []);
    expect($failed->status)->toBe('FAILED')->and($failed->findings['admission'][0])->toContain('does not match')
        ->and($processing->viewRun($steward, $failed)->results['premiums'][0]['data']['premium'])->toBe('13')
        ->and($exchange->catalogue($analyst))->toHaveCount(2);
});

test('a source grant and Exchange capability are both required for direct access across countries', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $steward = User::factory()->create();
    $analyst = User::factory()->create();
    $analyst->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$steward->id, $analyst->id]);
    $version = app(WarehouseCollectionService::class)->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,1"));
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, [
        'name' => 'Totals',
        'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']],
        'outputs' => ['totals'],
        'exchange' => ['totals' => ['dataset_key' => 'totals', 'name' => 'Totals', 'coverage' => '2024', 'requires_review' => false, 'fields' => [
            ['name' => 'department', 'type' => 'string', 'meaning' => 'Department'],
            ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Amount'],
        ]]],
    ]);
    $run = $processing->execute($steward, $workflow, []);
    approveJourneyRun($run, $grant);
    $exchange = app(ExchangeDatasetService::class);
    $dataset = $exchange->catalogue($analyst)->sole();
    $analyst->update(['country_code' => 'KEN']);
    expect(fn () => $exchange->catalogue($analyst))->toThrow(HttpException::class);
    $this->actingAs($analyst)->get(route('exchange.datasets.show', $dataset))->assertForbidden();
    $this->actingAs($analyst)->get(route('exchange.datasets.export', $dataset))->assertForbidden();
});

test('a manager configures an admission contract on screen and an ordinary user executes and browses its output', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $steward = User::factory()->create();
    $steward->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($steward);
    $version = app(WarehouseCollectionService::class)->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,9"));
    $contract = ['totals' => ['dataset_key' => 'clinic-totals', 'name' => 'Clinic totals', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Allocation', 'unit' => 'ETB']]]];
    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('name', 'Clinic totals')->set('inputName', 'budget')->set('defaultVersionId', $version->id)
        ->set('groupBy', 'department')->set('valueField', 'amount')->set('outputName', 'totals')
        ->set('exchangeContract', json_encode($contract))->call('configure')->assertHasNoErrors();
    $workflow = app(ProcessingWorkflowService::class)->workflows($steward)->firstOrFail();
    Livewire::actingAs($steward)->test('pages::processing.workflows.start', ['workflow' => $workflow])->call('execute')->assertHasNoErrors();
    $run = app(ProcessingWorkflowService::class)->runs($steward)->firstOrFail();
    $this->actingAs($steward)->get(route('processing.runs.show', $run))->assertSee('queued for review');
    expect(app(ExchangeDatasetService::class)->catalogue($steward))->toBeEmpty();
    approveJourneyRun($run, $grant);
    $this->get(route('processing.runs.show', $run))->assertSee('Browse data warehouse');
    $this->actingAs($steward)->get(route('exchange.datasets.index'))
        ->assertSuccessful()->assertSee('Clinic totals')
        ->assertSee('Dataset / coverage')->assertSee('Output')->assertSee('View details')
        ->assertSee('exchange-row-', false)->assertSee('exchange-card-', false)
        ->assertSee(route('exchange.datasets.show', app(ExchangeDatasetService::class)->catalogue($steward)->firstOrFail()))
        ->assertDontSee('No admitted datasets');
    Livewire::actingAs($steward)->test('pages::exchange.datasets.index')
        ->set('search', 'unmatched-dataset-name')->assertSee('No matching datasets')
        ->assertDontSee('No admitted datasets')->assertDontSee('Clinic totals');
});

function approveJourneyRun(ProcessingRun $run, SourceAuthorizationGrant $grant): void
{
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant->authorizedUsers()->attach($reviewer);
    foreach (ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->get() as $review) {
        app(ExchangeDatasetService::class)->decide($reviewer, $review, 'APPROVED', 'Checked preserved inputs and the output contract.');
    }
}

test('managers version register mappings on screen while ordinary users can only execute their pinned workflows', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $steward = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['organizations'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($steward);
    $version = app(WarehouseCollectionService::class)->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Organizations', 'coverage' => '2024', 'concept' => 'organizations', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('orgs.csv', "Org ID,Title\n001,North Clinic"));
    $fields = [['source' => 'Org ID', 'target' => 'organization_id', 'required' => true], ['source' => 'Title', 'target' => 'name', 'required' => true]];
    Livewire::actingAs($manager)->test('pages::processing.workflows.mappings.create')
        ->set('mappingName', 'Register')->set('mappingFields', json_encode($fields))->call('saveMapping')->assertHasNoErrors()
        ->assertRedirect(route('processing.workflows.mappings.index'));
    $mapping = app(ProcessingMappingService::class)->mappings($manager)->sole();
    $contract = ['organizations' => ['dataset_key' => 'register', 'name' => 'Register', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'organization_id', 'type' => 'string', 'meaning' => 'Identifier'], ['name' => 'name', 'type' => 'string', 'meaning' => 'Name']]]];
    Livewire::actingAs($manager)->test('pages::processing.workflows.create')->set('name', 'Register')->set('inputName', 'register')->set('defaultVersionId', $version->id)
        ->set('outputName', 'organizations')->set('selectedOutputs', 'organizations')->set('useMapping', true)->set('mappingId', $mapping->id)
        ->set('exchangeContract', json_encode($contract))->call('configure')->assertHasNoErrors();
    $workflow = app(ProcessingWorkflowService::class)->workflows($steward)->sole();
    $this->actingAs($steward)->get(route('processing.workflows.mappings.create'))->assertForbidden();
    Livewire::actingAs($steward)->test('pages::processing.workflows.start', ['workflow' => $workflow])->call('execute')->assertHasNoErrors();
    $run = app(ProcessingWorkflowService::class)->runs($steward)->firstOrFail();
    $this->actingAs($steward)->get(route('processing.runs.show', $run))->assertSee('Mapping: Register')->assertSee('North Clinic');
    Livewire::actingAs($steward)->test('pages::processing.workflows.mappings.create')->set('mappingName', 'Denied')->set('mappingFields', json_encode($fields))->call('saveMapping')->assertForbidden();
});

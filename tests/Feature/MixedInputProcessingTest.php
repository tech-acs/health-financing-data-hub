<?php

use App\Models\AccountingRound;
use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\ProcessingRun;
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

test('an explicit join pins lake versions, retains combined lineage and inherits both grants', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $steward = User::factory()->create();
    $steward->assignRole('exchange-analyst');
    $analyst = User::factory()->create();
    $analyst->assignRole('exchange-analyst');
    $warehouse = app(WarehouseCollectionService::class);
    $processing = app(ProcessingWorkflowService::class);
    $exchange = app(ExchangeDatasetService::class);
    $budgetGrant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $registerGrant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['organizations'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $budgetGrant->authorizedUsers()->attach([$steward->id, $analyst->id]);
    $registerGrant->authorizedUsers()->attach([$steward->id, $analyst->id, $manager->id]);
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $budgetGrant->authorizedUsers()->attach($reviewer);
    $registerGrant->authorizedUsers()->attach($reviewer);
    $budget = $warehouse->collect($steward, ['grant_id' => $budgetGrant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "organization_id,amount\n001,7\n002,3"));
    $register = $warehouse->collect($steward, ['grant_id' => $registerGrant->id, 'series_name' => 'Register', 'coverage' => '2024', 'concept' => 'organizations', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'Org ID', 'meaning' => 'Source organization identifier'], ['name' => 'Title', 'meaning' => 'Organization title']]], UploadedFile::fake()->createWithContent('register.csv', "Org ID,Title\n001,North Clinic\n002,South Clinic"));
    $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Register fields', 'fields' => [
        ['source' => 'Org ID', 'target' => 'organization_id', 'required' => true],
        ['source' => 'Title', 'target' => 'name', 'required' => true],
    ]]);
    $referenceWorkflow = $processing->configure($manager, ['name' => 'Prepare register', 'inputs' => [['name' => 'register', 'default_version_id' => $register->id]],
        'steps' => [['type' => 'map', 'input' => 'register', 'mapping_id' => $mapping->id, 'output' => 'reference']], 'outputs' => ['reference'],
        'exchange' => ['reference' => ['dataset_key' => 'organizations', 'name' => 'Organizations', 'coverage' => '2024', 'requires_review' => false,
            'fields' => [['name' => 'organization_id', 'type' => 'string', 'meaning' => 'Source organization identifier'], ['name' => 'name', 'type' => 'string', 'meaning' => 'Organization title']]]]]);
    expect(ExchangeDataset::count())->toBe(0);
    $referenceRun = $processing->execute($steward, $referenceWorkflow, []);
    $exchange->decide($reviewer, ExchangeAdmissionReview::query()->where('processing_run_id', $referenceRun->id)->sole(), 'APPROVED', 'Verified register mapping against the source.');
    $reference = $exchange->catalogue($analyst)->sole();
    $definition = ['name' => 'Join budget and register', 'inputs' => [
        ['name' => 'budget', 'source' => 'warehouse', 'default_version_id' => $budget->id, 'required_fields' => [['name' => 'amount', 'type' => 'decimal']]],
        ['name' => 'reference', 'default_version_id' => $register->id, 'required_fields' => [['name' => 'Org ID', 'type' => 'string', 'meaning' => 'Source organization identifier'], ['name' => 'Title', 'type' => 'string', 'meaning' => 'Organization title']]],
    ], 'steps' => [
        ['type' => 'map', 'input' => 'reference', 'mapping_id' => $mapping->id, 'output' => 'mapped_reference'],
        ['type' => 'join', 'input' => 'budget', 'with' => 'mapped_reference', 'left_field' => 'organization_id', 'right_field' => 'organization_id', 'key_meaning' => 'Source organization identifier', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined'],
        ['type' => 'aggregate', 'input' => 'joined', 'group_by' => ['organization_name'], 'value_field' => 'amount', 'output' => 'totals'],
    ], 'outputs' => ['joined'], 'exchange' => ['joined' => ['dataset_key' => 'budget-with-organizations', 'name' => 'Budget with organizations', 'coverage' => '2024', 'requires_review' => false,
        'fields' => [['name' => 'organization_id', 'type' => 'string', 'meaning' => 'Budget organization identifier'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget amount', 'unit' => 'ETB'], ['name' => 'organization_name', 'type' => 'string', 'meaning' => 'Organization title']]]]];
    $workflow = $processing->configure($manager, $definition);
    expect($processing->resolveInputs($steward, $workflow)['reference']['status'])->toBe('available')
        ->and(ProcessingRun::count())->toBe(1)
        ->and(ExchangeDataset::count())->toBe(1);
    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('name', 'Join through manager screen')->set('inputName', 'budget')->set('defaultVersionId', $budget->id)
        ->set('secondInputName', 'reference')->set('secondDefaultVersionId', $register->id)
        ->set('additionalInputs', json_encode([['name' => 'second_reference', 'default_version_id' => $register->id]]))
        ->set('joinInputs', true)->set('outputName', 'enriched_budget')
        ->set('joinLeftField', 'organization_id')->set('joinRightField', 'organization_id')
        ->set('joinKeyMeaning', 'Source organization identifier')->set('joinSelections', '[{"field":"name","as":"organization_name"}]')
        ->call('configure')->assertHasNoErrors();
    expect($processing->workflows($manager)->first()->outputs)->toBe(['enriched_budget']);
    expect($processing->workflows($manager)->first()->inputs)->toHaveCount(3);
    expect(ProcessingRun::count())->toBe(1);
    Livewire::actingAs($manager)->test('pages::processing.workflows.create')
        ->set('name', 'Three-input processing')->set('inputName', 'budget')->set('defaultVersionId', $budget->id)
        ->set('secondInputName', 'reference')->set('secondDefaultVersionId', $register->id)
        ->set('additionalInputs', json_encode([['name' => 'other_reference', 'default_version_id' => $register->id]]))
        ->set('workflowSteps', json_encode([
            ['type' => 'map', 'input' => 'reference', 'mapping_id' => $mapping->id, 'output' => 'mapped_reference'],
            ['type' => 'map', 'input' => 'other_reference', 'mapping_id' => $mapping->id, 'output' => 'mapped_other_reference'],
            ['type' => 'join', 'input' => 'budget', 'with' => 'mapped_reference', 'left_field' => 'organization_id', 'right_field' => 'organization_id', 'key_meaning' => 'Source organization identifier', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined'],
            ['type' => 'join', 'input' => 'joined', 'with' => 'mapped_other_reference', 'left_field' => 'organization_id', 'right_field' => 'organization_id', 'key_meaning' => 'Source organization identifier', 'select' => [['field' => 'name', 'as' => 'other_name']], 'output' => 'enriched'],
        ]))->set('selectedOutputs', 'enriched')->call('configure')->assertHasNoErrors();
    $threeInputWorkflow = $processing->workflows($manager)->first();
    expect($threeInputWorkflow->inputs)->toHaveCount(3)
        ->and($processing->resolveInputs($steward, $threeInputWorkflow)['other_reference']['status'])->toBe('available')
        ->and(ProcessingRun::count())->toBe(1);
    $relationship = $exchange->relate($manager, $reference, 'organization_id', $reference, 'organization_id', 'Same source identifier');
    expect($exchange->relationships($manager, $reference)->first()->id)->toBe($relationship->id)
        ->and(ProcessingRun::count())->toBe(1);
    expect(fn () => $relationship->update(['description' => 'Changed after creation']))->toThrow(LogicException::class);
    expect(fn () => $relationship->delete())->toThrow(LogicException::class);
    $run = $processing->execute($steward, $workflow, []);
    $exchange->decide($reviewer, ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->sole(), 'APPROVED', 'Verified the joined rows against both sources.');
    expect($run->status)->toBe('SUCCEEDED')
        ->and($run->inputs['budget']['version_id'])->toBe($budget->id)
        ->and($run->inputs['reference']['version_id'])->toBe($register->id)
        ->and($run->results['joined'][0]['data']['organization_name'])->toBe('North Clinic')
        ->and($run->results['joined'][0]['lineage'])->toHaveCount(2)
        ->and($run->results['joined'][0]['lineage'][1]['version_id'])->toBe($register->id)
        ->and($run->results['totals'][0]['data']['amount'])->toBe('7');
    Livewire::actingAs($steward)->test('pages::processing.workflows.start', ['workflow' => $workflow])
        ->assertSee('Resolved inputs before execution')->assertSee('Ready for processing.')->assertSee('Data lake version');
    $joined = $exchange->catalogue($analyst)->first();
    expect($joined->metadata['access_conditions'])->toHaveCount(2)
        ->and($joined->metadata['provenance']['inputs']['reference']['version_id'])->toBe($register->id)
        ->and($exchange->preview($analyst, $joined)[0]['data']['organization_name'])->toBe('North Clinic');
    $export = $exchange->export($analyst, $joined);
    ob_start();
    $export->sendContent();
    $csv = ob_get_clean();
    $rows = array_map(str_getcsv(...), explode("\n", trim($csv)));
    expect($rows)->toBe([
        ['organization_id', 'amount', 'organization_name'],
        ['001', '7', 'North Clinic'],
        ['002', '3', 'South Clinic'],
    ])
        ->and(AccountingRound::count())->toBe(0);
    $this->actingAs($analyst)->get(route('exchange.datasets.show', $joined))->assertSuccessful()->assertSee('North Clinic');
    $this->actingAs($steward)->get(route('processing.runs.show', $run))->assertSuccessful()->assertSee('Data lake version');
    $threeInputRun = $processing->execute($steward, $threeInputWorkflow, []);
    expect($threeInputRun->status)->toBe('SUCCEEDED')
        ->and($threeInputRun->inputs)->toHaveKeys(['budget', 'reference', 'other_reference'])
        ->and($threeInputRun->results['enriched'][0]['data']['other_name'])->toBe('North Clinic')
        ->and(ExchangeDataset::count())->toBe(2);
    $registerGrant->update(['operations' => ['staging', 'access', 'reuse', 'export']]);
    expect($exchange->catalogue($analyst))->toHaveCount(2)
        ->and($processing->resolveInputs($steward, $workflow)['reference']['status'])->toBe('restricted');
    expect(fn () => $processing->execute($steward, $workflow, []))->toThrow(AuthorizationException::class);
    expect($processing->viewRun($steward, $run)->id)->toBe($run->id);
    $registerGrant->update(['operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $registerGrant->update(['status' => 'REVOKED']);
    expect($exchange->catalogue($analyst))->toBeEmpty()
        ->and($processing->resolveInputs($steward, $workflow)['reference']['status'])->toBe('restricted');
    expect($processing->viewRun($steward, $run->fresh())->audit_redacted)->toBeTrue()
        ->and($processing->viewRun($steward, $run->fresh())->results)->toBe([]);
    $this->actingAs($steward)->get(route('processing.runs.show', $run))->assertSuccessful()->assertSee('Result rows are hidden')->assertDontSee('North Clinic');
    expect(fn () => $exchange->relationships($manager, $reference))->toThrow(HttpException::class);
    expect(fn () => $processing->execute($steward, $workflow, []))->toThrow(AuthorizationException::class);
});

test('missing, incompatible and unauthorized bindings prevent a run before join or admission', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($user);
    $budget = app(WarehouseCollectionService::class)->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "organization_id,amount\n999,7"));
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, ['name' => 'Join missing reference', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id], ['name' => 'reference', 'required_fields' => [['name' => 'organization_id', 'type' => 'string']]]],
        'steps' => [['type' => 'join', 'input' => 'budget', 'with' => 'reference', 'left_field' => 'organization_id', 'right_field' => 'organization_id', 'key_meaning' => 'Reference ID', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined']], 'outputs' => ['joined']]);
    expect($processing->resolveInputs($user, $workflow)['reference']['status'])->toBe('missing');
    expect(fn () => $processing->execute($user, $workflow, []))->toThrow(ValidationException::class);
    expect(ProcessingRun::count())->toBe(0);
    $fieldRequirement = $processing->configure($manager, ['name' => 'Required budget field', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id, 'required_fields' => [['name' => 'currency', 'type' => 'string']]]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['organization_id'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals']]);
    expect($processing->resolveInputs($user, $fieldRequirement)['budget']['status'])->toBe('incompatible');
    expect(fn () => $processing->execute($user, $fieldRequirement, []))->toThrow(ValidationException::class);
    expect(ProcessingRun::count())->toBe(0);
    $meaningRequirement = $processing->configure($manager, ['name' => 'Unverified currency', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id, 'required_fields' => [['name' => 'amount', 'type' => 'decimal', 'unit' => 'ETB']]]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['organization_id'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals']]);
    expect($processing->resolveInputs($user, $meaningRequirement)['budget']['message'])->toContain('no verified field meaning or units');
    expect(fn () => $processing->execute($user, $meaningRequirement, []))->toThrow(ValidationException::class);
    $foreign = User::factory()->create();
    $foreign->update(['country_code' => 'KEN']);
    expect(fn () => $processing->resolveInputs($foreign, $workflow))->toThrow(HttpException::class);
    $preparation = $processing->configure($manager, ['name' => 'Preparation', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['organization_id'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals']]);
    $preparedRun = $processing->execute($user, $preparation, []);
    $referenceGrant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $referenceGrant->authorizedUsers()->attach($manager);
    $collectReference = fn (string $name, string $csv, string $meaning = 'Reference ID') => app(WarehouseCollectionService::class)->collect($manager, ['grant_id' => $referenceGrant->id, 'series_name' => $name, 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'organization_id', 'meaning' => $meaning], ['name' => 'name', 'meaning' => 'Name']]], UploadedFile::fake()->createWithContent('reference.csv', $csv));
    $reference = $collectReference('Reference', "organization_id,name\n001,Clinic", 'Different key');
    expect($processing->resolveInputs($user, $workflow, ['reference' => $reference->id])['reference']['status'])->toBe('restricted');
    $user->assignRole('exchange-analyst');
    $referenceGrant->authorizedUsers()->attach($user);
    expect($processing->resolveInputs($user, $workflow, ['reference' => $reference->id])['reference']['status'])->toBe('incompatible');
    expect(fn () => $processing->execute($user, $workflow, ['reference' => $reference->id]))->toThrow(ValidationException::class);
    expect(ProcessingRun::count())->toBe(1);
    $compatible = $collectReference('Compatible reference', "organization_id,name\n001,Clinic");
    $differentMeaning = $collectReference('Different meaning', "organization_id,name\n001,Clinic", 'Unrelated identifier');
    expect($processing->resolveInputs($user, $workflow, ['reference' => $differentMeaning->id])['reference']['message'])->toContain('different meaning');
    expect(fn () => $processing->execute($user, $workflow, ['reference' => $differentMeaning->id]))->toThrow(ValidationException::class);
    $badValues = $collectReference('Bad values', "organization_id,name\n,Clinic");
    expect($processing->resolveInputs($user, $workflow, ['reference' => $badValues->id])['reference']['status'])->toBe('incompatible');
    expect(fn () => $processing->execute($user, $workflow, ['reference' => $badValues->id]))->toThrow(ValidationException::class);
    $missingSelection = $collectReference('Missing selection', "organization_id,name\n001,Clinic\n002");
    $unconstrained = $processing->configure($manager, ['name' => 'Inspect all reference rows', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id], ['name' => 'reference', 'default_version_id' => $missingSelection->id]],
        'steps' => [['type' => 'join', 'input' => 'budget', 'with' => 'reference', 'left_field' => 'organization_id', 'right_field' => 'organization_id', 'key_meaning' => 'Reference ID', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined']], 'outputs' => ['joined']]);
    expect($processing->resolveInputs($user, $unconstrained)['reference']['status'])->toBe('incompatible');
    expect(fn () => $processing->execute($user, $unconstrained, []))->toThrow(ValidationException::class);
    $lateField = $collectReference('Late field', "organization_id,amount,organization_name\n001,7,\n002,3,Already present");
    $collision = $processing->configure($manager, ['name' => 'Late alias collision', 'inputs' => [['name' => 'budget', 'default_version_id' => $lateField->id], ['name' => 'reference', 'default_version_id' => $compatible->id]],
        'steps' => [['type' => 'join', 'input' => 'budget', 'with' => 'reference', 'left_field' => 'organization_id', 'right_field' => 'organization_id', 'key_meaning' => 'Reference ID', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined']], 'outputs' => ['joined']]);
    expect($processing->resolveInputs($user, $collision)['budget']['status'])->toBe('incompatible');
    expect($processing->resolveInputs($user, $workflow, ['reference' => $compatible->id])['reference']['status'])->toBe('available');
    $badFields = $processing->configure($manager, ['name' => 'Wrong join field', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id], ['name' => 'reference', 'default_version_id' => $compatible->id]],
        'steps' => [['type' => 'join', 'input' => 'budget', 'with' => 'reference', 'left_field' => 'organization_id', 'right_field' => 'missing_id', 'key_meaning' => 'Reference ID', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined']], 'outputs' => ['joined']]);
    expect($processing->resolveInputs($user, $badFields)['reference']['status'])->toBe('incompatible');
    expect(fn () => $processing->execute($user, $badFields, []))->toThrow(ValidationException::class);
    expect(ProcessingRun::count())->toBe(1);
    expect($processing->resolveInputs($user, $workflow, ['reference' => $compatible->id])['budget']['message'])->toContain('no reference match');
    expect(fn () => $processing->execute($user, $workflow, ['reference' => $compatible->id]))->toThrow(ValidationException::class);
    expect(ProcessingRun::count())->toBe(1);
    $mapped = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Budget key', 'fields' => [
        ['source' => 'organization_id', 'target' => 'budget_key', 'required' => true],
        ['source' => 'amount', 'target' => 'amount', 'required' => true],
    ]]);
    $intermediate = $processing->configure($manager, ['name' => 'Mapped join', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id], ['name' => 'reference', 'default_version_id' => $compatible->id]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapped->id, 'output' => 'mapped'],
            ['type' => 'join', 'input' => 'mapped', 'with' => 'reference', 'left_field' => 'missing_key', 'right_field' => 'organization_id', 'key_meaning' => 'Reference ID', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined']], 'outputs' => ['joined']]);
    expect($processing->resolveInputs($user, $intermediate)['budget']['status'])->toBe('incompatible');
    expect(fn () => $processing->execute($user, $intermediate, []))->toThrow(ValidationException::class);
    expect(ProcessingRun::count())->toBe(1);
    $unmatchedIntermediate = $processing->configure($manager, ['name' => 'Unmatched mapped join', 'inputs' => [['name' => 'budget', 'default_version_id' => $budget->id], ['name' => 'reference', 'default_version_id' => $compatible->id]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapped->id, 'output' => 'mapped'],
            ['type' => 'join', 'input' => 'mapped', 'with' => 'reference', 'left_field' => 'budget_key', 'right_field' => 'organization_id', 'key_meaning' => 'Reference ID', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined']], 'outputs' => ['joined']]);
    expect($processing->resolveInputs($user, $unmatchedIntermediate)['budget']['status'])->toBe('available');
    $failedRun = $processing->execute($user, $unmatchedIntermediate, []);
    expect($failedRun->status)->toBe('FAILED')->and($failedRun->findings['steps'][0])->toContain('no reference match')
        ->and($failedRun->results)->toHaveKey('mapped');
    expect(fn () => $processing->configure($manager, ['name' => 'No join source', 'inputs' => [['name' => 'budget']],
        'steps' => [['type' => 'join', 'input' => 'budget', 'left_field' => 'organization_id', 'right_field' => 'organization_id', 'key_meaning' => 'Reference ID', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined']], 'outputs' => ['joined']]))->toThrow(ValidationException::class);
    expect(fn () => $processing->configure($manager, ['name' => 'No shared key meaning', 'inputs' => [['name' => 'budget'], ['name' => 'reference']],
        'steps' => [['type' => 'join', 'input' => 'budget', 'with' => 'reference', 'left_field' => 'organization_id', 'right_field' => 'organization_id', 'select' => [['field' => 'name', 'as' => 'organization_name']], 'output' => 'joined']], 'outputs' => ['joined']]))->toThrow(ValidationException::class);
    expect(ExchangeDataset::count())->toBe(0);
});

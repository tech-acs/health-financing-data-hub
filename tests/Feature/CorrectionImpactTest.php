<?php

use App\Models\ExchangeAdmissionReview;
use App\Models\ProcessingRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\DatasetDependencyService;
use App\Services\Processing\ProcessingMappingService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\SourceAuthorizationGrantService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('a correction flags versioned downstream results without starting a run or replacing current evidence', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget', 'insurance'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export', 'retention']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id, $reviewer->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $collect = fn (string $csv) => $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March 2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'department', 'meaning' => 'Department'], ['name' => 'amount', 'meaning' => 'Budget allocation', 'unit' => 'ETB', 'currency' => 'ETB']]], UploadedFile::fake()->createWithContent('budget.csv', $csv));
    $first = $collect("department,amount\nClinic,10");
    $warehouse->selectCurrent($manager, $first->edition, $first);
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, ['name' => 'Budget totals', 'inputs' => [['name' => 'budget', 'default_version_id' => $first->id, 'required_fields' => [['name' => 'department', 'type' => 'string'], ['name' => 'amount', 'type' => 'decimal']]]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals'],
        'exchange' => ['totals' => ['dataset_key' => 'monthly-budget', 'name' => 'Monthly budget', 'coverage' => 'March 2024', 'requires_review' => false, 'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'unit' => 'ETB', 'currency' => 'ETB']]]]]);
    $run = $processing->execute($user, $workflow, []);
    $exchange = app(ExchangeDatasetService::class);
    $exchange->decide($reviewer, $exchange->reviews($reviewer)->firstWhere('processing_run_id', $run->id), 'APPROVED', 'Verified the initial budget output.');
    $old = $exchange->catalogue($user)->sole();
    $impact = app(SourceAuthorizationGrantService::class)->impact($manager, $grant);
    expect($impact['warehouse'])->toContain($first->id)
        ->and($impact['processing_run'])->toContain($run->id)
        ->and($impact['exchange'])->toContain($old->id);
    expect(fn () => app(SourceAuthorizationGrantService::class)->impact($user, $grant))->toThrow(AuthorizationException::class);
    $this->actingAs($manager)->get(route('administration.authorization-grants', ['action' => 'revoke', 'grant' => $grant->id]))
        ->assertSuccessful()->assertSee('Dependency impact')->assertSee('Exchange dataset #'.$old->id);
    $corrected = $collect("department,amount\nClinic,12");

    expect($corrected->version_number)->toBe(2)
        ->and($first->edition->fresh()->current_version_id)->toBe($first->id)
        ->and(ProcessingRun::count())->toBe(1)
        ->and($exchange->impact($user, $old)['updated_inputs'])->toBeTrue()
        ->and($exchange->preview($user, $old)[0]['data']['amount'])->toBe('10');
    $this->actingAs($user)->get(route('exchange.datasets.show', $old))->assertSuccessful()
        ->assertSee('Updated inputs')->assertSee('Data lake #'.$corrected->id);
    $this->actingAs($user)->get(route('warehouse.datasets.show', $first->id))->assertSuccessful()
        ->assertSee('Processing runs using this version')->assertSee('Run #'.$run->id);
    $this->actingAs($manager)->get(route('warehouse.datasets.show', $first->id))->assertSuccessful()->assertSee('Run #'.$run->id);
    $rerun = $processing->execute($user, $workflow, ['budget' => $corrected->id]);
    $exchange->decide($reviewer, $exchange->reviews($reviewer)->firstWhere('processing_run_id', $rerun->id), 'APPROVED', 'Verified the corrected budget output.');
    $new = $exchange->catalogue($user)->first();
    expect($rerun->status)->toBe('SUCCEEDED')
        ->and($new->id)->not->toBe($old->id)
        ->and($new->version_number)->toBe(2)
        ->and($exchange->impact($user, $old)['updated_inputs'])->toBeTrue()
        ->and($exchange->current($user, $old))->toBeNull();
    $exchange->selectCurrent($manager, $new);
    expect($exchange->current($user, $old)->id)->toBe($new->id)
        ->and($exchange->preview($user, $old)[0]['data']['amount'])->toBe('10');
    expect(fn () => $exchange->selectCurrent($user, $old))->toThrow(HttpException::class);
    Livewire::actingAs($user)->test('pages::exchange.datasets.show', ['dataset' => $old->id])->call('chooseCurrent')->assertForbidden();
    $this->actingAs($user)->get(route('exchange.datasets.export', $old))->assertSuccessful();
    $third = $collect("department,amount\nClinic,14");
    $reviewRun = $processing->execute($user, $workflow, ['budget' => $third->id]);
    expect($reviewRun->status)->toBe('SUCCEEDED')
        ->and($exchange->catalogue($user))->toHaveCount(2)
        ->and($exchange->current($user, $old)->id)->toBe($new->id);
    $review = $exchange->reviews($reviewer)->firstWhere('processing_run_id', $reviewRun->id);
    expect($review->status)->toBe('PENDING');
    $exchange->decide($reviewer, $review, 'APPROVED', 'Verified corrected source and output.');
    $approved = $exchange->catalogue($user)->first();
    expect($approved->version_number)->toBe(3)
        ->and($exchange->current($user, $old)->id)->toBe($new->id);
    $exchange->selectCurrent($manager, $approved);
    expect($exchange->current($user, $old)->id)->toBe($approved->id);
    $joinDefinition = ['name' => 'Compare budgets', 'inputs' => [['name' => 'budget', 'default_version_id' => $first->id], ['name' => 'reference', 'default_version_id' => $first->id]],
        'steps' => [['type' => 'join', 'input' => 'budget', 'with' => 'reference', 'left_field' => 'department', 'right_field' => 'department', 'key_meaning' => 'Department', 'select' => [['field' => 'amount', 'as' => 'reference_amount']], 'output' => 'joined']], 'outputs' => ['joined'],
        'exchange' => ['joined' => ['dataset_key' => 'budget-comparison', 'name' => 'Budget comparison', 'coverage' => 'March 2024', 'requires_review' => false,
            'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'unit' => 'ETB', 'currency' => 'ETB'], ['name' => 'reference_amount', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'unit' => 'ETB', 'currency' => 'USD']]]]];
    $join = $processing->configure($manager, $joinDefinition);
    $failedJoin = $processing->execute($user, $join, []);
    expect($failedJoin->status)->toBe('FAILED')->and($failedJoin->findings['admission'][0])->toContain('currency');
    $joinDefinition['exchange']['joined']['fields'][2]['currency'] = 'ETB';
    $resolvedJoin = $processing->configure($manager, $joinDefinition);
    expect($processing->execute($user, $resolvedJoin, [])->status)->toBe('SUCCEEDED');
    $grants = app(SourceAuthorizationGrantService::class);
    $this->actingAs($manager)->get(route('administration.authorization-grants', ['action' => 'withdraw', 'grant' => $grant->id]))
        ->assertSuccessful()->assertSee('Withdraw a scoped use')->assertSee('Uses to withdraw');
    expect(fn () => $grants->withdraw($user, $grant, ['concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['export']], 'No exports.'))
        ->toThrow(AuthorizationException::class);
    $grants->withdraw($manager, $grant, ['concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['export']], 'The owner withdrew export rights.');
    $this->actingAs($manager)->get(route('administration.authorization-grants', ['action' => 'withdraw', 'grant' => $grant->id]))
        ->assertSuccessful()->assertSee('Previous scoped withdrawals')->assertSee('The owner withdrew export rights.');
    expect($exchange->preview($user, $old))->not->toBeEmpty()
        ->and($processing->execute($user, $workflow, [])->status)->toBe('SUCCEEDED')
        ->and($grants->authorize($user, ['grant_id' => $grant->id, 'concept' => 'insurance', 'period' => '2024', 'geography' => 'national', 'operation' => 'export'])->id)->toBe($grant->id);
    $this->actingAs($user)->get(route('exchange.datasets.export', $old))->assertForbidden();
    $retention = $grants->withdraw($manager, $grant, ['concept' => 'insurance', 'period' => '2024', 'geography' => 'national', 'operations' => ['retention']], 'Source owner withdrew retention of insurance records.');
    expect($retention->retention_status)->toBe('PENDING_REVIEW');
    expect(fn () => $grants->authorize($user, ['grant_id' => $grant->id, 'concept' => 'insurance', 'period' => '2024', 'geography' => 'national', 'operation' => 'access']))->toThrow(AuthorizationException::class);
    expect($exchange->preview($user, $old))->not->toBeEmpty();
    $grant->update(['effective_until' => now()->subMinute()]);
    expect($processing->viewRun($user, $run->fresh())->results)->toBe([]);
    $grant->update(['effective_until' => now()->addYear()]);
    $grants->withdraw($manager, $grant, ['concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['reuse']], 'Source owner withdrew downstream reuse.');
    expect($grant->fresh()->status->value)->toBe('ACTIVE')
        ->and($exchange->catalogue($user))->toBeEmpty()
        ->and($processing->viewRun($user, $run->fresh())->results)->toBe([]);
    expect(fn () => $exchange->preview($user, $old))->toThrow(HttpException::class);
    app(SourceAuthorizationGrantService::class)->revoke($grant, $manager, 'The source owner withdrew authorization.');
    expect($warehouse->view($manager, $first->fresh())->preview)->toBe([]);
    expect($warehouse->catalogue($manager)->firstWhere('id', $first->id)?->preview)->toBe([]);
    $this->actingAs($manager)->get(route('warehouse.datasets.download', $first->id))->assertForbidden();
    expect($exchange->catalogue($user))->toBeEmpty()
        ->and($processing->viewRun($user, $run->fresh())->results)->toBe([]);
    expect(fn () => $exchange->preview($user, $old))->toThrow(HttpException::class);
    expect(fn () => $processing->execute($user, $workflow, []))->toThrow(AuthorizationException::class);
    $this->actingAs($user)->get(route('exchange.datasets.export', $old))->assertForbidden();
});

test('impact ignores versions already consumed alongside an earlier edition version', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id, $reviewer->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
        'field_descriptions' => [['name' => 'department', 'meaning' => 'Department'], ['name' => 'amount', 'meaning' => 'Budget allocation', 'unit' => 'ETB']]];
    $first = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,10"));
    $second = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,12"));
    $processing = app(ProcessingWorkflowService::class);
    $exchange = app(ExchangeDatasetService::class);
    $approveRun = function (ProcessingRun $run) use ($exchange, $reviewer): void {
        $exchange->decide($reviewer, $exchange->reviews($reviewer)->firstWhere('processing_run_id', $run->id), 'APPROVED', 'Checked the source versions and combined output.');
    };
    $contract = fn (string $key) => ['combined' => ['dataset_key' => $key, 'name' => $key, 'coverage' => 'March', 'requires_review' => false,
        'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'unit' => 'ETB']]]];
    $inputs = [['name' => 'old', 'default_version_id' => $first->id], ['name' => 'new', 'default_version_id' => $second->id]];
    $steps = [['type' => 'union', 'input' => 'old', 'with' => 'new', 'output' => 'combined']];
    $combined = $processing->configure($manager, ['name' => 'Combined Warehouse versions', 'inputs' => $inputs, 'steps' => $steps, 'outputs' => ['combined'], 'exchange' => $contract('warehouse-combined')]);
    $combinedRun = $processing->execute($user, $combined, []);
    expect($combinedRun->status)->toBe('SUCCEEDED');
    $approveRun($combinedRun);
    $warehouseResult = $exchange->catalogue($user)->first();
    expect($exchange->impact($user, $warehouseResult)['updated_inputs'])->toBeFalse();

    $upstreamInputs = [['name' => 'old', 'default_version_id' => $first->id]];
    $upstreamSteps = [['type' => 'union', 'input' => 'old', 'with' => 'old', 'output' => 'combined']];
    $upstream = $processing->configure($manager, ['name' => 'Exchange versions', 'inputs' => $upstreamInputs, 'steps' => $upstreamSteps, 'outputs' => ['combined'], 'exchange' => $contract('exchange-version')]);
    $approveRun($processing->execute($user, $upstream, []));
    $oldExchange = $exchange->catalogue($user)->first();
    $upstreamNew = $processing->configure($manager, ['name' => 'Exchange versions', 'inputs' => [['name' => 'old', 'default_version_id' => $second->id]], 'steps' => $upstreamSteps, 'outputs' => ['combined'], 'exchange' => $contract('exchange-version')]);
    $approveRun($processing->execute($user, $upstreamNew, []));
    $newExchange = $exchange->catalogue($user)->first();
    $downstream = $processing->configure($manager, ['name' => 'Combined source versions', 'inputs' => [['name' => 'old', 'default_version_id' => $first->id], ['name' => 'new', 'default_version_id' => $second->id]],
        'steps' => $steps, 'outputs' => ['combined'], 'exchange' => $contract('exchange-combined')]);
    $downstreamRun = $processing->execute($user, $downstream, []);
    expect($downstreamRun->status)->toBe('SUCCEEDED');
    $approveRun($downstreamRun);
    $exchangeResult = $exchange->catalogue($user)->first();
    expect($exchange->impact($user, $exchangeResult)['updated_inputs'])->toBeFalse();
    $third = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,14"));
    expect($exchange->impact($user, $warehouseResult)['newer_versions'])->toContain(['source' => 'warehouse', 'version_id' => $third->id]);
    $upstreamThird = $processing->configure($manager, ['name' => 'Exchange versions', 'inputs' => [['name' => 'old', 'default_version_id' => $third->id]], 'steps' => $upstreamSteps, 'outputs' => ['combined'], 'exchange' => $contract('exchange-version')]);
    $approveRun($processing->execute($user, $upstreamThird, []));
    $thirdExchange = $exchange->catalogue($user)->first();
    expect($thirdExchange->version_number)->toBe(3)
        ->and($exchange->impact($user, $exchangeResult)['newer_versions'])->toContain(['source' => 'warehouse', 'version_id' => $third->id]);
});

test('renamed columns block a rerun until a manager versions the mapping and contract', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $collect = fn (string $csv) => $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', $csv));
    $first = $collect("department,amount\nClinic,10");
    $processing = app(ProcessingWorkflowService::class);
    $definition = ['name' => 'Budget total', 'inputs' => [['name' => 'budget', 'default_version_id' => $first->id, 'required_fields' => [['name' => 'amount', 'type' => 'decimal']]]], 'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals']];
    $workflow = $processing->configure($manager, $definition);
    $original = $processing->execute($user, $workflow, []);
    $renamed = $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'department', 'meaning' => 'Department'], ['name' => 'allocated', 'meaning' => 'Budget allocation']]], UploadedFile::fake()->createWithContent('budget.csv', "department,allocated\nClinic,12"));
    expect($processing->resolveInputs($user, $workflow, ['budget' => $renamed->id])['budget']['message'])->toContain('amount')
        ->and(ProcessingRun::count())->toBe(1);
    expect(fn () => $processing->execute($user, $workflow, ['budget' => $renamed->id]))->toThrow(ValidationException::class);
    $updated = $processing->configure($manager, [...$definition, 'inputs' => [['name' => 'budget', 'default_version_id' => $renamed->id, 'required_fields' => [['name' => 'allocated', 'type' => 'decimal']]]], 'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'allocated', 'output' => 'totals']]]);
    expect($processing->execute($user, $updated, [])->results['totals'][0]['data']['allocated'])->toBe('12')
        ->and($processing->viewRun($user, $original)->results['totals'][0]['data']['amount'])->toBe('10');
    $join = ['name' => 'Join corrected source', 'inputs' => [['name' => 'budget', 'default_version_id' => $renamed->id], ['name' => 'reference', 'default_version_id' => $renamed->id]],
        'steps' => [['type' => 'join', 'input' => 'budget', 'with' => 'reference', 'left_field' => 'department', 'right_field' => 'department', 'key_meaning' => 'Other meaning', 'select' => [['field' => 'allocated', 'as' => 'reference_amount']], 'output' => 'joined']], 'outputs' => ['joined']];
    $incompatibleJoin = $processing->configure($manager, $join);
    expect($processing->resolveInputs($user, $incompatibleJoin)['budget']['message'])->toContain('different meaning');
    expect(fn () => $processing->execute($user, $incompatibleJoin, []))->toThrow(ValidationException::class);
    $join['steps'][0]['key_meaning'] = 'Department';
    $compatibleJoin = $processing->configure($manager, $join);
    expect($processing->execute($user, $compatibleJoin, [])->status)->toBe('SUCCEEDED');
});

test('a described renamed column can be processed after a manager binds its corrected version', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'];
    $first = $warehouse->collect($user, [...$attributes, 'field_descriptions' => [['name' => 'amount', 'meaning' => 'Budget allocation', 'unit' => 'ETB', 'currency' => 'ETB']]], UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $corrected = $warehouse->collect($user, [...$attributes, 'field_descriptions' => [['name' => 'allocated', 'meaning' => 'Budget allocation', 'unit' => 'ETB', 'currency' => 'ETB']]], UploadedFile::fake()->createWithContent('budget.csv', "allocated\n12"));
    $processing = app(ProcessingWorkflowService::class);
    $oldMapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Old budget', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true]]]);
    $old = $processing->configure($manager, ['name' => 'Budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $first->id, 'required_fields' => [['name' => 'amount', 'type' => 'decimal']]]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $oldMapping->id, 'output' => 'totals']], 'outputs' => ['totals']]);
    expect($processing->resolveInputs($user, $old, ['budget' => $corrected->id])['budget']['status'])->toBe('incompatible');
    $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Renamed budget', 'fields' => [['source' => 'allocated', 'target' => 'amount', 'required' => true]]]);
    $updated = $processing->configure($manager, ['name' => 'Budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $corrected->id, 'required_fields' => [['name' => 'allocated', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'unit' => 'ETB', 'currency' => 'ETB']]]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'totals']], 'outputs' => ['totals']]);
    expect($processing->resolveInputs($user, $updated)['budget']['status'])->toBe('available')
        ->and($processing->execute($user, $updated, [])->results['totals'][0]['data']['amount'])->toBe('12');
});

test('chained mappings cannot silently change the meaning of an admitted field', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $version = $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'amount', 'meaning' => 'Budget allocation', 'unit' => 'ETB', 'currency' => 'ETB']]], UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $mappings = app(ProcessingMappingService::class);
    $first = $mappings->configure($manager, ['name' => 'Intermediate budget', 'fields' => [['source' => 'amount', 'target' => 'intermediate', 'required' => true]]]);
    $second = $mappings->configure($manager, ['name' => 'Final budget', 'fields' => [['source' => 'intermediate', 'target' => 'final_amount', 'required' => true]]]);
    $processing = app(ProcessingWorkflowService::class);
    $definition = ['name' => 'Chained budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $first->id, 'output' => 'intermediate'], ['type' => 'map', 'input' => 'intermediate', 'mapping_id' => $second->id, 'output' => 'final']], 'outputs' => ['final'],
        'exchange' => ['final' => ['dataset_key' => 'chained-budget', 'name' => 'Chained budget', 'coverage' => 'March', 'requires_review' => false,
            'fields' => [['name' => 'final_amount', 'type' => 'decimal', 'meaning' => 'Insurance claims', 'unit' => 'ETB', 'currency' => 'ETB']]]]];
    $workflow = $processing->configure($manager, $definition);
    $failed = $processing->execute($user, $workflow, []);
    expect($failed->status)->toBe('FAILED')->and($failed->findings['admission'][0])->toContain('meaning');
    $explicit = $mappings->configure($manager, ['name' => 'Final budget', 'fields' => [['source' => 'intermediate', 'target' => 'final_amount', 'required' => true,
        'source_meaning' => 'Budget allocation', 'target_meaning' => 'Insurance claims', 'meaning_resolution' => 'Manager documented why this classification represents the new output.']]]);
    $definition['steps'][1]['mapping_id'] = $explicit->id;
    $resolved = $processing->configure($manager, $definition);
    expect($processing->execute($user, $resolved, [])->status)->toBe('SUCCEEDED');
});

test('an undescribed correction remains preserved but visibly needs attention before processing', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach($user);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'];
    $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $corrected = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "amount\n12"));
    expect($corrected->status)->toBe('PRESERVED')->and($corrected->findings)->toBe([]);
    $this->actingAs($user)->get(route('warehouse.datasets.show', $corrected->id))->assertSuccessful()->assertSee('Preview data');
});

test('source meaning unit and currency drift block processing without invalidating prior results', function (string $attribute, string $value) {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $description = ['name' => 'amount', 'meaning' => 'Budget allocation', 'unit' => 'thousands', 'currency' => 'ETB'];
    $collect = fn (array $field) => $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'department', 'meaning' => 'Department'], $field]], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,10"));
    $original = $collect($description);
    $processing = app(ProcessingWorkflowService::class);
    $definition = ['name' => 'Declared budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $original->id, 'required_fields' => [['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'unit' => 'thousands', 'currency' => 'ETB']]]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals']];
    $workflow = $processing->configure($manager, $definition);
    $run = $processing->execute($user, $workflow, []);
    $changed = $collect([...$description, $attribute => $value]);
    $unbound = $processing->configure($manager, [...$definition, 'name' => 'Unbound budget', 'inputs' => [['name' => 'budget']]]);
    expect($processing->resolveInputs($user, $unbound, ['budget' => $changed->id])['budget']['message'])->toContain('meaning');
    $partial = $processing->configure($manager, [...$definition, 'name' => 'Partial contract', 'inputs' => [['name' => 'budget', 'required_fields' => [['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget allocation']]]]]);
    expect($processing->resolveInputs($user, $partial, ['budget' => $changed->id])['budget']['status'])->toBe('incompatible');
    expect($processing->resolveInputs($user, $workflow, ['budget' => $changed->id])['budget']['message'])->toContain($attribute)
        ->and(ProcessingRun::count())->toBe(1);
    expect(fn () => $processing->execute($user, $workflow, ['budget' => $changed->id]))->toThrow(ValidationException::class);
    $newRequirement = ['name' => 'amount', 'type' => 'decimal', 'meaning' => $attribute === 'meaning' ? $value : $description['meaning'], 'unit' => $attribute === 'unit' ? $value : $description['unit'], 'currency' => $attribute === 'currency' ? $value : $description['currency']];
    $updated = $processing->configure($manager, [...$definition, 'inputs' => [['name' => 'budget', 'default_version_id' => $changed->id, 'required_fields' => [$newRequirement]]]]);
    expect($processing->execute($user, $updated, [])->status)->toBe('SUCCEEDED')
        ->and($processing->viewRun($user, $run)->results['totals'][0]['data']['amount'])->toBe('10');
    $output = ['totals' => ['dataset_key' => 'budget-contract', 'name' => 'Budget contract', 'coverage' => 'March', 'requires_review' => false,
        'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'unit' => 'thousands', 'currency' => 'ETB']]]];
    $stale = $processing->configure($manager, [...$definition, 'name' => 'Contract drift', 'inputs' => [['name' => 'budget', 'default_version_id' => $changed->id]], 'exchange' => $output]);
    $failed = $processing->execute($user, $stale, []);
    expect($failed->status)->toBe('FAILED')
        ->and($failed->findings['admission'][0])->toContain($attribute);
    $output['totals']['fields'][1][$attribute] = $value;
    $resolved = $processing->configure($manager, [...$definition, 'name' => 'Contract drift', 'inputs' => [['name' => 'budget', 'default_version_id' => $changed->id]], 'exchange' => $output]);
    expect($processing->execute($user, $resolved, [])->status)->toBe('SUCCEEDED');
    if ($attribute === 'meaning') {
        $identity = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Interpret budget', 'fields' => [
            ['source' => 'department', 'target' => 'department', 'required' => true],
            ['source' => 'amount', 'target' => 'amount', 'required' => true],
        ]]);
        $output['totals']['fields'][1]['meaning'] = 'Harmonized allocation';
        $unresolved = $processing->configure($manager, ['name' => 'Mapped budget meaning', 'inputs' => [['name' => 'budget', 'default_version_id' => $changed->id]],
            'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $identity->id, 'output' => 'totals']], 'outputs' => ['totals'], 'exchange' => $output]);
        $failedMapping = $processing->execute($user, $unresolved, []);
        expect($failedMapping->status)->toBe('FAILED')->and($failedMapping->findings['admission'][0])->toContain('meaning');
        $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Interpret budget', 'fields' => [
            ['source' => 'department', 'target' => 'department', 'required' => true],
            ['source' => 'amount', 'target' => 'amount', 'required' => true, 'source_meaning' => $value, 'target_meaning' => 'Harmonized allocation', 'meaning_resolution' => 'Manager reconciled this classification for the output contract.'],
        ]]);
        $mapped = $processing->configure($manager, ['name' => 'Mapped budget meaning', 'inputs' => [['name' => 'budget', 'default_version_id' => $changed->id]],
            'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'totals']], 'outputs' => ['totals'], 'exchange' => $output]);
        expect($processing->execute($user, $mapped, [])->status)->toBe('SUCCEEDED');
    }
    if ($attribute === 'currency') {
        $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Rename amount', 'fields' => [
            ['source' => 'department', 'target' => 'department', 'required' => true],
            ['source' => 'amount', 'target' => 'renamed_amount', 'required' => true],
        ]]);
        $renamedOutput = $output;
        $renamedOutput['totals']['fields'][1]['name'] = 'renamed_amount';
        $renamedOutput['totals']['fields'][1]['currency'] = 'ETB';
        $mapped = $processing->configure($manager, ['name' => 'Renamed currency', 'inputs' => [['name' => 'budget', 'default_version_id' => $changed->id]],
            'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'totals']], 'outputs' => ['totals'], 'exchange' => $renamedOutput]);
        $failed = $processing->execute($user, $mapped, []);
        expect($failed->status)->toBe('FAILED')->and($failed->findings['admission'][0])->toContain('currency');
    }
})->with(['meaning' => ['meaning', 'Disbursed allocation'], 'unit' => ['unit', 'millions'], 'currency' => ['currency', 'USD']]);

test('a manager can explicitly resolve a corrected field with no longer applicable units and currency', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'];
    $original = $warehouse->collect($user, [...$attributes, 'field_descriptions' => [['name' => 'amount', 'meaning' => 'Budget share', 'unit' => 'ETB', 'currency' => 'ETB']]], UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $corrected = $warehouse->collect($user, [...$attributes, 'field_descriptions' => [['name' => 'amount', 'meaning' => 'Budget share']]], UploadedFile::fake()->createWithContent('budget.csv', "amount\n12"));
    $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Budget share', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true]]]);
    $processing = app(ProcessingWorkflowService::class);
    $definition = ['name' => 'Budget share', 'inputs' => [['name' => 'budget', 'default_version_id' => $corrected->id]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'shares']], 'outputs' => ['shares']];
    $unresolved = $processing->configure($manager, $definition);
    expect($processing->resolveInputs($user, $unresolved)['budget']['status'])->toBe('incompatible');
    $definition['inputs'][0]['required_fields'] = [['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget share', 'unit' => null, 'currency' => null]];
    $definition['exchange'] = ['shares' => ['dataset_key' => 'budget-shares', 'name' => 'Budget shares', 'coverage' => 'March', 'requires_review' => false,
        'fields' => [['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget share', 'unit' => 'ETB', 'currency' => 'ETB']]]];
    $staleOutput = $processing->configure($manager, $definition);
    $failed = $processing->execute($user, $staleOutput, []);
    expect($failed->status)->toBe('FAILED')->and($failed->findings['admission'][0])->toContain('unit');
    $definition['exchange']['shares']['fields'][0]['unit'] = null;
    $definition['exchange']['shares']['fields'][0]['currency'] = null;
    $resolved = $processing->configure($manager, $definition);
    expect($processing->resolveInputs($user, $resolved)['budget']['status'])->toBe('available')
        ->and($processing->execute($user, $resolved, [])->status)->toBe('SUCCEEDED')
        ->and($original->status)->toBe('PRESERVED');
});

test('a corrected version does not depend on continued access to an older version', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $oldGrant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $oldGrant->authorizedUsers()->attach($user);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'amount', 'meaning' => 'Budget allocation', 'unit' => 'ETB']]];
    $old = $warehouse->collect($user, [...$attributes, 'grant_id' => $oldGrant->id], UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $newGrant = SourceAuthorizationGrant::factory()->create(['data_source_id' => $oldGrant->data_source_id, 'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $newGrant->authorizedUsers()->attach([$user->id, $manager->id]);
    $corrected = $warehouse->collect($user, [...$attributes, 'grant_id' => $newGrant->id], UploadedFile::fake()->createWithContent('budget.csv', "amount\n12"));
    $oldGrant->update(['effective_until' => now()->subDay()]);
    $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Budget amount', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true]]]);
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, ['name' => 'New budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $corrected->id, 'required_fields' => [['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'unit' => 'ETB']]]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'totals']], 'outputs' => ['totals']]);
    expect($processing->resolveInputs($user, $workflow)['budget']['status'])->toBe('available')
        ->and($processing->execute($user, $workflow, [])->status)->toBe('SUCCEEDED');
    expect(fn () => $warehouse->processingRecords($user, $old))->toThrow(HttpException::class);
});

test('unavailable historical evidence requires explicit types for corrected fields', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $oldGrant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $oldGrant->authorizedUsers()->attach($user);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'amount', 'meaning' => 'Budget allocation']]];
    $warehouse->collect($user, [...$attributes, 'grant_id' => $oldGrant->id], UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $newGrant = SourceAuthorizationGrant::factory()->create(['data_source_id' => $oldGrant->data_source_id, 'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $newGrant->authorizedUsers()->attach([$user->id, $manager->id]);
    $corrected = $warehouse->collect($user, [...$attributes, 'grant_id' => $newGrant->id], UploadedFile::fake()->createWithContent('budget.csv', "amount\nunknown"));
    $oldGrant->update(['effective_until' => now()->subDay()]);
    $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Amount', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true]]]);
    $processing = app(ProcessingWorkflowService::class);
    $definition = ['name' => 'Corrected amount', 'inputs' => [['name' => 'budget', 'default_version_id' => $corrected->id]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'mapped']], 'outputs' => ['mapped']];
    $unverified = $processing->configure($manager, $definition);
    expect($processing->resolveInputs($user, $unverified)['budget']['status'])->toBe('incompatible')
        ->and($processing->resolveInputs($user, $unverified)['budget']['message'])->toContain('type');
    $definition['inputs'][0]['required_fields'] = [['name' => 'amount', 'type' => 'string', 'meaning' => 'Budget allocation']];
    $verified = $processing->configure($manager, $definition);
    expect($processing->execute($user, $verified, [])->status)->toBe('SUCCEEDED');
});

test('each correction checks type drift against the latest preceding ready version', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
        'field_descriptions' => [['name' => 'amount', 'meaning' => 'Budget allocation']]];
    $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $second = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "amount\nunknown"));
    $processing = app(ProcessingWorkflowService::class);
    $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Amount', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true]]]);
    $definition = ['name' => 'Budget amount', 'inputs' => [['name' => 'budget', 'default_version_id' => $second->id, 'required_fields' => [['name' => 'amount', 'type' => 'string']]]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'mapped']], 'outputs' => ['mapped']];
    $processedSecond = $processing->configure($manager, $definition);
    expect($processing->execute($user, $processedSecond, [])->status)->toBe('SUCCEEDED');
    $third = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "amount\n12"));
    $definition['inputs'][0] = ['name' => 'budget', 'default_version_id' => $third->id];
    $unverified = $processing->configure($manager, $definition);
    expect($processing->resolveInputs($user, $unverified)['budget']['status'])->toBe('incompatible')
        ->and($processing->resolveInputs($user, $unverified)['budget']['message'])->toContain('type');
    $definition['inputs'][0]['required_fields'] = [['name' => 'amount', 'type' => 'decimal']];
    $verified = $processing->configure($manager, $definition);
    expect($processing->execute($user, $verified, [])->status)->toBe('SUCCEEDED');
});

test('a lake input requirement explicitly declaring no currency rejects a currency-bearing version', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $version = $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
        'field_descriptions' => [['name' => 'amount', 'meaning' => 'Budget allocation', 'currency' => 'USD']]], UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $mapping = app(ProcessingMappingService::class)->configure($manager, ['name' => 'Budget amount', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true]]]);
    $processing = app(ProcessingWorkflowService::class);
    $upstream = $processing->configure($manager, ['name' => 'Upstream budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'mapped']], 'outputs' => ['mapped'],
        'exchange' => ['mapped' => ['dataset_key' => 'usd-budget', 'name' => 'USD budget', 'coverage' => 'March', 'requires_review' => false,
            'fields' => [['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget allocation', 'currency' => 'USD']]]]]);
    expect($processing->execute($user, $upstream, [])->status)->toBe('SUCCEEDED');
    $downstream = $processing->configure($manager, ['name' => 'Currency-free budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id,
        'required_fields' => [['name' => 'amount', 'type' => 'decimal', 'currency' => null]]]],
        'steps' => [['type' => 'map', 'input' => 'budget', 'mapping_id' => $mapping->id, 'output' => 'mapped']], 'outputs' => ['mapped']]);
    expect($processing->resolveInputs($user, $downstream)['budget']['status'])->toBe('incompatible')
        ->and($processing->resolveInputs($user, $downstream)['budget']['message'])->toContain('currency');
});

test('version dependencies trace independently prepared outputs back to lake versions', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $user->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $first = $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,10"));
    $processing = app(ProcessingWorkflowService::class);
    $contract = fn (string $key) => ['totals' => ['dataset_key' => $key, 'name' => $key, 'coverage' => 'March', 'requires_review' => false, 'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Allocation', 'unit' => 'ETB']]]];
    $step = ['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals'];
    $prepare = $processing->configure($manager, ['name' => 'Prepare budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $first->id]], 'steps' => [$step], 'outputs' => ['totals'], 'exchange' => $contract('budget')]);
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $grant->authorizedUsers()->attach($reviewer);
    $exchange = app(ExchangeDatasetService::class);
    $approveRun = function (ProcessingRun $run) use ($exchange, $reviewer): void {
        $review = ExchangeAdmissionReview::query()->where('processing_run_id', $run->id)->sole();
        $exchange->decide($reviewer, $review, 'APPROVED', 'Checked source version and output contract.');
    };
    $approveRun($processing->execute($user, $prepare, []));
    $upstream = app(ExchangeDatasetService::class)->catalogue($user)->sole();
    $followup = $processing->configure($manager, ['name' => 'Further totals', 'inputs' => [['name' => 'budget', 'default_version_id' => $first->id]], 'steps' => [$step], 'outputs' => ['totals'], 'exchange' => $contract('budget-further')]);
    $approveRun($processing->execute($user, $followup, []));
    $downstream = app(ExchangeDatasetService::class)->catalogue($user)->first();
    $corrected = $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'department', 'meaning' => 'Department'], ['name' => 'amount', 'meaning' => 'Disbursed budget', 'unit' => 'ETB']]], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,12"));
    $dependencies = app(DatasetDependencyService::class);
    expect($dependencies->dependents($user->country_code, 'warehouse', $first->id))->toContain(['kind' => 'exchange', 'id' => $downstream->id])
        ->and(app(ExchangeDatasetService::class)->impact($user, $downstream)['newer_versions'])->toContain(['source' => 'warehouse', 'version_id' => $corrected->id]);
    $changedContract = $contract('budget');
    $changedContract['totals']['fields'][1]['meaning'] = 'Disbursed budget';
    $reconfigured = $processing->configure($manager, ['name' => 'Prepare budget', 'inputs' => [['name' => 'budget', 'default_version_id' => $corrected->id]], 'steps' => [$step], 'outputs' => ['totals'], 'exchange' => $changedContract]);
    $newRun = $processing->execute($user, $reconfigured, []);
    expect($newRun->findings['admission'][0])->toContain('queued for review');
    expect($newRun->status)->toBe('SUCCEEDED');
    $approveRun($newRun);
    $newUpstream = app(ExchangeDatasetService::class)->catalogue($user)->first();
    expect($processing->resolveInputs($user, $followup, ['budget' => $corrected->id])['budget']['message'])->toContain('meaning')
        ->and($downstream->records[0]['data']['amount'])->toBe('10');
    $unbound = $processing->configure($manager, ['name' => 'Unbound downstream', 'inputs' => [['name' => 'budget']], 'steps' => [$step], 'outputs' => ['totals']]);
    expect($processing->resolveInputs($user, $unbound, ['budget' => $corrected->id])['budget']['message'])->toContain('meaning');
    $approveRun($processing->execute($user, $reconfigured, []));
    $thirdUpstream = app(ExchangeDatasetService::class)->catalogue($user)->first();
    expect($thirdUpstream->version_number)->toBe(3)
        ->and($processing->resolveInputs($user, $unbound, ['budget' => $corrected->id])['budget']['status'])->toBe('incompatible');
    expect(fn () => $processing->execute($user, $followup, ['budget' => $corrected->id]))->toThrow(ValidationException::class);
});

test('an incompatible correction remains preserved with actionable findings and cannot enter processing', function () {
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation']]);
    $grant->authorizedUsers()->attach($user);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'amount', 'meaning' => 'Allocation', 'currency' => 'ETB']]];
    $first = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,10"));
    $corrected = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "department,allocated\nClinic,12"));
    expect($corrected->version_number)->toBe(2)
        ->and($corrected->status)->toBe('PRESERVED')
        ->and($corrected->findings)->toBe([])
        ->and($first->status)->toBe('PRESERVED');
    expect(fn () => $warehouse->processingRecords($user, $corrected))->toThrow(ValidationException::class);
    $this->actingAs($user)->get(route('warehouse.datasets.show', $corrected->id))->assertSuccessful()->assertSee('Preview data');
    $unannotated = $warehouse->collect($user, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,allocated\nClinic,13"));
    $manager = User::factory()->administrator()->create();
    $grant->authorizedUsers()->attach($manager);
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, ['name' => 'Unannotated correction', 'inputs' => [['name' => 'budget', 'default_version_id' => $unannotated->id]],
        'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'allocated', 'output' => 'totals']], 'outputs' => ['totals']]);
    expect($processing->resolveInputs($user, $workflow)['budget']['message'])->toContain('need meaning descriptions')
        ->and($unannotated->status)->toBe('PRESERVED');
    expect(fn () => $processing->execute($user, $workflow, []))->toThrow(ValidationException::class);
});

test('a changed value type blocks an undeclared correction and cannot be silently unioned', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'field_descriptions' => [['name' => 'department', 'meaning' => 'Department'], ['name' => 'amount', 'meaning' => 'Budget allocation']]];
    $original = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,10"));
    $changed = $warehouse->collect($user, $attributes, UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,unknown"));
    $processing = app(ProcessingWorkflowService::class);
    $definition = ['name' => 'Combine editions', 'inputs' => [['name' => 'before', 'default_version_id' => $original->id], ['name' => 'after', 'default_version_id' => $changed->id]],
        'steps' => [['type' => 'union', 'input' => 'before', 'with' => 'after', 'output' => 'combined']], 'outputs' => ['combined']];
    $workflow = $processing->configure($manager, $definition);
    expect($processing->resolveInputs($user, $workflow)['after']['message'])->toContain('changed from numeric to string');
    expect(fn () => $processing->execute($user, $workflow, []))->toThrow(ValidationException::class);
    $resolved = $processing->configure($manager, [...$definition, 'inputs' => [['name' => 'before', 'default_version_id' => $original->id], ['name' => 'after', 'default_version_id' => $changed->id, 'required_fields' => [['name' => 'amount', 'type' => 'string']]]]]);
    $run = $processing->execute($user, $resolved, []);
    expect($run->status)->toBe('FAILED')->and($run->findings['steps'][0])->toContain('incompatible value types');
});

test('union blocks conflicting field meaning units and currencies even without Exchange admission', function (string $attribute, string $newValue) {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $user = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse']]);
    $grant->authorizedUsers()->attach([$user->id, $manager->id]);
    $warehouse = app(WarehouseCollectionService::class);
    $attributes = ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => 'March', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'];
    $amount = ['name' => 'amount', 'meaning' => 'Budget allocation', 'unit' => 'thousands', 'currency' => 'ETB'];
    $original = $warehouse->collect($user, [...$attributes, 'field_descriptions' => [$amount]], UploadedFile::fake()->createWithContent('budget.csv', "amount\n10"));
    $changed = $warehouse->collect($user, [...$attributes, 'field_descriptions' => [[...$amount, $attribute => $newValue]]], UploadedFile::fake()->createWithContent('budget.csv', "amount\n12"));
    $processing = app(ProcessingWorkflowService::class);
    $workflow = $processing->configure($manager, ['name' => 'Combined budget', 'inputs' => [['name' => 'before', 'default_version_id' => $original->id], ['name' => 'after', 'default_version_id' => $changed->id]],
        'steps' => [['type' => 'union', 'input' => 'before', 'with' => 'after', 'output' => 'combined']], 'outputs' => ['combined']]);
    $failed = $processing->execute($user, $workflow, []);
    expect($failed->status)->toBe('FAILED')->and($failed->findings['steps'][0])->toContain('amount', $attribute);
    if ($attribute === 'meaning') {
        $mappings = app(ProcessingMappingService::class);
        $identity = $mappings->configure($manager, ['name' => 'Original amount', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true]]]);
        $unresolved = $mappings->configure($manager, ['name' => 'Corrected amount', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true]]]);
        $steps = [['type' => 'map', 'input' => 'before', 'mapping_id' => $identity->id, 'output' => 'beforeMapped'],
            ['type' => 'map', 'input' => 'after', 'mapping_id' => $unresolved->id, 'output' => 'afterMapped'],
            ['type' => 'union', 'input' => 'beforeMapped', 'with' => 'afterMapped', 'output' => 'combined']];
        $inputs = [['name' => 'before', 'default_version_id' => $original->id], ['name' => 'after', 'default_version_id' => $changed->id]];
        $unresolvedWorkflow = $processing->configure($manager, ['name' => 'Mapped budget', 'inputs' => $inputs, 'steps' => $steps, 'outputs' => ['combined']]);
        expect($processing->execute($user, $unresolvedWorkflow, [])->status)->toBe('FAILED');
        $resolved = $mappings->configure($manager, ['name' => 'Corrected amount', 'fields' => [['source' => 'amount', 'target' => 'amount', 'required' => true,
            'source_meaning' => $newValue, 'target_meaning' => $amount['meaning'], 'meaning_resolution' => 'Manager reconciled this changed classification for the combined dataset.']]]);
        $steps[1]['mapping_id'] = $resolved->id;
        $resolvedWorkflow = $processing->configure($manager, ['name' => 'Mapped budget', 'inputs' => $inputs, 'steps' => $steps, 'outputs' => ['combined']]);
        expect($processing->execute($user, $resolvedWorkflow, [])->status)->toBe('SUCCEEDED');
    }
})->with(['meaning' => ['meaning', 'Claims paid'], 'unit' => ['unit', 'millions'], 'currency' => ['currency', 'USD']]);

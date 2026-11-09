<?php

use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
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
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export'], 'data_usage_terms' => 'Internal analysis only']);
    $grant->authorizedUsers()->attach([$steward->id, $analyst->id]);
    $version = app(WarehouseCollectionService::class)->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,3\nClinic,4"));
    $processing = app(ProcessingWorkflowService::class);
    $exchange = app(ExchangeDatasetService::class);
    $workflow = $processing->configure($manager, ['name' => 'Budget totals', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]], 'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals'], 'exchange' => ['totals' => ['name' => 'Budget by department', 'coverage' => '2024', 'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Responsible department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Allocated budget', 'unit' => 'ETB']], 'requires_review' => false]]]);

    expect($exchange->catalogue($analyst))->toBeEmpty();
    $run = $processing->execute($steward, $workflow, []);
    expect($run->status)->toBe('SUCCEEDED');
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

    $outsider = User::factory()->create();
    expect(fn () => $exchange->catalogue($outsider))->toThrow(HttpException::class);
    $this->actingAs($outsider)->get(route('exchange.datasets.index'))->assertForbidden();
    expect(fn () => $exchange->preview($outsider, $dataset))->toThrow(HttpException::class);
    $this->actingAs($outsider)->get(route('exchange.datasets.show', $dataset))->assertForbidden();
    $this->actingAs($outsider)->get(route('exchange.datasets.export', $dataset))->assertForbidden();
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
    $contract = ['name' => 'Insurance premiums', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'scheme', 'type' => 'string', 'meaning' => 'Insurance scheme'], ['name' => 'premium', 'type' => 'decimal', 'meaning' => 'Collected premiums', 'unit' => 'ETB']]];
    $households = ['name' => 'Covered households', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'scheme', 'type' => 'string', 'meaning' => 'Insurance scheme'], ['name' => 'households', 'type' => 'integer', 'meaning' => 'Households covered']]];
    $workflow = $processing->configure($manager, ['name' => 'Insurance', ...$base, 'steps' => [...$base['steps'], ['type' => 'aggregate', 'input' => 'source', 'group_by' => ['scheme'], 'value_field' => 'households', 'output' => 'coverage']], 'outputs' => ['premiums', 'coverage'], 'exchange' => ['premiums' => $contract, 'coverage' => $households]]);
    expect($processing->execute($steward, $workflow, [])->status)->toBe('SUCCEEDED')
        ->and($exchange->catalogue($analyst))->toHaveCount(2)
        ->and($exchange->catalogue($analyst)->first()->metadata['fields'][1]['name'])->toBe('households');

    $review = $processing->configure($manager, ['name' => 'Reviewed insurance', ...$base, 'exchange' => ['premiums' => [...$contract, 'requires_review' => true]]]);
    $reviewRun = $processing->execute($steward, $review, []);
    expect($reviewRun->status)->toBe('SUCCEEDED')->and($reviewRun->findings['admission'][0])->toContain('separate review')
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
        'exchange' => ['totals' => ['name' => 'Totals', 'coverage' => '2024', 'requires_review' => false, 'fields' => [
            ['name' => 'department', 'type' => 'string', 'meaning' => 'Department'],
            ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Amount'],
        ]]],
    ]);
    $processing->execute($steward, $workflow, []);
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
    $contract = ['totals' => ['name' => 'Clinic totals', 'coverage' => '2024', 'requires_review' => false, 'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Allocation', 'unit' => 'ETB']]]];
    Livewire::actingAs($manager)->test('pages::processing.workflows.index')->set('name', 'Clinic totals')->set('defaultVersionId', $version->id)->set('exchangeContract', json_encode($contract))->call('configure')->assertHasNoErrors();
    $workflow = app(ProcessingWorkflowService::class)->workflows($steward)->firstOrFail();
    Livewire::actingAs($steward)->test('pages::processing.workflows.index')->set('workflowId', $workflow->id)->call('execute')->assertHasNoErrors()->assertSee('Browse Data Exchange');
    $this->actingAs($steward)->get(route('exchange.datasets.index'))->assertSuccessful()->assertSee('Clinic totals');
});

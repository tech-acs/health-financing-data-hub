<?php

use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Processing\ProcessingWorkflowService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('review decisions are version-specific and cannot be bypassed by execution or direct admission', function () {
    Storage::fake(config('filesystems.default'));
    $manager = User::factory()->administrator()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('approver');
    $steward = User::factory()->create();
    $analyst = User::factory()->create();
    $analyst->assignRole('exchange-analyst');
    $grant = SourceAuthorizationGrant::factory()->create(['status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'], 'geographies' => ['national'], 'operations' => ['staging', 'access', 'transformation', 'reuse', 'export']]);
    $grant->authorizedUsers()->attach([$steward->id, $reviewer->id, $analyst->id]);
    $version = app(WarehouseCollectionService::class)->collect($steward, ['grant_id' => $grant->id, 'series_name' => 'Budget', 'coverage' => '2024', 'concept' => 'budget', 'period' => '2024', 'geography' => 'national'], UploadedFile::fake()->createWithContent('budget.csv', "department,amount\nClinic,3"));
    $processing = app(ProcessingWorkflowService::class);
    $exchange = app(ExchangeDatasetService::class);
    $definition = ['name' => 'Budget review', 'inputs' => [['name' => 'budget', 'default_version_id' => $version->id]], 'steps' => [['type' => 'aggregate', 'input' => 'budget', 'group_by' => ['department'], 'value_field' => 'amount', 'output' => 'totals']], 'outputs' => ['totals'], 'exchange' => ['totals' => ['dataset_key' => 'budget-totals', 'name' => 'Budget totals', 'coverage' => '2024', 'requires_review' => true, 'fields' => [['name' => 'department', 'type' => 'string', 'meaning' => 'Department'], ['name' => 'amount', 'type' => 'decimal', 'meaning' => 'Budget', 'unit' => 'ETB']]]]];
    $workflow = $processing->configure($manager, $definition);
    expect(fn () => $processing->configure($manager, [...$definition, 'exchange' => ['totals' => array_diff_key($definition['exchange']['totals'], ['dataset_key' => true])]]))->toThrow(ValidationException::class);
    $run = $processing->execute($steward, $workflow, []);
    $pending = $exchange->reviews($reviewer)->sole();
    expect($pending->status)->toBe('PENDING')->and($pending->processing_run_id)->toBe($run->id)
        ->and($exchange->catalogue($analyst))->toBeEmpty();
    $this->actingAs($reviewer)->get(route('exchange.reviews.show', $pending))->assertSuccessful()->assertSee('Data lake version #'.$version->id)->assertSee('Output preview')->assertSee('Clinic');
    $this->get('/data-warehouse/reviews/'.$pending->id)->assertSuccessful()->assertSee('Output preview');
    $this->actingAs($analyst)->get(route('exchange.reviews.show', $pending))->assertForbidden();
    $this->get('/data-warehouse/reviews/'.$pending->id)->assertForbidden();
    $this->followingRedirects()->get('/exchange/reviews/'.$pending->id)->assertForbidden();
    $this->actingAs($steward)->get(route('processing.runs.show', $run))->assertSuccessful()->assertSee('Pending review');
    $steward->assignRole('approver');
    expect(fn () => $exchange->review($steward, $pending))->toThrow(HttpException::class);
    $this->actingAs($steward)->get(route('exchange.reviews.show', $pending))->assertForbidden();
    expect(fn () => $exchange->review($steward, $pending))->toThrow(HttpException::class);
    expect(fn () => $exchange->decide($steward, $pending, 'APPROVED', 'Looks good'))->toThrow(HttpException::class);
    expect(fn () => $exchange->decide($reviewer, $pending, 'REJECTED', ''))->toThrow(ValidationException::class);
    expect(fn () => $exchange->decide($reviewer, $pending, 'REJECTED', 'Missing source period.'))->toThrow(ValidationException::class);
    $exchange->decide($reviewer, $pending, 'REJECTED', 'Missing source period.', 'Add the correct source period and rerun.');
    $this->actingAs($steward)->get(route('processing.runs.show', $run))->assertSuccessful()->assertSee('Add the correct source period and rerun.');
    expect($pending->fresh()->status)->toBe('REJECTED')->and($pending->fresh()->findings)->toContain('Add the correct source period and rerun.')
        ->and($exchange->catalogue($analyst))->toBeEmpty();
    expect(fn () => $exchange->decide($reviewer, $pending, 'APPROVED', 'Now approved'))->toThrow(HttpException::class);
    expect(fn () => $exchange->admit($steward, $run))->toThrow(HttpException::class);

    $secondRun = $processing->execute($steward, $workflow, []);
    $second = $exchange->reviews($reviewer)->firstWhere('processing_run_id', $secondRun->id);
    expect($second->status)->toBe('PENDING')->and($second->id)->not->toBe($pending->id);
    Livewire::actingAs($reviewer)->test('pages::exchange.reviews.index', ['review' => $second->id])->set('decisionFinding', 'Verified source and totals.')->call('decide', 'APPROVED')->assertHasNoErrors()->assertSee('Output admitted');
    $dataset = $exchange->catalogue($analyst)->sole();
    expect($dataset->processing_run_id)->toBe($secondRun->id)
        ->and($dataset->metadata['provenance']['review']['reviewer_id'])->toBe($reviewer->id)
        ->and($pending->fresh()->status)->toBe('REJECTED');
    $this->actingAs($analyst)->get(route('exchange.datasets.export', $dataset))->assertSuccessful();

    $direct = $processing->configure($manager, [...$definition, 'name' => 'Direct budget', 'exchange' => ['totals' => [...$definition['exchange']['totals'], 'requires_review' => false]]]);
    expect($processing->execute($steward, $direct, [])->status)->toBe('SUCCEEDED')
        ->and($exchange->catalogue($analyst))->toHaveCount(2);
    expect(fn () => $exchange->requireReview($steward, 'Budget totals', true))->toThrow(HttpException::class);
    Livewire::actingAs($manager)->test('pages::exchange.datasets.requirements.create')->set('reviewDatasetKey', 'budget-totals')->call('save')->assertHasNoErrors()->assertRedirect();
    Livewire::actingAs($manager)->test('pages::exchange.datasets.requirements.index')->assertSee('Separate review required');
    Livewire::actingAs($steward)->test('pages::exchange.datasets.requirements.create')->set('reviewDatasetKey', 'budget-totals')->call('save')->assertForbidden();
    $policy = $exchange->reviewRequirements($manager)->sole();
    $this->actingAs($manager)->get(route('exchange.datasets.requirements.edit', $policy))->assertSuccessful()->assertSee('Edit admission requirement');
    $this->actingAs($steward)->get(route('exchange.datasets.requirements.edit', $policy))->assertForbidden();
    Livewire::actingAs($manager)->test('pages::exchange.datasets.requirements.edit', ['requirement' => $policy->id])
        ->set('requiresReview', false)->call('save')->assertHasNoErrors()->assertRedirect();
    expect($policy->fresh()->requires_review)->toBeFalse();
    Livewire::actingAs($manager)->test('pages::exchange.datasets.requirements.edit', ['requirement' => $policy->id])
        ->set('requiresReview', true)->call('save')->assertHasNoErrors();
    $renamed = $processing->configure($manager, [...$definition, 'name' => 'Renamed workflow', 'exchange' => ['totals' => [...$definition['exchange']['totals'], 'name' => 'Renamed budget display', 'requires_review' => false]]]);
    $alternateRun = $processing->execute($steward, $renamed, []);
    expect($alternateRun->status)->toBe('SUCCEEDED')
        ->and($exchange->reviews($reviewer)->firstWhere('processing_run_id', $alternateRun->id)->status)->toBe('PENDING')
        ->and($exchange->catalogue($analyst))->toHaveCount(2);
    $legacy = $processing->configure($manager, [...$definition, 'name' => 'Previously saved workflow']);
    $oldContract = $legacy->exchange;
    unset($oldContract['totals']['dataset_key']);
    DB::table($legacy->getTable())->where('id', $legacy->id)->update(['exchange' => json_encode($oldContract)]);
    $legacyRun = $processing->execute($steward, $legacy->fresh(), []);
    expect($legacyRun->status)->toBe('SUCCEEDED')
        ->and($exchange->reviews($reviewer)->firstWhere('processing_run_id', $legacyRun->id)->status)->toBe('PENDING');
    $this->actingAs($reviewer)->get(route('exchange.reviews.show', $exchange->reviews($reviewer)->firstWhere('processing_run_id', $legacyRun->id)))
        ->assertSuccessful()->assertSee('Legacy dataset key inferred from');
    $thirdRun = $processing->execute($steward, $workflow, []);
    $third = $exchange->reviews($reviewer)->firstWhere('processing_run_id', $thirdRun->id);
    $grant->update(['operations' => ['staging', 'access', 'transformation', 'export']]);
    expect($exchange->reviews($reviewer))->toBeEmpty();
    expect(fn () => $exchange->decide($reviewer, $third, 'APPROVED', 'Verified source and totals.'))->toThrow(HttpException::class);
    expect($exchange->catalogue($analyst))->toBeEmpty();
    $reviewer->update(['country_code' => 'KEN']);
    expect(fn () => $exchange->review($reviewer, $pending))->toThrow(HttpException::class);
});

test('the review queue denies users without reviewer capability', function () {
    $this->actingAs(User::factory()->create())->get(route('exchange.reviews.index'))->assertForbidden();
});

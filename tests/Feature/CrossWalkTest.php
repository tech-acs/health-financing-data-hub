<?php

use App\Enums\CanonicalShaFactType;
use App\Enums\SourceMappingRuleStatus;
use App\Enums\SourceRowExclusionStatus;
use App\Enums\SourceRowStatus;
use App\Models\AccountingRound;
use App\Models\CanonicalShaFact;
use App\Models\DataSource;
use App\Models\ReportingPeriod;
use App\Models\RoleAssignment;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\SourceRowExclusion;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\CrossWalkAccumulatorService;
use App\Services\CrossWalkService;
use App\Services\RoleDefinitionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $creator = User::factory()->administrator()->create();
    $round = AccountingRound::query()->create([
        'round_id' => (string) str()->uuid(),
        'country_code' => config('health_financing.instance.country_code'),
        'name' => 'Cross-walk test round',
        'purpose' => 'Exercise cross-walk workflows.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'status' => 'DRAFT',
        'created_by_user_id' => $creator->id,
        'opened_at' => now(),
    ]);
    $period = ReportingPeriod::query()->updateOrCreate(
        ['country_code' => config('health_financing.instance.country_code'), 'label' => '2024'],
        ['period_id' => (string) str()->uuid(), 'period_type' => 'calendar_year', 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31', 'is_active' => true],
    );
    $round->periods()->sync([$period->id]);
    $round->update(['status' => 'OPEN', 'opened_at' => now()]);

    $this->withSession(['health_financing.accounting_round_id' => $round->id]);
});

function crossWalkReviewer(): User
{
    return User::factory()->administrator()->create();
}

function crossWalkRound(): AccountingRound
{
    return AccountingRound::query()->where('name', 'Cross-walk test round')->firstOrFail();
}

function approvedDecisionFor(StagedSource $source): SourceDecision
{
    return SourceDecision::factory()->create([
        'accounting_round_id' => crossWalkRound()->id,
        'status' => 'APPROVED',
        'selected_staged_source_id' => $source->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
    ]);
}

function authorizeCrossWalkReviewer(StagedSource $source, User $reviewer): void
{
    $source->authorizationGrant->authorizedUsers()->syncWithoutDetaching([$reviewer->id]);
}

test('reviewers can create, approve, and retire versioned mapping rules', function () {
    $reviewer = crossWalkReviewer();
    $approver = crossWalkReviewer();
    $dataSource = DataSource::factory()->create(['code' => 'IFMIS']);
    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'actions' => ['approve:mapping'],
    ]);
    $rule = app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'data_source_id' => $dataSource->id,
        'source_label' => 'Hospital medicines',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.5.1'],
        'icha_classification_versions' => ['HC' => 'SHA-2011'],
        'split_ratio' => 1,
    ]);

    expect($rule->status)->toBe(SourceMappingRuleStatus::Draft);
    expect(fn () => app(CrossWalkService::class)->approveRule($rule, $reviewer))->toThrow(AuthorizationException::class);
    app(CrossWalkService::class)->approveRule($rule, $approver);
    expect($rule->fresh()->status)->toBe(SourceMappingRuleStatus::Approved);
    app(CrossWalkService::class)->retireRule($rule->fresh(), $approver);

    expect($rule->fresh()->status)->toBe(SourceMappingRuleStatus::Retired);
});

test('reviewers can edit a draft mapping rule before approval', function () {
    $reviewer = crossWalkReviewer();
    $dataSource = DataSource::factory()->create(['code' => 'NHA']);
    $rule = SourceMappingRule::factory()->create([
        'data_source_id' => $dataSource->id,
        'created_by_user_id' => $reviewer->id,
        'source_system' => 'NHA',
        'source_code' => 'NHA_PRIVATE_AMBULATORY',
        'source_label' => 'Private employers - ambulatory care',
        'status' => SourceMappingRuleStatus::Draft,
        'icha_dimensions' => ['HC' => 'HC.1', 'HP' => 'HP.1.1', 'HF' => 'HF.1.1', 'FS' => 'FS.1'],
    ]);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->set('view', 'rules')
        ->call('editRule', $rule->id)
        ->assertSet('editingRuleId', $rule->id)
        ->assertSee('role="dialog"', false)
        ->set('ichaDimensions', ['HC' => 'HC.1.3', 'HP' => 'HP.3.1', 'HF' => 'HF.2.3', 'FS' => 'FS.6.2'])
        ->call('saveRule')
        ->assertSet('editingRuleId', null)
        ->assertSee('Draft cross-walk rule updated.');

    expect($rule->fresh()->icha_dimensions)->toBe(['HC' => 'HC.1.3', 'HP' => 'HP.3.1', 'HF' => 'HF.2.3', 'FS' => 'FS.6.2'])
        ->and($rule->fresh()->status)->toBe(SourceMappingRuleStatus::Draft);
});

test('cross-walk rules require a data source', function () {
    $reviewer = crossWalkReviewer();

    expect(fn () => app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'source_label' => 'Hospital medicines',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.5.1'],
        'icha_classification_versions' => ['HC' => 'SHA-2011'],
        'split_ratio' => 1,
    ]))->toThrow(ValidationException::class);
});

test('mapping rules reject effective dates that do not cover the dataset period', function () {
    $reviewer = crossWalkReviewer();
    $dataSource = DataSource::factory()->create(['code' => 'IFMIS']);

    expect(fn () => app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'data_source_id' => $dataSource->id,
        'source_label' => 'Hospital medicines',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.5.1'],
        'icha_classification_versions' => ['HC' => 'SHA-2011'],
        'split_ratio' => 1,
        'effective_from' => '2026-08-20',
        'data_period' => '2024',
    ]))->toThrow(ValidationException::class, 'do not cover dataset period 2024');
});

test('mapping rule dates must cover the full governed fiscal period', function () {
    $reviewer = crossWalkReviewer();
    $dataSource = DataSource::factory()->create(['code' => 'IFMIS']);
    ReportingPeriod::query()->updateOrCreate([
        'country_code' => config('health_financing.instance.country_code'),
        'label' => 'FY 2024/25',
    ], [
        'period_id' => (string) str()->uuid(),
        'period_type' => 'fiscal_year',
        'starts_on' => '2024-07-01',
        'ends_on' => '2025-06-30',
        'is_active' => true,
    ]);

    expect(fn () => app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'data_source_id' => $dataSource->id,
        'source_label' => 'Hospital medicines',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.5.1'],
        'icha_classification_versions' => ['HC' => 'SHA-2011'],
        'split_ratio' => 1,
        'effective_from' => '2024-01-01',
        'effective_until' => '2024-12-31',
        'data_period' => 'FY 2024/25',
    ]))->toThrow(ValidationException::class, 'do not cover dataset period FY 2024/25');
});

test('mapping accumulator reports an effective-period validation error instead of silently excluding an allocation', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    SourceRow::factory()->create(['staged_source_id' => $source->id, 'period' => '2024']);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->set('view', 'create')
        ->set('stagedSourceId', $source->id)
        ->set('ichaDimensionKey', 'HC')
        ->set('ichaDimensionValue', 'HC.6.2')
        ->set('splitRatio', '1')
        ->set('effectiveFrom', '2026-08-20')
        ->call('saveAllocation')
        ->assertHasErrors(['effectiveFrom'])
        ->assertSee('do not cover dataset period 2024');

    expect(SourceMappingRule::query()->count())->toBe(0);
});

test('mapping accumulator explains existing allocations excluded by their effective dates', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    SourceRow::factory()->create([
        'staged_source_id' => $source->id,
        'period' => '2024',
        'source_label' => 'Hospital medicines',
        'source_code' => 'MED-001',
    ]);
    SourceMappingRule::factory()->create([
        'data_source_id' => $source->data_source_id,
        'created_by_user_id' => $reviewer->id,
        'source_label' => 'Hospital medicines',
        'source_code' => 'MED-001',
        'effective_from' => '2026-08-20',
        'status' => SourceMappingRuleStatus::Draft,
    ]);

    $snapshot = app(CrossWalkAccumulatorService::class)->snapshot($source);
    $item = $snapshot['items']->first();

    expect($item['validation_messages']->first())
        ->toContain('do not cover dataset period 2024')
        ->and($item['excluded_rules'])->toHaveCount(1)
        ->and($item['rules'])->toHaveCount(0);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->set('view', 'create')
        ->set('stagedSourceId', $source->id)
        ->assertSee('Existing allocation needs date correction')
        ->assertSee('do not cover dataset period 2024');
});

test('local mapping approvers may approve their own draft rule when explicitly enabled', function () {
    config(['health_financing.governance.allow_self_approval' => true]);

    $reviewer = crossWalkReviewer();
    RoleAssignment::factory()->create([
        'user_id' => $reviewer->id,
        'actions' => ['approve:mapping'],
    ]);
    $dataSource = DataSource::factory()->create(['code' => 'IFMIS']);
    $rule = app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'data_source_id' => $dataSource->id,
        'source_label' => 'Hospital medicines',
        'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.5.1'],
        'icha_classification_versions' => ['HC' => 'SHA-2011'],
        'split_ratio' => 1,
    ]);

    app(CrossWalkService::class)->approveRule($rule, $reviewer);

    expect($rule->fresh()->status)->toBe(SourceMappingRuleStatus::Approved);
});

test('a package scoped approver cannot approve a mapping rule', function () {
    $reviewer = crossWalkReviewer();
    $packageApprover = User::factory()->create();
    app(RoleDefinitionService::class)->create([
        'name' => 'package-only-reviewer',
        'permissions' => ['approve:package'],
    ]);
    RoleAssignment::factory()->create([
        'user_id' => $packageApprover->id,
        'role' => 'package-only-reviewer',
        'actions' => [],
    ]);
    $packageApprover->assignRole('package-only-reviewer');
    $rule = SourceMappingRule::factory()->create([
        'created_by_user_id' => $reviewer->id,
        'status' => SourceMappingRuleStatus::Draft,
    ]);

    expect(fn () => app(CrossWalkService::class)->approveRule($rule, $packageApprover))
        ->toThrow(AuthorizationException::class);
});

test('approved decisions and mapping rules produce immutable observed canonical facts', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    authorizeCrossWalkReviewer($source, $reviewer);
    $selectedDecision = approvedDecisionFor($source);
    $otherRound = testActiveAccountingRound($reviewer, 'Parallel cross-walk round');
    SourceDecision::factory()->create([
        'accounting_round_id' => $otherRound->id,
        'status' => 'APPROVED',
        'selected_staged_source_id' => $source->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
    ]);
    $rule = SourceMappingRule::factory()->create(['data_source_id' => $source->data_source_id, 'created_by_user_id' => $reviewer->id]);
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_label' => 'Hospital medicines']);

    $fact = app(CrossWalkService::class)->mapRow($row, $rule, $reviewer, crossWalkRound());

    expect($fact->fact_type)->toBe(CanonicalShaFactType::Observed)
        ->and($fact->value)->toBe('10000000.00000000')
        ->and($fact->lineage['source_decision_id'])->toBe($selectedDecision->decision_id)
        ->and($fact->lineage['mapping_rule_version'])->toBe($rule->version)
        ->and($row->fresh()->status)->toBe(SourceRowStatus::Mapped)
        ->and(fn () => $fact->update(['value' => 1]))->toThrow(LogicException::class);
});

test('approved rules transform all matching rows in one staged dataset', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    authorizeCrossWalkReviewer($source, $reviewer);
    approvedDecisionFor($source);
    SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_code' => 'MED-001', 'source_label' => 'Hospital medicines']);
    SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_code' => 'MED-002', 'source_label' => 'Hospital medicines']);
    SourceMappingRule::factory()->create([
        'data_source_id' => $source->data_source_id,
        'created_by_user_id' => $reviewer->id,
        'source_code' => null,
        'source_label' => 'Hospital medicines',
        'status' => SourceMappingRuleStatus::Approved,
    ]);

    $result = app(CrossWalkService::class)->transformDataset($source, $reviewer, crossWalkRound());

    expect($result['facts_created'])->toBe(2)
        ->and($result['rows_mapped'])->toBe(2)
        ->and($result['rows_skipped'])->toBe(0)
        ->and(CanonicalShaFact::query()->where('staged_source_id', $source->id)->count())->toBe(2)
        ->and(SourceRow::query()->where('staged_source_id', $source->id)->where('status', SourceRowStatus::Mapped)->count())->toBe(2);
});

test('dataset transformation reports rows without an approved matching rule', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    authorizeCrossWalkReviewer($source, $reviewer);
    approvedDecisionFor($source);
    SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_label' => 'Unmapped medicines']);

    $result = app(CrossWalkService::class)->transformDataset($source, $reviewer, crossWalkRound());

    expect($result['facts_created'])->toBe(0)
        ->and($result['rows_mapped'])->toBe(0)
        ->and($result['rows_skipped'])->toBe(1)
        ->and($result['errors'][0]['reason'])->toContain('No approved cross-walk rule');
});

test('split ratios produce apportioned facts with their basis', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    authorizeCrossWalkReviewer($source, $reviewer);
    approvedDecisionFor($source);
    $rule = SourceMappingRule::factory()->create([
        'data_source_id' => $source->data_source_id,
        'created_by_user_id' => $reviewer->id,
        'split_ratio' => 0.25,
        'split_basis' => 'Facility expenditure share',
    ]);
    $secondRule = SourceMappingRule::factory()->create([
        'data_source_id' => $source->data_source_id,
        'created_by_user_id' => $reviewer->id,
        'icha_dimensions' => ['health_care_function' => 'outpatient'],
        'split_ratio' => 0.75,
        'split_basis' => 'Facility expenditure share',
    ]);
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id]);

    $fact = app(CrossWalkService::class)->mapRow($row, $rule, $reviewer, crossWalkRound());
    $secondFact = app(CrossWalkService::class)->mapRow($row->fresh(), $secondRule, $reviewer, crossWalkRound());

    expect($fact->fact_type)->toBe(CanonicalShaFactType::Apportioned)
        ->and($fact->value)->toBe('2500000.00000000')
        ->and($fact->split_basis)->toBe('Facility expenditure share')
        ->and($secondFact->value)->toBe('7500000.00000000')
        ->and($secondFact->lineage['split_ratio'])->toBe(0.75);
});

test('the same mapping rule cannot be applied to one source row twice', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    authorizeCrossWalkReviewer($source, $reviewer);
    approvedDecisionFor($source);
    $rule = SourceMappingRule::factory()->create([
        'data_source_id' => $source->data_source_id,
        'created_by_user_id' => $reviewer->id,
        'split_ratio' => 0.5,
        'split_basis' => 'Facility expenditure share',
    ]);
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id]);

    app(CrossWalkService::class)->mapRow($row, $rule, $reviewer, crossWalkRound());

    expect(fn () => app(CrossWalkService::class)->mapRow($row->fresh(), $rule, $reviewer, crossWalkRound()))
        ->toThrow(ValidationException::class)
        ->and(CanonicalShaFact::query()->where('source_row_id', $row->id)->count())->toBe(1);
});

test('unmatched source rows remain in the review queue instead of disappearing', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    authorizeCrossWalkReviewer($source, $reviewer);
    $rule = SourceMappingRule::factory()->create(['data_source_id' => $source->data_source_id, 'created_by_user_id' => $reviewer->id, 'source_label' => 'Different label']);
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_label' => 'Unknown source label']);

    $fact = app(CrossWalkService::class)->mapRow($row, $rule, $reviewer, crossWalkRound());

    expect($fact)->toBeNull()
        ->and($row->fresh()->status)->toBe(SourceRowStatus::Review)
        ->and($row->fresh()->unmatched_reason)->not->toBeNull();
});

test('boundary exclusions resolve only after approval and preserve the source row', function () {
    $reviewer = crossWalkReviewer();
    $approver = crossWalkReviewer();
    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'actions' => ['approve:mapping'],
        'effective_from' => now()->subMinute(),
        'effective_until' => now()->addDay(),
    ]);
    $source = StagedSource::factory()->create();
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id]);

    $exclusion = app(CrossWalkService::class)->createExclusion($row, $reviewer, [
        'excluded_ratio' => 1,
        'reason_code' => 'OUTSIDE_SHA_HEALTHCARE_BOUNDARY',
        'rationale' => 'This valid source line is outside the healthcare expenditure boundary.',
    ]);

    expect($row->fresh()->status)->toBe(SourceRowStatus::Unmapped)
        ->and($exclusion->status)->toBe(SourceRowExclusionStatus::Draft);

    app(CrossWalkService::class)->approveExclusion($exclusion, $approver);

    expect($row->fresh()->status)->toBe(SourceRowStatus::Excluded)
        ->and(SourceRowExclusion::query()->where('status', SourceRowExclusionStatus::Approved)->count())->toBe(1);
});

test('boundary exclusions cannot exceed the unresolved source-row ratio', function () {
    $reviewer = crossWalkReviewer();
    $row = SourceRow::factory()->create();

    expect(fn () => app(CrossWalkService::class)->createExclusion($row, $reviewer, [
        'excluded_ratio' => 1.01,
        'reason_code' => 'OUTSIDE_SHA_HEALTHCARE_BOUNDARY',
        'rationale' => 'Invalid allocation.',
    ]))->toThrow(ValidationException::class);
});

test('cross-walk review is scoped to authorized Ethiopia reviewers', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks')
        ->assertSuccessful()
        ->assertSee('Dataset mapping');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/sources/cross-walks')
        ->assertForbidden();
});

test('cross-walk review defaults to the mapping workspace and opens forms explicitly', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    SourceRow::factory()->create(['staged_source_id' => $source->id]);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->assertSet('view', 'mapping-workspace')
        ->assertSee('Cross-walk summary')
        ->assertSee('Rows needing review')
        ->assertDontSee('Canonical SHA cells')
        ->assertDontSee('Map a staged dataset')
        ->call('create')
        ->assertSet('view', 'create')
        ->set('stagedSourceId', $source->id)
        ->assertSee('Choose a staged dataset')
        ->assertSee('Mapping accumulator')
        ->assertSee('HC: Health care function')
        ->assertSee('HP: Health care provider')
        ->assertSee('HF: Health care financing schemes')
        ->assertSee('FS: Revenues of financing schemes')
        ->assertSee('Share of this source line assigned to the selected category.')
        ->assertSee('Documented justification for the split ratio.')
        ->assertSee('inline-flex shrink-0 items-center gap-2 whitespace-nowrap', false)
        ->assertSee('order-last space-y-5 xl:order-first', false)
        ->assertSee('order-first rounded-panel border border-border bg-surface xl:order-last', false)
        ->assertDontSee('SHA-2011 classification axis for this mapping.')
        ->assertDontSee('Canonical SHA-2011 category assigned to this source record.')
        ->assertDontSee('First reporting date when this mapping rule applies.')
        ->assertDontSee('provisional and cannot be used to create a production mapping')
        ->call('index')
        ->assertSet('view', 'mapping-workspace')
        ->assertSee('Cross-walk summary');
});

test('the mapping accumulator groups source rows by label and code and counts applicable allocations', function () {
    $source = StagedSource::factory()->create();
    SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_label' => 'Hospital medicines', 'source_code' => 'MED-001', 'value' => 100]);
    SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_label' => 'Hospital medicines', 'source_code' => 'MED-001', 'value' => 50]);
    SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_label' => 'Hospital medicines', 'source_code' => 'MED-002', 'value' => 25]);
    SourceMappingRule::factory()->create(['data_source_id' => $source->data_source_id, 'source_code' => 'MED-001', 'split_ratio' => 0.5, 'status' => SourceMappingRuleStatus::Draft]);

    $snapshot = app(CrossWalkAccumulatorService::class)->snapshot($source);

    expect($snapshot['total'])->toBe(2)
        ->and($snapshot['configured'])->toBe(0)
        ->and($snapshot['items']->first()['row_count'])->toBe(2)
        ->and($snapshot['items']->first()['allocated'])->toBe(0.5)
        ->and($snapshot['items']->first()['state'])->toBe('partial')
        ->and($snapshot['items']->last()['state'])->toBe('remaining');
});

test('the mapping accumulator saves partial allocations and rejects over-allocation', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    SourceRow::factory()->create(['staged_source_id' => $source->id]);
    SourceMappingRule::factory()->create(['data_source_id' => $source->data_source_id, 'split_ratio' => 0.5, 'status' => SourceMappingRuleStatus::Draft]);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->set('view', 'create')
        ->set('stagedSourceId', $source->id)
        ->set('ichaDimensionKey', 'HC')
        ->set('ichaDimensionValue', 'HC.6.2')
        ->set('splitBasis', 'Allocation basis for the staged source line.')
        ->set('splitRatio', '0.75')
        ->call('saveAllocation')
        ->assertHasErrors(['splitRatio'])
        ->set('splitRatio', '0.5')
        ->call('saveAllocation')
        ->assertHasNoErrors()
        ->assertSee('Draft allocation saved.')
        ->assertSee('Dataset mapping configured');

    expect(SourceMappingRule::query()->where('source_label', 'Hospital medicines')->sum('split_ratio'))->toBe(1.0);
});

test('cross-walk submenu views resolve to distinct workspace states', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)->get('/workspace/sources/cross-walks/mapping-workspace')->assertSuccessful()->assertSee('Health Accounts Engine')->assertSee('ICHA cross-walks')->assertSee('Dataset mapping')->assertSee('Cross-walk summary')->assertDontSee('Unmatched row review queue')->assertDontSee('Canonical SHA cells');
    $this->actingAs($reviewer)->get('/workspace/sources/cross-walks/rules')->assertSuccessful()->assertSee('Cross-walk rules')->assertSee('role="tablist"', false)->assertSee('Draft')->assertSee('Approved')->assertSee('Retired')->assertDontSee('Unmatched row review queue')->assertDontSee('Canonical SHA cells');
    $this->actingAs($reviewer)->get('/workspace/sources/cross-walks/mapping-history')->assertSuccessful()->assertSee('Mapping history')->assertSee('Mapped')->assertSee('Unmapped')->assertSee('Canonical SHA cells')->assertDontSee('Unmatched row review queue');
    $this->actingAs($reviewer)->get('/workspace/sources/cross-walks/mapping-history?tab=unmapped')->assertSuccessful()->assertSee('Mapping history')->assertSee('Mapped')->assertSee('Unmapped')->assertSee('Unmatched row review queue')->assertDontSee('Canonical SHA cells');
});

test('cross-walk displays configured numeric precision and readable ICHA dimensions', function () {
    config(['health_financing.display.decimal_places' => 3]);

    $reviewer = crossWalkReviewer();
    SourceMappingRule::factory()->create([
        'status' => SourceMappingRuleStatus::Draft,
        'icha_dimensions' => ['HC' => 'HC.6.2'],
        'split_ratio' => 1,
    ]);
    CanonicalShaFact::factory()->create([
        'value' => 2500000,
        'split_ratio' => 0.25,
        'icha_dimensions' => ['HC' => 'HC.6.2'],
    ]);

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/rules')
        ->assertSuccessful()
        ->assertSee('HC.6.2')
        ->assertSee('Immunisation programmes')
        ->assertSee('Split ratio')
        ->assertSee('1.000')
        ->assertDontSee('{"HC":"HC.6.2"');

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/mapping-history')
        ->assertSuccessful()
        ->assertSee('2,500,000.00 ETB')
        ->assertSee('Split 0.250')
        ->assertSee('HC.6.2 · Immunisation programmes')
        ->assertDontSee('2500000.00000000');
});

test('cross-walk rules clearly show the source code mapping to ICHA targets', function () {
    $reviewer = crossWalkReviewer();
    $dataSource = DataSource::factory()->create([
        'code' => 'IFMIS',
        'name' => 'Integrated Financial Management Information System',
    ]);
    SourceMappingRule::factory()->create([
        'data_source_id' => $dataSource->id,
        'source_system' => 'IFMIS',
        'source_code' => 'MED-001',
        'source_label' => 'Hospital medicines',
        'status' => SourceMappingRuleStatus::Approved,
        'icha_dimensions' => ['HC' => 'HC.5.1', 'HP' => 'HP.1.1'],
    ]);

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/rules?status=APPROVED')
        ->assertSuccessful()
        ->assertSee('aria-label="Maps source code to ICHA target"', false)
        ->assertSeeInOrder([
            'Source',
            'System',
            'IFMIS',
            'Source code',
            'MED-001',
            'Hospital medicines',
            'Maps to',
            'ICHA target',
            'HC.5.1',
            'HP.1.1',
        ]);
});

test('cross-walk creation action appears only on the rules page', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/rules')
        ->assertSee('Add cross-walk rule')
        ->assertDontSee('Add source-data record');

    foreach (['mapping-workspace', 'mapping-history'] as $view) {
        $this->actingAs($reviewer)
            ->get('/workspace/sources/cross-walks/'.$view)
            ->assertDontSee('Add cross-walk rule')
            ->assertDontSee('Add source-data record');
    }
});

test('new cross-walk rule page keeps Rules highlighted', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/create')
        ->assertSuccessful()
        ->assertSee('Rules workspace')
        ->assertSee('href="'.route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules'], false).'" wire:navigate', false)
        ->assertSee('data-sidebar-link data-sidebar-active-paths', false)
        ->assertSee('aria-current="page"', false);
});

test('the accumulator derives source context from the selected staged dataset', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    SourceRow::factory()->create([
        'staged_source_id' => $source->id,
        'source_label' => 'Hospital medicines',
        'source_code' => 'MED-001',
    ]);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->call('create')
        ->set('stagedSourceId', $source->id)
        ->assertSee('IFMIS')
        ->assertSee('Hospital medicines')
        ->assertSee('MED-001')
        ->assertSet('currentItemIndex', 0);
});

test('mapping workspace selects a row and rule before confirming a mapping', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    authorizeCrossWalkReviewer($source, $reviewer);
    approvedDecisionFor($source);
    $rule = SourceMappingRule::factory()->create([
        'data_source_id' => $source->data_source_id,
        'created_by_user_id' => $reviewer->id,
        'source_label' => 'Hospital medicines',
        'status' => SourceMappingRuleStatus::Approved,
    ]);
    $row = SourceRow::factory()->create([
        'staged_source_id' => $source->id,
        'source_label' => 'Hospital medicines',
        'status' => SourceRowStatus::Unmapped,
    ]);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->call('mapSelectedRow')
        ->assertHasErrors('selectedRowId')
        ->call('selectRow', $row->id)
        ->assertSet('selectedRowId', $row->id)
        ->call('mapSelectedRow')
        ->assertHasErrors('selectedRuleId')
        ->call('selectRule', $rule->id)
        ->assertSet('selectedRuleId', $rule->id)
        ->call('mapSelectedRow')
        ->assertHasNoErrors()
        ->assertSet('selectedRowId', null)
        ->assertSet('selectedRuleId', null);

    expect($row->fresh()->status)->toBe(SourceRowStatus::Mapped);
});

test('the rules view filters rules by status through the tabs', function () {
    $reviewer = crossWalkReviewer();
    SourceMappingRule::factory()->create(['status' => SourceMappingRuleStatus::Draft, 'source_label' => 'Draft hospital medicines']);
    SourceMappingRule::factory()->create(['status' => SourceMappingRuleStatus::Approved, 'source_label' => 'Approved hospital medicines']);
    SourceMappingRule::factory()->create(['status' => SourceMappingRuleStatus::Retired, 'source_label' => 'Retired hospital medicines']);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->set('view', 'rules')
        ->assertSet('ruleStatusFilter', 'DRAFT')
        ->assertSee('Draft hospital medicines')
        ->assertDontSee('Approved hospital medicines')
        ->assertDontSee('Retired hospital medicines')
        ->set('ruleStatusFilter', 'APPROVED')
        ->assertSee('Approved hospital medicines')
        ->assertDontSee('Draft hospital medicines')
        ->set('ruleStatusFilter', 'RETIRED')
        ->assertSee('Retired hospital medicines')
        ->assertDontSee('Approved hospital medicines');
});

test('the rules view uses button actions for approval and retirement', function () {
    $reviewer = crossWalkReviewer();
    SourceMappingRule::factory()->create(['status' => SourceMappingRuleStatus::Draft]);
    $approved = SourceMappingRule::factory()->create(['status' => SourceMappingRuleStatus::Approved]);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->set('view', 'rules')
        ->assertSee('wire:click="approveRule(', false)
        ->assertDontSee('wire:click="retireRule(', false)
        ->set('ruleStatusFilter', 'APPROVED')
        ->assertSee('wire:click="retireRule('.$approved->id.')', false)
        ->assertDontSee('wire:click="approveRule(', false);
});

test('an empty mapping history explains the next step', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/mapping-history')
        ->assertSuccessful()
        ->assertSee('No canonical facts yet')
        ->assertSee('Open unmapped rows');
});

test('confirmed mappings surface their source lineage in cross-walk history', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create(['original_filename' => 'dhis2-2024.csv']);
    authorizeCrossWalkReviewer($source, $reviewer);
    approvedDecisionFor($source);
    $rule = SourceMappingRule::factory()->create([
        'data_source_id' => $source->data_source_id,
        'created_by_user_id' => $reviewer->id,
        'source_label' => 'Hospital medicines',
        'status' => SourceMappingRuleStatus::Approved,
    ]);
    $row = SourceRow::factory()->create([
        'staged_source_id' => $source->id,
        'source_label' => 'Hospital medicines',
        'status' => SourceRowStatus::Unmapped,
    ]);

    Livewire\Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->call('selectRow', $row->id)
        ->call('selectRule', $rule->id)
        ->call('mapSelectedRow')
        ->assertHasNoErrors();

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/mapping-history')
        ->assertSuccessful()
        ->assertSee('Hospital medicines')
        ->assertSee('dhis2-2024.csv')
        ->assertSee('Technical lineage')
        ->assertSee('Rule version cross-walk-v1');
});

test('the cross-walk submenu lists rules, mapping workspace, and mappings', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks')
        ->assertSuccessful()
        ->assertSee('aria-controls="sidebar-cross-walks-children"', false)
        ->assertSee('Cross-walk rules')
        ->assertSee('Dataset mapping')
        ->assertSee('Mapping history')
        ->assertDontSee('<p class="px-1 pb-1 pt-3 text-[10px] font-bold uppercase tracking-[0.14em] text-muted first:pt-0">', false)
        ->assertDontSee('Approved cross-walks')
        ->assertDontSee('Retired cross-walks');
});

test('the mappings view switches between mapped and unmapped rows', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    $row = SourceRow::factory()->create([
        'staged_source_id' => $source->id,
        'status' => SourceRowStatus::Unmapped,
        'source_label' => 'Unmapped hospital medicines',
    ]);

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/mapping-history')
        ->assertSuccessful()
        ->assertSee('Canonical SHA cells')
        ->assertDontSee('Unmapped hospital medicines')
        ->assertSee('Unmapped');

    $this->actingAs($reviewer)
        ->get('/workspace/sources/cross-walks/mapping-history?tab=unmapped')
        ->assertSuccessful()
        ->assertSee('Unmatched row review queue')
        ->assertSee('Unmapped hospital medicines')
        ->assertDontSee('Canonical SHA cells');
});

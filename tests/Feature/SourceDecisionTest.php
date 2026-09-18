<?php

use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceDecisionStatus;
use App\Models\AccountingRound;
use App\Models\ReportingPeriod;
use App\Models\RoleAssignment;
use App\Models\SourceDecision;
use App\Models\SourceDecisionCandidate;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\AccountingRoundService;
use App\Services\SourceDecisionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $creator = User::factory()->administrator()->create();
    $period = ReportingPeriod::query()->firstOrCreate(
        ['country_code' => config('health_financing.instance.country_code'), 'label' => '2024'],
        [
            'period_id' => (string) str()->uuid(),
            'period_type' => 'calendar_year',
            'starts_on' => '2024-01-01',
            'ends_on' => '2024-12-31',
            'is_active' => true,
        ],
    );
    $service = app(AccountingRoundService::class);
    $round = $service->create($creator, [
        'name' => 'Source decision test round',
        'purpose' => 'Exercise source-of-record decisions.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
    ], [$period->id]);
    $round = $service->activate($creator, $round);

    $this->withSession(['health_financing.accounting_round_id' => $round->id]);
});

function sourceDecisionCandidates(): array
{
    return StagedSource::factory()->count(2)->create()->each(
        fn (StagedSource $source) => SourceRow::factory()->for($source)->create()
    )->pluck('id')->all();
}

function sourceDecisionAttributes(array $candidateIds): array
{
    return [
        'accounting_round_id' => AccountingRound::query()->where('status', 'OPEN')->firstOrFail()->id,
        'scope_source_row_id' => SourceRow::query()->where('staged_source_id', $candidateIds[0])->value('id'),
        'staged_source_ids' => $candidateIds,
        'assessments' => collect($candidateIds)->mapWithKeys(fn (int $candidateId, int $index): array => [
            $candidateId => ['authority' => $index === 0 ? 'high' : 'medium', 'authorization' => $index === 0 ? 'high' : 'medium', 'fit' => $index === 0 ? 'high' : 'medium', 'method' => $index === 0 ? 'high' : 'medium', 'completeness' => $index === 0 ? 'high' : 'medium', 'type' => $index === 0 ? 'high' : 'medium', 'uncertainty' => $index === 0 ? 'low' : 'medium', 'timeliness' => $index === 0 ? 'high' : 'medium', 'reproducibility' => $index === 0 ? 'high' : 'medium', 'notes' => $index === 0 ? 'Primary candidate.' : 'Corroborating candidate.'],
        ])->all(),
        'discrepancy_type' => 'SOURCE',
        'decision_notes' => 'Compare candidates without blending values.',
        'limitations' => 'Coverage is national only.',
        'dissent' => null,
    ];
}

test('a reviewer can create a source decision with separately assessed candidates', function () {
    $reviewer = User::factory()->administrator()->create();
    $candidateIds = sourceDecisionCandidates();

    $decision = app(SourceDecisionService::class)->create($reviewer, sourceDecisionAttributes($candidateIds));

    expect($decision->status)->toBe(SourceDecisionStatus::Draft)
        ->and($decision->concept)->toBe('total_health_expenditure')
        ->and($decision->period)->toBe('2024')
        ->and($decision->geography)->toBe('national')
        ->and($decision->candidates)->toHaveCount(2)
        ->and($decision->candidates->first()->assessment['authority'])->not->toBeNull()
        ->and($decision->candidates->first()->value_snapshot['rows'])->toHaveCount(1)
        ->and($decision->candidates->first()->value_snapshot['rows'][0]['value'])->toBe('10000000.00000000')
        ->and($decision->discrepancy_type->value)->toBe('SOURCE');
});

test('a draft source decision can be reopened to complete candidate assessments', function () {
    $reviewer = User::factory()->administrator()->create();
    $candidateIds = sourceDecisionCandidates();
    $attributes = sourceDecisionAttributes($candidateIds);
    $attributes['assessments'] = [];
    $decision = app(SourceDecisionService::class)->create($reviewer, $attributes);
    $assessments = collect($candidateIds)->mapWithKeys(fn (int $candidateId): array => [$candidateId => collect(['authority', 'authorization', 'fit', 'method', 'completeness', 'type', 'uncertainty', 'timeliness', 'reproducibility'])->mapWithKeys(fn (string $criterion): array => [$criterion => 'medium'])->all()])->all();

    Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.sources.decisions.index')
        ->call('editDraft', $decision->id)
        ->assertSet('view', 'edit')
        ->set('assessments', $assessments)
        ->call('updateDecision')
        ->assertSet('view', 'index')
        ->assertSet('message', 'Source-of-record decision draft updated.')
        ->assertDontSee('Complete assessment');

    expect($decision->fresh()->candidates->every(fn (SourceDecisionCandidate $candidate): bool => $candidate->assessment['authority'] === 'medium'))->toBeTrue();

    expect(fn () => app(SourceDecisionService::class)->submitForReview($decision->fresh(), $reviewer))->not->toThrow(ValidationException::class);
});

test('source decision scopes and compatible candidates derive from immutable source rows', function () {
    $matchingSources = sourceDecisionCandidates();
    $otherSource = StagedSource::factory()->create();
    SourceRow::factory()->for($otherSource)->create(['concept' => 'population', 'value' => 5000000, 'unit' => 'people']);
    $service = app(SourceDecisionService::class);
    $scopeRow = SourceRow::query()->where('staged_source_id', $matchingSources[0])->firstOrFail();

    $scope = $service->availableScopes()->firstWhere('id', $scopeRow->id);
    $candidateIds = $service->candidateSourcesForScope($scopeRow->id)->pluck('id')->all();

    expect($scope)->toMatchArray([
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'unit' => 'ETB',
        'candidate_count' => 2,
    ])->and($candidateIds)->toEqualCanonicalizing($matchingSources)
        ->and($candidateIds)->not->toContain($otherSource->id);
});

test('source decisions reject incompatible candidates and manually supplied source values', function () {
    $reviewer = User::factory()->administrator()->create();
    $candidateIds = sourceDecisionCandidates();
    $otherSource = StagedSource::factory()->create();
    SourceRow::factory()->for($otherSource)->create(['period' => '2023']);
    $service = app(SourceDecisionService::class);

    expect(fn () => $service->create($reviewer, sourceDecisionAttributes([$candidateIds[0], $otherSource->id])))
        ->toThrow(ValidationException::class);

    $attributes = sourceDecisionAttributes($candidateIds);
    $attributes['assessments'][$candidateIds[0]]['value'] = 999;

    expect(fn () => $service->create($reviewer, $attributes))
        ->toThrow(ValidationException::class);
});

test('candidate snapshots retain multiple upstream values without aggregating them', function () {
    $reviewer = User::factory()->administrator()->create();
    $source = StagedSource::factory()->create();
    $scopeRow = SourceRow::factory()->for($source)->create(['source_label' => 'Hospitals', 'value' => 600]);
    SourceRow::factory()->for($source)->create(['source_label' => 'Clinics', 'value' => 400]);
    $attributes = sourceDecisionAttributes([$source->id]);
    $attributes['scope_source_row_id'] = $scopeRow->id;

    $decision = app(SourceDecisionService::class)->create($reviewer, $attributes);
    $snapshot = $decision->candidates->first()->value_snapshot;

    expect($snapshot['value'])->toBeNull()
        ->and($snapshot['unit'])->toBeNull()
        ->and($snapshot['rows'])->toHaveCount(2)
        ->and(collect($snapshot['rows'])->pluck('value')->all())->toEqualCanonicalizing(['600.00000000', '400.00000000']);
});

test('the source decision workspace is Ethiopia scoped and index first', function () {
    $user = User::factory()->administrator()->create();

    $this->actingAs($user)
        ->get('/workspace/sources/decisions')
        ->assertSuccessful()
        ->assertSee('Source-of-record decisions')
        ->assertDontSee('D R A F T');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/sources/decisions')
        ->assertForbidden();
});

test('source navigation groups the catalogue authorization and decision workspaces', function () {
    $user = User::factory()->administrator()->create();

    $this->actingAs($user)
        ->get('/workspace/sources/decisions')
        ->assertSuccessful()
        ->assertSee('Source datasets')
        ->assertSee('Source authorization grants')
        ->assertSee('Source-of-record decisions')
        ->assertSee(route('workspace.sources.index'))
        ->assertSee(route('administration.authorization-grants'))
        ->assertSee(route('workspace.sources.decisions'));
});

test('a source decision uses approval work and retains selected and corroborating evidence', function () {
    $reviewer = User::factory()->administrator()->create();
    $approver = User::factory()->create();
    $candidateIds = sourceDecisionCandidates();
    $decisionService = app(SourceDecisionService::class);
    $decision = $decisionService->create($reviewer, sourceDecisionAttributes($candidateIds));
    $decisionService->submitForReview($decision, $reviewer);
    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'role' => 'approver',
        'actions' => ['approve:source'],
        'effective_from' => now()->subMinute(),
        'effective_until' => now()->addDay(),
    ]);
    $approver->assignRole('approver');

    $final = $decisionService->decide($decision, $approver, [
        'outcome' => 'approved',
        'selected_staged_source_id' => $candidateIds[0],
        'corroborating_staged_source_ids' => [$candidateIds[1]],
    ]);

    expect($final->status)->toBe(SourceDecisionStatus::Approved)
        ->and($final->selected_staged_source_id)->toBe($candidateIds[0])
        ->and(SourceDecisionCandidate::query()->where('classification', SourceDecisionCandidateClassification::Selected)->value('staged_source_id'))->toBe($candidateIds[0])
        ->and(SourceDecisionCandidate::query()->where('classification', SourceDecisionCandidateClassification::Corroborating)->value('staged_source_id'))->toBe($candidateIds[1])
        ->and(fn () => $final->update(['limitations' => 'Changed']))->toThrow(LogicException::class)
        ->and(fn () => $final->candidates()->firstOrFail()->update(['assessment_notes' => 'Changed']))->toThrow(LogicException::class);
});

test('self approval is blocked and unresolved scope can be blocked without selecting a source', function () {
    $reviewer = User::factory()->administrator()->create();
    $candidateIds = sourceDecisionCandidates();
    $service = app(SourceDecisionService::class);
    $decision = $service->create($reviewer, sourceDecisionAttributes($candidateIds));
    $service->submitForReview($decision, $reviewer);

    expect(fn () => $service->decide($decision, $reviewer, ['outcome' => 'blocked', 'blocked_reason' => 'No candidate is defensible for this scope.']))
        ->toThrow(AuthorizationException::class);

    $approver = User::factory()->create();
    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'role' => 'approver',
        'actions' => ['approve:source'],
        'effective_from' => now()->subMinute(),
        'effective_until' => now()->addDay(),
    ]);
    $approver->assignRole('approver');
    $blocked = $service->decide($decision, $approver, ['outcome' => 'blocked', 'blocked_reason' => 'No candidate is defensible for this scope.']);

    expect($blocked->status)->toBe(SourceDecisionStatus::Blocked)
        ->and($blocked->selected_staged_source_id)->toBeNull()
        ->and($blocked->blocked_reason)->toContain('No candidate');
});

test('the approval panel labels the source of record and excludes it from corroborating evidence', function () {
    $reviewer = User::factory()->administrator()->create();
    $approver = User::factory()->administrator()->create();
    $candidateIds = sourceDecisionCandidates();
    $decisionService = app(SourceDecisionService::class);
    $decision = $decisionService->create($reviewer, sourceDecisionAttributes($candidateIds));
    $decisionService->submitForReview($decision, $reviewer);

    Livewire::actingAs($approver)
        ->test('pages::data-ingestion.sources.decisions.index')
        ->assertSee('Source of record')
        ->assertSee('Corroborating evidence')
        ->assertSee('Approve source of record')
        ->assertSee('Block affected scope')
        ->set('selectedSourceId', $candidateIds[0])
        ->assertSet('selectedSourceId', $candidateIds[0])
        ->set('corroboratingIds', [$candidateIds[1]])
        ->set('selectedSourceId', $candidateIds[1])
        ->assertSet('corroboratingIds', [])
        ->assertHasNoErrors();
});

test('decision register renders candidate currency at configured display precision', function () {
    $reviewer = User::factory()->administrator()->create();
    $candidateIds = sourceDecisionCandidates();
    $decision = app(SourceDecisionService::class)->create($reviewer, sourceDecisionAttributes($candidateIds));
    $decision->candidates()->first()->update(['value_snapshot' => ['value' => 2500000, 'unit' => 'ETB', 'rows' => [['source_label' => 'Hospital medicines', 'source_code' => 'MED-001', 'value' => 2500000, 'unit' => 'ETB']]]]);

    $this->actingAs($reviewer)
        ->get('/workspace/sources/decisions')
        ->assertSuccessful()
        ->assertSee('2,500,000.00 ETB')
        ->assertDontSee('2500000.00000000');
});

test('source decision queue filters and paginates through URL state', function () {
    $reviewer = User::factory()->administrator()->create();
    SourceDecision::factory()->count(16)->create([
        'accounting_round_id' => AccountingRound::query()->where('name', 'Source decision test round')->firstOrFail()->id,
        'status' => SourceDecisionStatus::Draft,
        'concept' => 'queue-filter',
    ]);

    Livewire::withQueryParams(['q' => 'queue-filter', 'status' => 'DRAFT'])
        ->actingAs($reviewer)
        ->test('pages::data-ingestion.sources.decisions.index')
        ->assertSet('search', 'queue-filter')
        ->assertSet('statusFilter', 'DRAFT')
        ->assertSee('Page 1 of 2');
});

test('decision actions reject records from another active round', function () {
    $reviewer = User::factory()->administrator()->create();
    $otherRound = testActiveAccountingRound($reviewer, 'Other source decision round');
    $decision = SourceDecision::factory()->create(['accounting_round_id' => $otherRound->id, 'status' => SourceDecisionStatus::Draft]);

    expect(fn () => Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.sources.decisions.index')
        ->call('editDraft', $decision->id))
        ->toThrow(ModelNotFoundException::class);
});

<?php

use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceDecisionStatus;
use App\Livewire\SourceDecisionReview;
use App\Models\RoleAssignment;
use App\Models\SourceDecisionCandidate;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\SourceDecisionService;
use Illuminate\Auth\Access\AuthorizationException;

function sourceDecisionCandidates(): array
{
    return StagedSource::factory()->count(2)->create()->pluck('id')->all();
}

function sourceDecisionAttributes(array $candidateIds): array
{
    return [
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'grain' => 'national_total',
        'staged_source_ids' => $candidateIds,
        'assessments' => [
            $candidateIds[0] => ['authority' => 'high', 'authorization' => 'high', 'fit' => 'high', 'method' => 'high', 'completeness' => 'high', 'type' => 'high', 'uncertainty' => 'low', 'timeliness' => 'high', 'reproducibility' => 'high', 'notes' => 'Primary candidate.'],
            $candidateIds[1] => ['authority' => 'medium', 'authorization' => 'medium', 'fit' => 'medium', 'method' => 'medium', 'completeness' => 'medium', 'type' => 'medium', 'uncertainty' => 'medium', 'timeliness' => 'medium', 'reproducibility' => 'medium', 'notes' => 'Corroborating candidate.'],
        ],
        'discrepancy_type' => 'SOURCE',
        'decision_notes' => 'Compare candidates without blending values.',
        'limitations' => 'Coverage is national only.',
        'dissent' => null,
    ];
}

test('a reviewer can create a source decision with separately assessed candidates', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();
    $candidateIds = sourceDecisionCandidates();

    $decision = app(SourceDecisionService::class)->create($reviewer, sourceDecisionAttributes($candidateIds));

    expect($decision->status)->toBe(SourceDecisionStatus::Draft)
        ->and($decision->candidates)->toHaveCount(2)
        ->and($decision->candidates->first()->assessment['authority'])->not->toBeNull()
        ->and($decision->discrepancy_type->value)->toBe('SOURCE');
});

test('the source decision workspace is Ethiopia scoped and index first', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)
        ->get('/sources/decisions')
        ->assertSuccessful()
        ->assertSeeLivewire(SourceDecisionReview::class);

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/sources/decisions')
        ->assertForbidden();
});

test('source navigation groups the catalogue authorization and decision workspaces', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)
        ->get('/sources/decisions')
        ->assertSuccessful()
        ->assertSee('Source catalogue')
        ->assertSee('Authorization grants')
        ->assertSee('Source decisions')
        ->assertSee(route('sources.index'))
        ->assertSee(route('sources.authorization'))
        ->assertSee(route('sources.decisions'));
});

test('a source decision uses approval work and retains selected and corroborating evidence', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();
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
    $reviewer = User::factory()->instanceAdministrator()->create();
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

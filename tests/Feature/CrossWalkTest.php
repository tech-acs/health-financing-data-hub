<?php

use App\Enums\CanonicalShaFactType;
use App\Enums\SourceMappingRuleStatus;
use App\Enums\SourceRowStatus;
use App\Livewire\CrossWalkReview;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\CrossWalkService;
use Illuminate\Auth\Access\AuthorizationException;

function crossWalkReviewer(): User
{
    return User::factory()->instanceAdministrator()->create();
}

function approvedDecisionFor(StagedSource $source): SourceDecision
{
    return SourceDecision::factory()->create([
        'status' => 'APPROVED',
        'selected_staged_source_id' => $source->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'grain' => 'national_total',
    ]);
}

test('reviewers can create, approve, and retire versioned mapping rules', function () {
    $reviewer = crossWalkReviewer();
    $approver = crossWalkReviewer();
    $rule = app(CrossWalkService::class)->createRule($reviewer, [
        'source_system' => 'IFMIS',
        'source_label' => 'Hospital medicines',
        'icha_dimensions' => ['health_care_function' => 'medicines'],
        'split_ratio' => 1,
    ]);

    expect($rule->status)->toBe(SourceMappingRuleStatus::Draft);
    expect(fn () => app(CrossWalkService::class)->approveRule($rule, $reviewer))->toThrow(AuthorizationException::class);
    app(CrossWalkService::class)->approveRule($rule, $approver);
    expect($rule->fresh()->status)->toBe(SourceMappingRuleStatus::Approved);
    app(CrossWalkService::class)->retireRule($rule->fresh(), $approver);

    expect($rule->fresh()->status)->toBe(SourceMappingRuleStatus::Retired);
});

test('approved decisions and mapping rules produce immutable observed canonical facts', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    approvedDecisionFor($source);
    $rule = SourceMappingRule::factory()->create(['created_by_user_id' => $reviewer->id]);
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_label' => 'Hospital medicines']);

    $fact = app(CrossWalkService::class)->mapRow($row, $rule, $reviewer);

    expect($fact->fact_type)->toBe(CanonicalShaFactType::Observed)
        ->and($fact->value)->toBe('10000000.00000000')
        ->and($fact->lineage['mapping_rule_version'])->toBe($rule->version)
        ->and($row->fresh()->status)->toBe(SourceRowStatus::Mapped)
        ->and(fn () => $fact->update(['value' => 1]))->toThrow(LogicException::class);
});

test('split ratios produce apportioned facts with their basis', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    approvedDecisionFor($source);
    $rule = SourceMappingRule::factory()->create([
        'created_by_user_id' => $reviewer->id,
        'split_ratio' => 0.25,
        'split_basis' => 'Facility expenditure share',
    ]);
    $secondRule = SourceMappingRule::factory()->create([
        'created_by_user_id' => $reviewer->id,
        'icha_dimensions' => ['health_care_function' => 'outpatient'],
        'split_ratio' => 0.75,
        'split_basis' => 'Facility expenditure share',
    ]);
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id]);

    $fact = app(CrossWalkService::class)->mapRow($row, $rule, $reviewer);
    $secondFact = app(CrossWalkService::class)->mapRow($row->fresh(), $secondRule, $reviewer);

    expect($fact->fact_type)->toBe(CanonicalShaFactType::Apportioned)
        ->and($fact->value)->toBe('2500000.00000000')
        ->and($fact->split_basis)->toBe('Facility expenditure share')
        ->and($secondFact->value)->toBe('7500000.00000000')
        ->and($secondFact->lineage['split_ratio'])->toBe(0.75);
});

test('unmatched source rows remain in the review queue instead of disappearing', function () {
    $reviewer = crossWalkReviewer();
    $source = StagedSource::factory()->create();
    $rule = SourceMappingRule::factory()->create(['created_by_user_id' => $reviewer->id, 'source_label' => 'Different label']);
    $row = SourceRow::factory()->create(['staged_source_id' => $source->id, 'source_label' => 'Unknown source label']);

    $fact = app(CrossWalkService::class)->mapRow($row, $rule, $reviewer);

    expect($fact)->toBeNull()
        ->and($row->fresh()->status)->toBe(SourceRowStatus::Review)
        ->and($row->fresh()->unmatched_reason)->not->toBeNull();
});

test('cross-walk review is scoped to authorized Ethiopia reviewers', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)
        ->get('/sources/cross-walks')
        ->assertSuccessful()
        ->assertSeeLivewire(CrossWalkReview::class);

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/sources/cross-walks')
        ->assertForbidden();
});

test('cross-walk review defaults to the mapping workspace and opens forms explicitly', function () {
    $reviewer = crossWalkReviewer();

    Livewire\Livewire::actingAs($reviewer)
        ->test(CrossWalkReview::class)
        ->assertSet('view', 'mapping-workspace')
        ->assertSee('Mapping rules')
        ->assertDontSee('Mapping rule details')
        ->call('create')
        ->assertSet('view', 'create')
        ->assertSee('Mapping rule details')
        ->call('index')
        ->assertSet('view', 'mapping-workspace')
        ->assertSee('Canonical SHA facts');
});

test('cross-walk submenu views resolve to distinct workspace states', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)->get('/sources/cross-walks/mapping-workspace')->assertSuccessful()->assertSee('Mapping workspace')->assertSee('Unmatched row review queue');
    $this->actingAs($reviewer)->get('/sources/cross-walks/review-queue')->assertSuccessful()->assertSee('Review queue')->assertSee('Unmatched row review queue')->assertDontSee('Canonical SHA facts');
    $this->actingAs($reviewer)->get('/sources/cross-walks/approved-mappings')->assertSuccessful()->assertSee('Approved mappings')->assertDontSee('Unmatched row review queue');
    $this->actingAs($reviewer)->get('/sources/cross-walks/retired-mappings')->assertSuccessful()->assertSee('Retired mappings')->assertDontSee('Canonical SHA facts');
    $this->actingAs($reviewer)->get('/sources/cross-walks/mapping-history')->assertSuccessful()->assertSee('Mapping history')->assertSee('Canonical SHA facts')->assertDontSee('Unmatched row review queue');
});

test('cross-walk creation actions appear only on the mapping workspace', function () {
    $reviewer = crossWalkReviewer();

    $this->actingAs($reviewer)
        ->get('/sources/cross-walks/mapping-workspace')
        ->assertSee('New mapping rule')
        ->assertSee('Add source row');

    foreach (['review-queue', 'approved-mappings', 'retired-mappings', 'mapping-history'] as $view) {
        $this->actingAs($reviewer)
            ->get('/sources/cross-walks/'.$view)
            ->assertDontSee('New mapping rule')
            ->assertDontSee('Add source row');
    }
});

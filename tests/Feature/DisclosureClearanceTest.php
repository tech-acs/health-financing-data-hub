<?php

use App\Enums\DisclosureClearanceDecision;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\User;
use App\Services\DisclosureClearanceService;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function restrictedIndicator(): DerivedIndicator
{
    return DerivedIndicator::factory()->create(['is_restricted' => true]);
}

function clearanceAttributes(DerivedIndicator $indicator, string $audience = 'private'): array
{
    return ['artifact_type' => 'derived_indicator', 'artifact_id' => $indicator->id, 'output_type' => 'derived_indicator', 'output_id' => $indicator->id, 'audience' => $audience, 'assessment' => ['re_identification' => 'LOW', 'small_cell' => 'LOW', 'geography' => 'LOW', 'uniqueness' => 'LOW', 'sensitive_group' => 'LOW', 'differencing' => 'LOW', 'package_combination' => 'LOW', 'audience' => 'LOW', 'source_terms' => 'LOW'], 'source_terms' => ['publication_allowed' => true], 'manifest_linkage' => ['version' => $indicator->result_version]];
}

test('a disclosure reviewer can clear a restricted derived output', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();
    $indicator = restrictedIndicator();
    $service = app(DisclosureClearanceService::class);
    $clearance = $service->create($reviewer, clearanceAttributes($indicator));
    $decided = $service->decide($clearance, $reviewer, DisclosureClearanceDecision::Cleared, null, null, '2027-01-01');

    expect($decided->decision)->toBe(DisclosureClearanceDecision::Cleared)
        ->and($decided->re_review_at)->not->toBeNull()
        ->and(fn () => $decided->update(['audience' => 'public']))->toThrow(LogicException::class);
});

test('source terms override risk and public clearance requires low risk', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();
    $indicator = restrictedIndicator();
    $service = app(DisclosureClearanceService::class);
    $blocked = $service->create($reviewer, [...clearanceAttributes($indicator), 'source_terms' => ['publication_allowed' => false]]);

    expect(fn () => $service->decide($blocked, $reviewer, DisclosureClearanceDecision::Cleared))->toThrow(ValidationException::class);

    $public = $service->create($reviewer, [...clearanceAttributes($indicator, 'public'), 'assessment' => [...clearanceAttributes($indicator, 'public')['assessment'], 'small_cell' => 'MEDIUM']]);
    expect(fn () => $service->decide($public, $reviewer, DisclosureClearanceDecision::Cleared))->toThrow(ValidationException::class);
});

test('suppression and generalization require a transformation and limitation', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();
    $indicator = restrictedIndicator();
    $service = app(DisclosureClearanceService::class);
    $clearance = $service->create($reviewer, clearanceAttributes($indicator));

    expect(fn () => $service->decide($clearance, $reviewer, DisclosureClearanceDecision::Suppressed))->toThrow(ValidationException::class);

    $decided = $service->decide($clearance, $reviewer, DisclosureClearanceDecision::Generalized, ['method' => 'National aggregation'], ['statement' => 'Geography generalized.']);
    expect($decided->decision)->toBe(DisclosureClearanceDecision::Generalized);
});

test('disclosure clearance workspace is Ethiopia scoped', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)->get('/workspace/governance/disclosure-clearances')
        ->assertSuccessful()
        ->assertSee('Restricted outputs awaiting review')
        ->assertSee('Disclosure clearances')
        ->assertDontSee('P E N D I N G');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/governance/disclosure-clearances')
        ->assertForbidden();
});

test('disclosure assessment is scoped to the selected output', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();
    $indicator = restrictedIndicator();
    $assessment = array_fill_keys([
        're_identification', 'small_cell', 'geography', 'uniqueness', 'sensitive_group',
        'differencing', 'package_combination', 'audience', 'source_terms',
    ], 'LOW');

    Livewire::actingAs($reviewer)
        ->test('pages::governance.disclosure-clearances.index')
        ->assertSet('selectedIndicatorId', null)
        ->call('selectIndicator', $indicator->id)
        ->assertSet('selectedIndicatorId', $indicator->id)
        ->assertSee($indicator->code)
        ->set('assessment', $assessment)
        ->set('sourceTermsAllowed', true)
        ->call('create')
        ->assertHasNoErrors()
        ->assertSet('selectedIndicatorId', null)
        ->assertSee('Disclosure clearance review created.');
});

test('disclosure clearance history filters and paginates through URL state', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();
    DisclosureClearance::factory()
        ->count(16)
        ->sequence(fn (Sequence $sequence): array => [
            'decision' => DisclosureClearanceDecision::Pending,
            'output_type' => 'derived_indicator',
            'output_id' => $sequence->index + 100,
        ])
        ->create();

    Livewire::withQueryParams(['q' => 'derived_indicator', 'decision' => 'PENDING'])
        ->actingAs($reviewer)
        ->test('pages::governance.disclosure-clearances.index')
        ->assertSet('search', 'derived_indicator')
        ->assertSet('decisionFilter', 'PENDING')
        ->assertSee('Page 1 of 2');
});

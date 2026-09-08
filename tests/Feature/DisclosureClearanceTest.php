<?php

use App\Enums\DisclosureClearanceDecision;
use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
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
    $reviewer = User::factory()->administrator()->create();
    $indicator = restrictedIndicator();
    $service = app(DisclosureClearanceService::class);
    $clearance = $service->create($reviewer, clearanceAttributes($indicator));
    $decided = $service->decide($clearance, $reviewer, DisclosureClearanceDecision::Cleared, null, null, '2027-01-01');

    expect($decided->decision)->toBe(DisclosureClearanceDecision::Cleared)
        ->and($decided->re_review_at)->not->toBeNull()
        ->and(fn () => $decided->update(['audience' => 'public']))->toThrow(LogicException::class);
});

test('source terms override risk and public clearance requires low risk', function () {
    $reviewer = User::factory()->administrator()->create();
    $indicator = restrictedIndicator();
    $service = app(DisclosureClearanceService::class);
    $blocked = $service->create($reviewer, [...clearanceAttributes($indicator), 'source_terms' => ['publication_allowed' => false]]);

    expect(fn () => $service->decide($blocked, $reviewer, DisclosureClearanceDecision::Cleared))->toThrow(ValidationException::class);

    $public = $service->create($reviewer, [...clearanceAttributes($indicator, 'public'), 'assessment' => [...clearanceAttributes($indicator, 'public')['assessment'], 'small_cell' => 'MEDIUM']]);
    expect(fn () => $service->decide($public, $reviewer, DisclosureClearanceDecision::Cleared))->toThrow(ValidationException::class);
});

test('suppression and generalization require a transformation and limitation', function () {
    $reviewer = User::factory()->administrator()->create();
    $indicator = restrictedIndicator();
    $service = app(DisclosureClearanceService::class);
    $clearance = $service->create($reviewer, clearanceAttributes($indicator));

    expect(fn () => $service->decide($clearance, $reviewer, DisclosureClearanceDecision::Suppressed))->toThrow(ValidationException::class);

    $decided = $service->decide($clearance, $reviewer, DisclosureClearanceDecision::Generalized, ['method' => 'National aggregation'], ['statement' => 'Geography generalized.']);
    expect($decided->decision)->toBe(DisclosureClearanceDecision::Generalized);
});

test('disclosure clearance workspace is Ethiopia scoped', function () {
    $user = User::factory()->administrator()->create();

    $this->actingAs($user)->get('/workspace/governance/disclosure-clearances')
        ->assertSuccessful()
        ->assertSee('Outputs awaiting review')
        ->assertSee('Disclosure clearances')
        ->assertDontSee('P E N D I N G');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/governance/disclosure-clearances')
        ->assertForbidden();
});

test('disclosure assessment is scoped to the selected output', function () {
    $reviewer = User::factory()->administrator()->create();
    $indicator = restrictedIndicator();
    $assessment = array_fill_keys([
        're_identification', 'small_cell', 'geography', 'uniqueness', 'sensitive_group',
        'differencing', 'package_combination', 'audience', 'source_terms',
    ], 'LOW');

    Livewire::actingAs($reviewer)
        ->test('pages::governance.disclosure-clearances.index')
        ->assertSet('selectedOutputId', null)
        ->call('selectOutput', 'derived_indicator', $indicator->id)
        ->assertSet('selectedOutputId', $indicator->id)
        ->assertSee($indicator->code)
        ->set('assessment', $assessment)
        ->set('sourceTermsAllowed', true)
        ->call('create')
        ->assertHasNoErrors()
        ->assertSet('selectedIndicatorId', null)
        ->assertSee('Disclosure clearance review created.');
});

test('disclosure review queue includes SHA accounts from current releases', function () {
    $reviewer = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved]);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null]);

    Livewire::actingAs($reviewer)
        ->test('pages::governance.disclosure-clearances.index')
        ->assertSee($account->account_id)
        ->assertSee('SHA account')
        ->assertSee($package->version);
});

test('a SHA account clearance must belong to an approved current release package', function () {
    $reviewer = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved]);
    $attributes = [...clearanceAttributes(restrictedIndicator(), 'public'), 'artifact_type' => 'sha_account', 'artifact_id' => $account->id, 'output_type' => 'sha_account', 'output_id' => $account->id, 'statistical_release_package_id' => $package->id, 'manifest_linkage' => ['output' => $account->account_id, 'version' => $account->version]];

    expect(fn () => app(DisclosureClearanceService::class)->create($reviewer, $attributes))->toThrow(ValidationException::class);

    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null]);

    $clearance = app(DisclosureClearanceService::class)->create($reviewer, $attributes);

    expect($clearance->output_type)->toBe('sha_account')
        ->and($clearance->output_id)->toBe($account->id)
        ->and($clearance->statistical_release_package_id)->toBe($package->id);
});

test('disclosure clearance history filters and paginates through URL state', function () {
    $reviewer = User::factory()->administrator()->create();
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

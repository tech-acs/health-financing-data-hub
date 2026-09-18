<?php

use App\Enums\SourceDecisionStatus;
use App\Models\AccountingRound;
use App\Models\SourceDecision;
use App\Models\User;

function accountingRoundContextRound(User $user, string $name, string $status = 'OPEN', ?string $countryCode = null): AccountingRound
{
    return AccountingRound::withoutGlobalScopes()->create([
        'round_id' => (string) str()->uuid(),
        'country_code' => $countryCode ?? config('health_financing.instance.country_code'),
        'name' => $name,
        'purpose' => 'Round context coverage.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'status' => $status,
        'created_by_user_id' => $user->id,
        'opened_at' => now(),
    ]);
}

test('an explicit accounting round persists across navigation', function () {
    $user = User::factory()->administrator()->create();
    $round = accountingRoundContextRound($user, 'FY 2024/25 round');

    $this->actingAs($user)
        ->get(route('dashboard', ['round' => $round->id]))
        ->assertSuccessful()
        ->assertSessionHas('health_financing.accounting_round_id', $round->id)
        ->assertSee('Working accounting round')
        ->assertSee('data-sidebar-context', false)
        ->assertSee('id="accounting-round-context"', false)
        ->assertSee($round->name)
        ->assertSee(route('dashboard', ['round' => $round->id]), false);

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee(route('dashboard', ['round' => $round->id]), false);
});

test('the remembered accounting round scopes a Livewire page after navigation', function () {
    $user = User::factory()->administrator()->create();
    $round = accountingRoundContextRound($user, 'Selected round');
    $otherRound = accountingRoundContextRound($user, 'Other round');
    SourceDecision::factory()->create([
        'accounting_round_id' => $round->id,
        'decision_id' => 'selected-decision',
        'status' => SourceDecisionStatus::Draft,
    ]);
    SourceDecision::factory()->create([
        'accounting_round_id' => $otherRound->id,
        'decision_id' => 'other-decision',
        'status' => SourceDecisionStatus::Draft,
    ]);

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get(route('workspace.sources.decisions'))
        ->assertSuccessful()
        ->assertSee('selected-decision')
        ->assertDontSee('other-decision');
});

test('an explicit accounting round query overrides the remembered round', function () {
    $user = User::factory()->administrator()->create();
    $rememberedRound = accountingRoundContextRound($user, 'Remembered round');
    $requestedRound = accountingRoundContextRound($user, 'Requested round');

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $rememberedRound->id])
        ->get(route('dashboard', ['round' => $requestedRound->id]))
        ->assertSuccessful()
        ->assertSessionHas('health_financing.accounting_round_id', $requestedRound->id)
        ->assertSee(route('dashboard', ['round' => $requestedRound->id]), false);
});

test('an empty accounting round query clears the remembered round', function () {
    $user = User::factory()->administrator()->create();
    $round = accountingRoundContextRound($user, 'Round to clear');

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get(route('dashboard', ['round' => '']))
        ->assertSuccessful()
        ->assertSessionMissing('health_financing.accounting_round_id')
        ->assertSee('Working accounting round')
        ->assertSee('No round selected');
});

test('invalid remembered accounting rounds are discarded', function () {
    $user = User::factory()->administrator()->create();
    $closedRound = accountingRoundContextRound($user, 'Closed round', 'CLOSED');
    $foreignRound = accountingRoundContextRound($user, 'Foreign round', 'OPEN', 'UGA');

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $closedRound->id])
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSessionMissing('health_financing.accounting_round_id');

    $this->actingAs($user)
        ->get(route('dashboard', ['round' => $foreignRound->id]))
        ->assertSuccessful()
        ->assertSessionMissing('health_financing.accounting_round_id');
});

test('statistical workflows require an active accounting round', function () {
    $user = User::factory()->administrator()->create();
    $draftRound = accountingRoundContextRound($user, 'Draft round', 'DRAFT');

    $this->actingAs($user)
        ->get(route('workspace.sources.decisions'))
        ->assertRedirectToRoute('workspace.sha.rounds')
        ->assertSessionHas('warning');

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $draftRound->id])
        ->get(route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-workspace']))
        ->assertRedirectToRoute('workspace.sha.rounds')
        ->assertSessionMissing('health_financing.accounting_round_id');

    $this->actingAs($user)
        ->get(route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history']))
        ->assertRedirectToRoute('workspace.sha.rounds');

    $this->actingAs($user)
        ->get(route('workspace.analytics.indicators.view', ['indicatorView' => 'derived-results']))
        ->assertRedirectToRoute('workspace.sha.rounds');
});

test('reusable cross walk rules remain available without an active round', function () {
    $user = User::factory()->administrator()->create();

    $this->actingAs($user)
        ->get(route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules']))
        ->assertSuccessful()
        ->assertSee('Cross-walk rules');
});

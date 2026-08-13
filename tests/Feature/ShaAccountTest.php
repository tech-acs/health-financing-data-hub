<?php

use App\Enums\ShaAccountStatus;
use App\Enums\ShaAdjustmentStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaReconciliationStatus;
use App\Enums\ShaValueType;
use App\Livewire\ShaAccountWorkspace;
use App\Models\CanonicalShaFact;
use App\Models\RoleAssignment;
use App\Models\SourceMappingRule;
use App\Models\User;
use App\Services\ShaAccountService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function shaAnalyst(): User
{
    return User::factory()->instanceAdministrator()->create();
}

function shaFactsForAccount(): void
{
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national', 'grain' => 'national_total',
        'value' => 10000000, 'icha_dimensions' => ['health_care_function' => 'HC.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['value_type' => 'REPORTED'],
    ]);
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national', 'grain' => 'national_total',
        'value' => 2500000, 'icha_dimensions' => ['health_care_provider' => 'HP.1', 'expenditure_type' => 'CAPITAL'],
        'lineage' => ['value_type' => 'ESTIMATED', 'coverage_status' => 'PARTIAL'],
    ]);
}

test('a SHA account assembles current and capital rows with typed coverage and lineage', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();

    $account = app(ShaAccountService::class)->assemble($analyst, [
        'period' => '2024', 'geography' => 'national', 'grain' => 'national_total', 'version' => 'sha-account-v1',
    ]);

    expect($account->status)->toBe(ShaAccountStatus::Draft)
        ->and($account->rows)->toHaveCount(2)
        ->and($account->rows->where('expenditure_type', 'CURRENT')->first()->value_type)->toBe(ShaValueType::Reported)
        ->and($account->rows->where('expenditure_type', 'CAPITAL')->first()->coverage_status)->toBe(ShaCoverageStatus::Partial)
        ->and($account->source_lineage)->not->toBeEmpty()
        ->and($account->reconciliationChecks->last()->status)->toBe(ShaReconciliationStatus::Pass);
});

test('reconciliation is read-only and exposes a quantified discrepancy', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();
    $account = app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'grain' => 'national_total', 'version' => 'sha-account-v1']);

    $check = app(ShaAccountService::class)->reconcile($account, 20000000);

    expect($check->status)->toBe(ShaReconciliationStatus::Fail)
        ->and((float) $check->difference)->toBe(-7500000.0)
        ->and($check->details['read_only'])->toBeTrue();
});

test('balancing adjustments require approval and retain method assumptions reliability and lineage', function () {
    $reviewer = shaAnalyst();
    $approver = shaAnalyst();
    shaFactsForAccount();
    $account = app(ShaAccountService::class)->assemble($reviewer, ['period' => '2024', 'geography' => 'national', 'grain' => 'national_total', 'version' => 'sha-account-v1']);
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'role' => 'approver', 'actions' => ['approve:review'], 'effective_from' => now()->subMinute(), 'effective_until' => now()->addDay()]);
    $approver->assignRole('approver');

    $adjustment = app(ShaAccountService::class)->addAdjustment($account, $reviewer, ['value' => 1000, 'method' => 'Pro-rata reconciliation gap', 'assumptions' => 'Distributed by reported shares.', 'reliability' => 'medium']);
    $approved = app(ShaAccountService::class)->approveAdjustment($adjustment, $approver);

    expect($approved->status)->toBe(ShaAdjustmentStatus::Approved)
        ->and($approved->reviewer_user_id)->toBe($reviewer->id)
        ->and($approved->approver_user_id)->toBe($approver->id)
        ->and($approved->lineage['account_id'])->toBe($account->account_id)
        ->and($account->fresh()->rows()->where('sha_balancing_adjustment_id', $approved->id)->exists())->toBeTrue();
});

test('SHA account workspace is accessible and index first', function () {
    $analyst = shaAnalyst();

    Livewire::actingAs($analyst)
        ->test(ShaAccountWorkspace::class)
        ->assertSet('view', 'sha-accounts')
        ->assertSee('SHA accounts')
        ->call('create')
        ->assertSet('view', 'create')
        ->assertSee('Assemble SHA account');
});

test('critical quality findings block review when lineage or reconciliation fails', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();
    $account = app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'grain' => 'national_total', 'version' => 'sha-account-v1']);

    expect(fn () => app(ShaAccountService::class)->submitForReview($account, $analyst))->toThrow(ValidationException::class)
        ->and($account->fresh()->qualityFindings()->where('severity', 'CRITICAL')->exists())->toBeTrue();
});

test('a fully lineage-backed account can be reviewed and approved by a separate approver', function () {
    $analyst = shaAnalyst();
    $approver = shaAnalyst();
    $rule = SourceMappingRule::factory()->create(['created_by_user_id' => $analyst->id]);
    CanonicalShaFact::factory()->create([
        'mapping_rule_id' => $rule->id, 'period' => '2024', 'geography' => 'national', 'grain' => 'national_total',
        'icha_dimensions' => ['health_care_function' => 'HC.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['source_row_id' => 1, 'staged_source_id' => 'stage-1', 'source_checksum' => 'checksum', 'mapping_rule_id' => $rule->id, 'source_decision_id' => 'decision-1', 'value_type' => 'REPORTED'],
    ]);
    $account = app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'grain' => 'national_total', 'version' => 'sha-account-v1']);
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'role' => 'approver', 'actions' => ['approve:review'], 'effective_from' => now()->subMinute(), 'effective_until' => now()->addDay()]);
    $approver->assignRole('approver');

    app(ShaAccountService::class)->submitForReview($account, $analyst);
    $approved = app(ShaAccountService::class)->approveAccount($account->fresh(), $approver);

    expect($approved->status)->toBe(ShaAccountStatus::Approved)
        ->and($approved->approver_user_id)->toBe($approver->id);
});

test('statistical account submenu views are distinct and contextual', function () {
    $analyst = shaAnalyst();

    $this->actingAs($analyst)->get('/workspace/statistical-accounts/sha-accounts')->assertSuccessful()->assertSee('SHA accounts')->assertSee('Assemble account');
    $this->actingAs($analyst)->get('/workspace/statistical-accounts/account-releases')->assertSuccessful()->assertSee('Account releases')->assertDontSee('Assemble account');
    $this->actingAs($analyst)->get('/workspace/statistical-accounts/reconciliation-checks')->assertSuccessful()->assertSee('Reconciliation checks')->assertDontSee('Assemble account');
    $this->actingAs($analyst)->get('/workspace/statistical-accounts/balancing-adjustments')->assertSuccessful()->assertSee('Balancing adjustments')->assertDontSee('Assemble account');
    $this->actingAs($analyst)->get('/workspace/statistical-accounts/methodological-notes')->assertSuccessful()->assertSee('Methodological notes')->assertDontSee('Assemble account');
});

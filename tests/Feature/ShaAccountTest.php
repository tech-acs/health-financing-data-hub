<?php

use App\Enums\ApprovalWorkStatus;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaAdjustmentStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaReconciliationStatus;
use App\Enums\ShaValueType;
use App\Models\ApprovalWork;
use App\Models\CanonicalShaFact;
use App\Models\RoleAssignment;
use App\Models\SourceMappingRule;
use App\Models\User;
use App\Services\ShaAccountService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function shaAnalyst(): User
{
    return User::factory()->administrator()->create();
}

function shaFactsForAccount(): void
{
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national',
        'value' => 10000000, 'icha_dimensions' => ['health_care_function' => 'HC.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['value_type' => 'REPORTED'],
    ]);
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national',
        'value' => 2500000, 'expenditure_type' => 'CAPITAL', 'icha_dimensions' => ['health_care_provider' => 'HP.1', 'expenditure_type' => 'CAPITAL'],
        'lineage' => ['value_type' => 'ESTIMATED', 'coverage_status' => 'PARTIAL'],
    ]);
}

test('a SHA account assembles current and capital rows with typed coverage and lineage', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();

    $account = app(ShaAccountService::class)->assemble($analyst, [
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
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
    $account = app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

    $check = app(ShaAccountService::class)->reconcile($account, 20000000);

    expect($check->status)->toBe(ShaReconciliationStatus::Fail)
        ->and((float) $check->difference)->toBe(-7500000.0)
        ->and($check->details['read_only'])->toBeTrue();
});

test('matrix reconciliation reports comparable core matrices and separate FS revenue treatment', function () {
    $analyst = shaAnalyst();
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national',
        'value' => 1000000, 'expenditure_type' => 'CURRENT',
        'icha_dimensions' => ['HC' => 'HC.1', 'HP' => 'HP.1', 'HF' => 'HF.1', 'FS' => 'FS.1'],
        'lineage' => ['value_type' => 'REPORTED'],
    ]);

    $account = app(ShaAccountService::class)->assemble($analyst, [
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
    ]);

    expect($account->reconciliationChecks->where('check_type', 'matrix_HC_HF')->first()->status)->toBe(ShaReconciliationStatus::Pass)
        ->and($account->reconciliationChecks->where('check_type', 'matrix_HC_HP')->first()->status)->toBe(ShaReconciliationStatus::Pass)
        ->and($account->reconciliationChecks->where('check_type', 'matrix_HP_HF')->first()->status)->toBe(ShaReconciliationStatus::Pass)
        ->and($account->reconciliationChecks->where('check_type', 'matrix_hf_fs_revenue')->first()->status)->toBe(ShaReconciliationStatus::NotApplicable);
});

test('balancing adjustments require approval and retain method assumptions reliability and lineage', function () {
    $reviewer = shaAnalyst();
    $approver = shaAnalyst();
    shaFactsForAccount();
    $account = app(ShaAccountService::class)->assemble($reviewer, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);
    app(ShaAccountService::class)->reconcile($account, 20000000);
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'role' => 'approver', 'actions' => ['approve:review'], 'effective_from' => now()->subMinute(), 'effective_until' => now()->addDay()]);
    $approver->assignRole('approver');

    $adjustment = app(ShaAccountService::class)->addAdjustment($account, $reviewer, ['value' => 1000, 'method' => 'Pro-rata reconciliation gap', 'assumptions' => 'Distributed by reported shares.', 'reliability' => 'medium']);
    $approved = app(ShaAccountService::class)->approveAdjustment($adjustment, $approver);

    expect($approved->status)->toBe(ShaAdjustmentStatus::Approved)
        ->and($approved->reviewer_user_id)->toBe($reviewer->id)
        ->and($approved->approver_user_id)->toBe($approver->id)
        ->and($approved->lineage['account_id'])->toBe($account->account_id)
        ->and($account->fresh()->rows()->where('sha_balancing_adjustment_id', $approved->id)->exists())->toBeTrue()
        ->and(ApprovalWork::query()->find($approved->approval_work_id)->status)->toBe(ApprovalWorkStatus::Approved);
});

test('pending balancing adjustments can be approved from the health accounts workspace', function () {
    $reviewer = shaAnalyst();
    $approver = shaAnalyst();
    shaFactsForAccount();
    $account = app(ShaAccountService::class)->assemble($reviewer, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);
    app(ShaAccountService::class)->reconcile($account, 20000000);
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'role' => 'approver', 'actions' => ['approve:review'], 'effective_from' => now()->subMinute(), 'effective_until' => now()->addDay()]);
    $approver->assignRole('approver');
    $adjustment = app(ShaAccountService::class)->addAdjustment($account, $reviewer, ['value' => 1000, 'method' => 'Pro-rata reconciliation gap', 'assumptions' => 'Distributed by reported shares.', 'reliability' => 'medium']);

    Livewire::withQueryParams(['view' => 'balancing-adjustments'])
        ->actingAs($approver)
        ->test('pages::health-accounts.accounts.index')
        ->assertSee('Approve')
        ->call('approveAdjustment', $adjustment->id)
        ->assertHasNoErrors()
        ->assertSee('Balancing adjustment approved and appended to the account rows.');

    expect($adjustment->fresh()->status)->toBe(ShaAdjustmentStatus::Approved);
});

test('balancing adjustment creation is available only for failed reconciliations', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();
    $account = app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

    Livewire::withQueryParams(['view' => 'balancing-adjustments'])
        ->actingAs($analyst)
        ->test('pages::health-accounts.accounts.index')
        ->assertDontSee('New adjustment');

    app(ShaAccountService::class)->reconcile($account, 20000000);

    Livewire::withQueryParams(['view' => 'balancing-adjustments'])
        ->actingAs($analyst)
        ->test('pages::health-accounts.accounts.index')
        ->assertSee('New adjustment')
        ->call('openAdjustmentForm')
        ->assertSee('Submit adjustment');
});

test('SHA account workspace is accessible and index first', function () {
    $analyst = shaAnalyst();

    Livewire::actingAs($analyst)
        ->test('pages::health-accounts.accounts.index')
        ->assertSet('view', 'sha-accounts')
        ->assertSee('SHA accounts')
        ->call('create')
        ->assertSet('view', 'create')
        ->assertSee('Assemble SHA account')
        ->assertSee('No approved canonical facts yet');
});

test('assemble form pre-populates scope and version from approved canonical facts', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();

    Livewire::actingAs($analyst)
        ->test('pages::health-accounts.accounts.index')
        ->call('create')
        ->assertSet('view', 'create')
        ->assertSet('period', '2024')
        ->assertSet('geography', 'national')
        ->assertSet('version', 'sha-account-v1')
        ->assertSee('Assemble draft account')
        ->assertSee('md:col-span-2 flex justify-end border-t border-border pt-5', false)
        ->call('assemble')
        ->assertSet('message', 'Draft SHA account assembled from approved canonical facts.')
        ->assertSet('view', 'index')
        ->call('create')
        ->assertSet('version', 'sha-account-v2');
});

test('critical quality findings block review when lineage or reconciliation fails', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();
    $account = app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

    expect(fn () => app(ShaAccountService::class)->submitForReview($account, $analyst))->toThrow(ValidationException::class)
        ->and($account->fresh()->qualityFindings()->where('severity', 'CRITICAL')->exists())->toBeTrue();
});

test('a fully lineage-backed account can be reviewed and approved by a separate approver', function () {
    $analyst = shaAnalyst();
    $approver = shaAnalyst();
    $rule = SourceMappingRule::factory()->create(['created_by_user_id' => $analyst->id]);
    CanonicalShaFact::factory()->create([
        'mapping_rule_id' => $rule->id, 'period' => '2024', 'geography' => 'national',
        'icha_dimensions' => ['health_care_function' => 'HC.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['source_row_id' => 1, 'staged_source_id' => 'stage-1', 'source_checksum' => 'checksum', 'mapping_rule_id' => $rule->id, 'source_decision_id' => 'decision-1', 'value_type' => 'REPORTED'],
    ]);
    $account = app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'role' => 'approver', 'actions' => ['approve:review'], 'effective_from' => now()->subMinute(), 'effective_until' => now()->addDay()]);
    $approver->assignRole('approver');

    app(ShaAccountService::class)->submitForReview($account, $analyst);
    $approved = app(ShaAccountService::class)->approveAccount($account->fresh(), $approver);

    expect($approved->status)->toBe(ShaAccountStatus::Approved)
        ->and($approved->approver_user_id)->toBe($approver->id);
});

test('statistical account submenu views are distinct and contextual', function () {
    $analyst = shaAnalyst();

    $this->actingAs($analyst)->get('/workspace/statistical-accounts/sha-accounts')->assertSuccessful()->assertSee('SHA accounts')->assertSee('Add account');
    $this->actingAs($analyst)->get('/workspace/statistical-accounts/account-releases')->assertSuccessful()->assertSee('Account releases')->assertDontSee('Add account');
    $this->actingAs($analyst)->get('/workspace/statistical-accounts/reconciliation-checks')->assertSuccessful()->assertSee('Reconciliation checks')->assertDontSee('Add account');
    $this->actingAs($analyst)->get('/workspace/statistical-accounts/balancing-adjustments')->assertSuccessful()->assertSee('Balancing adjustments')->assertDontSee('Add account');
    $this->actingAs($analyst)->get('/workspace/statistical-accounts/methodological-notes')->assertNotFound();
});

test('account register renders currency at configured display precision', function () {
    $analyst = shaAnalyst();
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national',
        'value' => 5000000, 'icha_dimensions' => ['HP' => 'HP.1.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['value_type' => 'REPORTED'],
    ]);

    app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

    $this->actingAs($analyst)
        ->get('/workspace/statistical-accounts/sha-accounts')
        ->assertSuccessful()
        ->assertSee('5,000,000.00')
        ->assertDontSee('5000000.00000000');
});

test('assemble maps short-code ICHA dimensions onto account rows', function () {
    $analyst = shaAnalyst();
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national',
        'value' => 5000000, 'icha_dimensions' => ['HP' => 'HP.1.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['value_type' => 'REPORTED'],
    ]);
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national',
        'value' => 2500000, 'icha_dimensions' => ['HC' => 'HC.5', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['value_type' => 'REPORTED'],
    ]);

    $account = app(ShaAccountService::class)->assemble($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

    $providerRow = $account->rows->firstWhere('hp', 'HP.1.1');
    $functionRow = $account->rows->firstWhere('hc', 'HC.5');
    expect($providerRow)->not->toBeNull()
        ->and($providerRow->hc)->toBeNull()
        ->and($functionRow)->not->toBeNull()
        ->and($functionRow->hp)->toBeNull()
        ->and((float) $providerRow->value)->toBe(5000000.0)
        ->and((float) $functionRow->value)->toBe(2500000.0);
});

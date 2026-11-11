<?php

use App\Enums\ApprovalWorkStatus;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaAdjustmentStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaReconciliationStatus;
use App\Enums\ShaValueType;
use App\Models\AccountingRound;
use App\Models\ApprovalWork;
use App\Models\CanonicalShaFact;
use App\Models\ExchangeDataset;
use App\Models\IchaClassification;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\ReportingPeriod;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\User;
use App\Services\AccountingRoundService;
use App\Services\Processing\DatasetDependencyService;
use App\Services\ShaAccountService;
use Database\Seeders\IchaCodeListSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

function shaAccountingRound(User $analyst, array $maximumLevelsByDimension = []): AccountingRound
{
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
    $classificationIds = IchaClassification::query()
        ->where('verification_status', 'VERIFIED')
        ->orderBy('sort_order')
        ->get()
        ->unique('dimension')
        ->pluck('id')
        ->all();
    $service = app(AccountingRoundService::class);
    $maximumLevels = IchaClassification::query()
        ->whereIn('dimension', array_keys($maximumLevelsByDimension))
        ->get()
        ->mapWithKeys(fn (IchaClassification $classification): array => [$classification->id => $maximumLevelsByDimension[$classification->dimension]])
        ->all();
    $round = $service->create($analyst, [
        'name' => 'SHA account test round',
        'purpose' => 'Exercise SHA account assembly.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
    ], [$period->id], $classificationIds, $maximumLevels);

    return $service->activate($analyst, $round);
}

function assembleShaAccount(User $analyst, array $attributes): ShaAccount
{
    $round = shaAccountingRound($analyst);
    $factIds = CanonicalShaFact::query()
        ->where('period', $attributes['period'])
        ->where('geography', $attributes['geography'])
        ->pluck('id')
        ->all();

    return app(ShaAccountService::class)->assemble($analyst, [
        ...$attributes,
        'accounting_round_id' => $round->id,
        'canonical_sha_fact_ids' => $attributes['canonical_sha_fact_ids'] ?? $factIds,
    ]);
}

function shaExchangeRun(User $actor): ProcessingRun
{
    $workflow = ProcessingWorkflow::create(['country_code' => $actor->country_code, 'name' => 'Prepared spending', 'version' => 1,
        'created_by_user_id' => $actor->id, 'inputs' => [], 'steps' => [], 'outputs' => [], 'exchange' => []]);

    return ProcessingRun::create(['country_code' => $actor->country_code, 'processing_workflow_id' => $workflow->id,
        'executed_by_user_id' => $actor->id, 'status' => 'SUCCEEDED', 'configuration' => [], 'inputs' => [],
        'parameters' => [], 'processor_versions' => [], 'results' => [], 'findings' => []]);
}

test('Health Accounts binds an exact compatible Exchange version without changing competing evidence', function () {
    $this->seed(IchaCodeListSeeder::class);
    $analyst = shaAnalyst();
    $round = shaAccountingRound($analyst);
    $run = shaExchangeRun($analyst);
    $service = app(ShaAccountService::class);
    $fields = $service->exchangeRequirements();
    $dataset = ExchangeDataset::create([
        'country_code' => $analyst->country_code, 'processing_run_id' => $run->id, 'output_name' => 'nha',
        'metadata' => ['dataset_key' => 'nha', 'name' => 'Prepared health spending', 'fields' => array_map(fn (array $field): array => $field['name'] === 'value' ? [...$field, 'currency' => 'ETB'] : $field, $fields), 'quality' => ['status' => 'PASSED'], 'access_conditions' => [], 'provenance' => ['workflow' => 'prepared-spending']],
        'records' => [
            ['data' => ['period' => '2024', 'geography' => 'national', 'expenditure_type' => 'CURRENT', 'value' => '125.00', 'HC' => 'HC.1', 'HC_version' => 'SHA-2011', 'value_type' => 'ESTIMATED'], 'lineage' => ['source' => 'budget']],
            ['data' => ['period' => '2025', 'geography' => 'national', 'expenditure_type' => 'CURRENT', 'value' => '140.00', 'HC' => 'HC.1', 'HC_version' => 'SHA-2011'], 'lineage' => ['source' => 'updated-budget']],
        ],
    ]);
    $other = ExchangeDataset::create([
        'country_code' => $analyst->country_code, 'processing_run_id' => $run->id, 'output_name' => 'budget',
        'metadata' => ['dataset_key' => 'budget', 'fields' => [['name' => 'budget_code', 'type' => 'string', 'meaning' => 'budget code']], 'quality' => ['status' => 'PASSED'], 'access_conditions' => []],
        'records' => [['data' => ['budget_code' => 'A1']]],
    ]);
    expect($service->compatibleExchangeInputs($analyst)->modelKeys())->toBe([$dataset->id]);
    $allocated = $service->assembleFromExchange($analyst, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'allocated-v1',
        'source_selection_reason' => 'Prepared evidence is authoritative for this account.',
        'allocations' => [['row' => 1, 'reason' => 'Split by reviewed expenditure proportions.', 'splits' => [
            ['code' => 'HC.1', 'ratio' => '0.4'], ['code' => 'HC.2', 'ratio' => '0.6'],
        ]]],
    ]);
    expect($allocated->rows)->toHaveCount(2)
        ->and($allocated->rows->pluck('value')->all())->toBe(['50.00000000', '75.00000000'])
        ->and($allocated->rows->first()->lineage['allocation']['reason'])->toBe('Split by reviewed expenditure proportions.');
    expect(fn () => $service->assembleFromExchange($analyst, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'invalid-allocation',
        'source_selection_reason' => 'Prepared evidence is authoritative for this account.',
        'allocations' => [['row' => 1, 'reason' => 'Split by reviewed expenditure proportions.', 'splits' => [
            ['code' => 'HC.1', 'ratio' => '0.4'], ['code' => 'HC.2', 'ratio' => '0.4'],
        ]]],
    ]))->toThrow(ValidationException::class);
    $tiny = ExchangeDataset::create([
        'country_code' => $analyst->country_code, 'processing_run_id' => $run->id, 'output_name' => 'tiny',
        'metadata' => $dataset->metadata,
        'records' => [['data' => ['period' => '2024', 'geography' => 'national', 'expenditure_type' => 'CURRENT', 'value' => '0.00000001', 'HC' => 'HC.1', 'HC_version' => 'SHA-2011']]],
    ]);
    $tinyAccount = $service->assembleFromExchange($analyst, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $tiny->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'tiny-allocation',
        'source_selection_reason' => 'Prepared evidence is authoritative for this account.',
        'allocations' => [['row' => 1, 'reason' => 'Split by reviewed expenditure proportions.', 'splits' => [
            ['code' => 'HC.1', 'ratio' => '0.4'], ['code' => 'HC.2', 'ratio' => '0.4'], ['code' => 'HC.3', 'ratio' => '0.2'],
        ]]],
    ]);
    expect($tinyAccount->rows->pluck('value')->all())->toBe(['0.00000000', '0.00000001', '0.00000000'])
        ->and($tinyAccount->rows->first()->coverage_status)->toBe(ShaCoverageStatus::Zero);
    $modeled = ExchangeDataset::create([
        'country_code' => $analyst->country_code, 'processing_run_id' => $run->id, 'output_name' => 'projection',
        'metadata' => [...$dataset->metadata, 'data_type' => 'MODELED'], 'records' => $dataset->records,
    ]);
    expect($service->compatibleExchangeInputs($analyst)->modelKeys())->toBe([$tiny->id, $dataset->id]);
    expect(fn () => $service->assembleFromExchange($analyst, ['accounting_round_id' => $round->id, 'exchange_dataset_id' => $modeled->id, 'period' => '2024', 'geography' => 'national', 'version' => 'modeled']))->toThrow(ValidationException::class);
    $regional = ExchangeDataset::create([
        'country_code' => $analyst->country_code, 'processing_run_id' => $run->id, 'output_name' => 'regional',
        'metadata' => $dataset->metadata,
        'records' => [['data' => ['period' => '2024', 'geography' => 'region-1', 'expenditure_type' => 'CURRENT', 'value' => '5.00', 'HC' => 'HC.1', 'HC_version' => 'SHA-2011']]],
    ]);
    $this->withSession(['health_financing.accounting_round_id' => $round->id]);
    Livewire::actingAs($analyst)->test('pages::health-accounts.accounts.index')
        ->call('create')->assertSee('Prepared health spending')->assertSet('geography', 'region-1')
        ->set('exchangeDatasetId', (string) $dataset->id)
        ->assertSet('geography', 'national')
        ->set('sourceSelectionReason', 'Prepared evidence is authoritative for this account.')
        ->set('allocationRow', '1')
        ->set('allocationReason', 'Allocate according to the reviewed proportions.')
        ->set('allocationFirstCode', 'HC.1')->set('allocationFirstRatio', '0.4')
        ->set('allocationSecondCode', 'HC.2')->set('allocationSecondRatio', '0.6')
        ->call('assemble')->assertHasNoErrors()
        ->assertSet('message', 'Draft SHA account assembled for review.');
    $account = $service->assembleFromExchange($analyst, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-exchange-v1',
        'source_selection_reason' => 'Prepared evidence is authoritative for this account.',
    ]);
    expect($account->rows)->toHaveCount(1)
        ->and($account->rows->first()->coordinate('HC'))->toBe('HC.1')
        ->and($account->rows->first()->value_type)->toBe(ShaValueType::Estimated)
        ->and($account->source_lineage[0]['exchange_version_id'])->toBe($dataset->id)
        ->and($account->source_lineage[0]['selection_reason'])->toBe('Prepared evidence is authoritative for this account.')
        ->and($account->rows->first()->lineage['upstream'])->toBe(['source' => 'budget'])
        ->and(app(DatasetDependencyService::class)->dependents($analyst->country_code, 'exchange', $dataset->id))->toContain(['kind' => 'sha_account', 'id' => $account->id]);
    $service->submitForReview($account, $analyst);
    expect($account->fresh()->status)->toBe(ShaAccountStatus::Review)
        ->and($other->fresh()->records)->toBe([['data' => ['budget_code' => 'A1']]])
        ->and(ExchangeDataset::count())->toBe(5);
});

test('Health Accounts rejects incompatible and foreign Exchange inputs without affecting admission', function () {
    $this->seed(IchaCodeListSeeder::class);
    $analyst = shaAnalyst();
    $round = shaAccountingRound($analyst);
    $run = shaExchangeRun($analyst);
    $service = app(ShaAccountService::class);
    $dataset = ExchangeDataset::create([
        'country_code' => $analyst->country_code, 'processing_run_id' => $run->id, 'output_name' => 'budget',
        'metadata' => ['fields' => [['name' => 'value', 'type' => 'decimal', 'meaning' => 'budget appropriation']], 'quality' => ['status' => 'PASSED'], 'access_conditions' => []],
        'records' => [['data' => ['value' => 10]]],
    ]);
    expect(fn () => $service->assembleFromExchange($analyst, ['accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id, 'period' => '2024', 'geography' => 'national', 'version' => 'v1']))->toThrow(ValidationException::class);
    expect($dataset->fresh()->exists)->toBeTrue();
    $withoutPermission = User::factory()->create();
    expect(fn () => $service->assembleFromExchange($withoutPermission, ['accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id, 'period' => '2024', 'geography' => 'national', 'version' => 'v1']))->toThrow(AuthorizationException::class);
    $dataset->update(['is_current' => true]);
    $foreign = User::factory()->create(['country_code' => 'KEN']);
    expect(fn () => $service->assembleFromExchange($foreign, ['accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id, 'period' => '2024', 'geography' => 'national', 'version' => 'v1']))->toThrow(AuthorizationException::class);
});

test('a SHA account assembles current and capital rows with typed coverage and lineage', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();

    $account = assembleShaAccount($analyst, [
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
    $account = assembleShaAccount($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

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

    $account = assembleShaAccount($analyst, [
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
    $account = assembleShaAccount($reviewer, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);
    app(ShaAccountService::class)->reconcile($account, 20000000);
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'role' => 'approver', 'actions' => ['approve:review'], 'effective_from' => now()->subMinute(), 'effective_until' => now()->addDay()]);
    $approver->assignRole('approver');

    $adjustment = app(ShaAccountService::class)->addAdjustment($account, $reviewer, ['value' => 1000, 'method' => 'Pro-rata reconciliation gap', 'assumptions' => 'Distributed by reported shares.', 'reliability' => 'medium']);
    $this->withSession(['health_financing.accounting_round_id' => $account->accounting_round_id]);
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
    $account = assembleShaAccount($reviewer, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);
    app(ShaAccountService::class)->reconcile($account, 20000000);
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'role' => 'approver', 'actions' => ['approve:review'], 'effective_from' => now()->subMinute(), 'effective_until' => now()->addDay()]);
    $approver->assignRole('approver');
    $adjustment = app(ShaAccountService::class)->addAdjustment($account, $reviewer, ['value' => 1000, 'method' => 'Pro-rata reconciliation gap', 'assumptions' => 'Distributed by reported shares.', 'reliability' => 'medium']);
    $this->withSession(['health_financing.accounting_round_id' => $account->accounting_round_id]);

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
    $account = assembleShaAccount($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);
    $this->withSession(['health_financing.accounting_round_id' => $account->accounting_round_id]);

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
    $round = shaAccountingRound($analyst);
    $this->withSession(['health_financing.accounting_round_id' => $round->id]);

    Livewire::actingAs($analyst)
        ->test('pages::health-accounts.accounts.index')
        ->assertSet('view', 'sha-accounts')
        ->assertSee('SHA accounts')
        ->call('create')
        ->assertSet('view', 'create')
        ->assertSee('Assemble SHA account')
        ->assertSee('No eligible Exchange input scope');
});

test('assemble form pre-populates scope and version from approved canonical facts', function () {
    $analyst = shaAnalyst();
    $round = shaAccountingRound($analyst);
    shaFactsForAccount();
    $this->withSession(['health_financing.accounting_round_id' => $round->id]);

    Livewire::withQueryParams(['round' => $round->id])
        ->actingAs($analyst)
        ->test('pages::health-accounts.accounts.index')
        ->call('create')
        ->set('inputMode', 'canonical')
        ->assertSet('view', 'create')
        ->assertSet('period', '2024')
        ->assertSet('geography', 'national')
        ->assertSet('version', 'sha-account-v1')
        ->assertSee('Assemble draft account')
        ->assertSee('md:col-span-2 flex justify-end border-t border-border pt-5', false)
        ->call('assemble')
        ->assertSet('message', 'Draft SHA account assembled for review.')
        ->assertSet('view', 'index')
        ->call('create')
        ->assertSet('version', 'sha-account-v2');
});

test('critical quality findings block review when lineage or reconciliation fails', function () {
    $analyst = shaAnalyst();
    shaFactsForAccount();
    $account = assembleShaAccount($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

    expect(fn () => app(ShaAccountService::class)->submitForReview($account, $analyst))->toThrow(ValidationException::class)
        ->and($account->fresh()->qualityFindings()->where('severity', 'CRITICAL')->exists())->toBeTrue();
});

test('a fully lineage-backed account can be reviewed and approved by a separate approver', function () {
    $analyst = shaAnalyst();
    $approver = shaAnalyst();
    $round = shaAccountingRound($analyst);
    $decision = SourceDecision::factory()->create(['accounting_round_id' => $round->id, 'status' => 'APPROVED']);
    $rule = SourceMappingRule::factory()->create(['created_by_user_id' => $analyst->id]);
    CanonicalShaFact::factory()->create([
        'mapping_rule_id' => $rule->id, 'period' => '2024', 'geography' => 'national',
        'icha_dimensions' => ['health_care_function' => 'HC.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['source_row_id' => 1, 'staged_source_id' => 'stage-1', 'source_checksum' => 'checksum', 'mapping_rule_id' => $rule->id, 'source_decision_id' => $decision->decision_id, 'value_type' => 'REPORTED'],
    ]);
    $account = app(ShaAccountService::class)->assemble($analyst, [
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'accounting_round_id' => $round->id, 'canonical_sha_fact_ids' => CanonicalShaFact::query()->pluck('id')->all(),
    ]);
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'role' => 'approver', 'actions' => ['approve:review'], 'effective_from' => now()->subMinute(), 'effective_until' => now()->addDay()]);
    $approver->assignRole('approver');

    app(ShaAccountService::class)->submitForReview($account, $analyst);
    $approved = app(ShaAccountService::class)->approveAccount($account->fresh(), $approver);

    expect($approved->status)->toBe(ShaAccountStatus::Approved)
        ->and($approved->approver_user_id)->toBe($approver->id);
});

test('statistical account submenu views are distinct and contextual', function () {
    $analyst = shaAnalyst();
    $round = shaAccountingRound($analyst);

    $this->actingAs($analyst)->withSession(['health_financing.accounting_round_id' => $round->id])->get('/workspace/statistical-accounts/sha-accounts')->assertSuccessful()->assertSee('SHA accounts')->assertSee('Add account');
    $this->actingAs($analyst)->withSession(['health_financing.accounting_round_id' => $round->id])->get('/workspace/statistical-accounts/account-releases')->assertSuccessful()->assertSee('Account releases')->assertDontSee('Add account');
    $this->actingAs($analyst)->withSession(['health_financing.accounting_round_id' => $round->id])->get('/workspace/statistical-accounts/reconciliation-checks')->assertSuccessful()->assertSee('Reconciliation checks')->assertDontSee('Add account');
    $this->actingAs($analyst)->withSession(['health_financing.accounting_round_id' => $round->id])->get('/workspace/statistical-accounts/balancing-adjustments')->assertSuccessful()->assertSee('Balancing adjustments')->assertDontSee('Add account');
    $this->actingAs($analyst)->withSession(['health_financing.accounting_round_id' => $round->id])->get('/workspace/statistical-accounts/methodological-notes')->assertNotFound();
});

test('account register renders currency at configured display precision', function () {
    $analyst = shaAnalyst();
    CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national',
        'value' => 5000000, 'icha_dimensions' => ['HP' => 'HP.1.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['value_type' => 'REPORTED'],
    ]);

    $account = assembleShaAccount($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

    $this->actingAs($analyst)
        ->withSession(['health_financing.accounting_round_id' => $account->accounting_round_id])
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

    $account = assembleShaAccount($analyst, ['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1']);

    $providerRow = $account->rows->first(fn (ShaAccountRow $row): bool => $row->coordinate('HP') === 'HP.1.1');
    $functionRow = $account->rows->first(fn (ShaAccountRow $row): bool => $row->coordinate('HC') === 'HC.5');
    expect($providerRow)->not->toBeNull()
        ->and($providerRow->coordinate('HC'))->toBeNull()
        ->and($functionRow)->not->toBeNull()
        ->and($functionRow->coordinate('HP'))->toBeNull()
        ->and($providerRow->coordinate('HP'))->toBe('HP.1.1')
        ->and($functionRow->coordinate('HC'))->toBe('HC.5')
        ->and((float) $providerRow->value)->toBe(5000000.0)
        ->and((float) $functionRow->value)->toBe(2500000.0);
});

test('assemble rejects coordinates deeper than the accounting round scope', function () {
    $analyst = shaAnalyst();
    $round = shaAccountingRound($analyst, ['HP' => 1]);
    $fact = CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national', 'value' => 100,
        'icha_dimensions' => ['HP' => 'HP.1.1', 'expenditure_type' => 'CURRENT'],
        'lineage' => ['value_type' => 'REPORTED'],
    ]);

    expect(fn () => app(ShaAccountService::class)->assemble($analyst, [
        'period' => '2024', 'geography' => 'national', 'version' => 'depth-limited-v1',
        'accounting_round_id' => $round->id, 'canonical_sha_fact_ids' => [$fact->id],
    ]))->toThrow(ValidationException::class, "The HP.1.1 code exceeds the round's level 1 depth for HP.");
});

test('assemble rejects facts whose mapping rule does not cover the round period', function () {
    $analyst = shaAnalyst();
    $round = shaAccountingRound($analyst);
    $rule = SourceMappingRule::factory()->create(['effective_until' => '2023-12-31']);
    $fact = CanonicalShaFact::factory()->create([
        'mapping_rule_id' => $rule->id,
        'period' => '2024',
        'geography' => 'national',
    ]);

    expect(fn () => app(ShaAccountService::class)->assemble($analyst, [
        'period' => '2024', 'geography' => 'national', 'version' => 'expired-rule-v1',
        'accounting_round_id' => $round->id, 'canonical_sha_fact_ids' => [$fact->id],
    ]))->toThrow(ValidationException::class);
});

test('assemble rejects a coordinate targeting a classification version outside the round', function () {
    $analyst = shaAnalyst();
    $round = shaAccountingRound($analyst);
    $alternate = IchaClassification::query()->create([
        'dimension' => 'HC', 'version' => 'SHA-2011-ALTERNATE', 'title' => 'Alternate health care functions',
        'source_name' => 'National authority', 'source_uri' => 'https://example.test/hc', 'source_published_year' => 2024,
        'verification_status' => 'VERIFIED', 'verified_at' => now(),
        'framework_role' => 'CORE', 'classification_group' => 'CORE', 'sort_order' => 10,
    ]);
    $alternate->codes()->create(['code' => 'HC.1', 'title' => 'Alternate curative care', 'level' => 1, 'is_selectable' => true]);
    $fact = CanonicalShaFact::factory()->create([
        'period' => '2024', 'geography' => 'national',
        'icha_dimensions' => ['HC' => 'HC.1'],
        'icha_classification_versions' => ['HC' => 'SHA-2011-ALTERNATE'],
    ]);

    expect(fn () => app(ShaAccountService::class)->assemble($analyst, [
        'period' => '2024', 'geography' => 'national', 'version' => 'wrong-classification-v1',
        'accounting_round_id' => $round->id, 'canonical_sha_fact_ids' => [$fact->id],
    ]))->toThrow(ValidationException::class, 'The HC SHA-2011-ALTERNATE classification is not enabled for this accounting round.');
});

test('assemble rejects facts governed by a source decision from another round', function () {
    $analyst = shaAnalyst();
    $selectedRound = shaAccountingRound($analyst);
    $otherRound = testActiveAccountingRound($analyst, 'Other governed fact round');
    $decision = SourceDecision::factory()->create(['accounting_round_id' => $otherRound->id, 'status' => 'APPROVED']);
    $fact = CanonicalShaFact::factory()->create([
        'period' => '2024',
        'geography' => 'national',
        'lineage' => ['source_decision_id' => $decision->decision_id],
    ]);

    expect(fn () => app(ShaAccountService::class)->assemble($analyst, [
        'period' => '2024', 'geography' => 'national', 'version' => 'wrong-decision-round-v1',
        'accounting_round_id' => $selectedRound->id, 'canonical_sha_fact_ids' => [$fact->id],
    ]))->toThrow(ValidationException::class, 'Every governed source decision must belong to the selected accounting round.');
});

test('normalized account row coordinates are immutable', function () {
    $row = ShaAccountRow::factory()->withCoordinates(['HC' => 'HC.1'])->create();
    $dimension = $row->dimensions()->firstOrFail();
    $replacementCode = IchaClassification::query()->where('dimension', 'HC')->firstOrFail()->codes()->where('code', 'HC.2')->firstOrFail();

    expect(fn () => $dimension->update(['icha_code_id' => $replacementCode->id]))
        ->toThrow(LogicException::class, 'SHA account row dimensions are immutable.')
        ->and(fn () => $dimension->delete())
        ->toThrow(LogicException::class, 'SHA account row dimensions are immutable.');
});

test('normalized coordinates reject codes from another classification', function () {
    $row = ShaAccountRow::factory()->create();
    $hc = IchaClassification::query()->where('dimension', 'HC')->firstOrFail();
    $hpCode = IchaClassification::query()->where('dimension', 'HP')->firstOrFail()->codes()->firstOrFail();

    expect(fn () => $row->dimensions()->create([
        'icha_classification_id' => $hc->id,
        'icha_code_id' => $hpCode->id,
    ]))->toThrow(LogicException::class, 'The SHA account row code must belong to its classification.');
});

test('health account actions reject records from another active round', function () {
    $analyst = shaAnalyst();
    $activeRound = shaAccountingRound($analyst);
    $otherRound = testActiveAccountingRound($analyst, 'Other account action round');
    $account = ShaAccount::factory()->create(['accounting_round_id' => $otherRound->id]);
    $this->withSession(['health_financing.accounting_round_id' => $activeRound->id]);

    expect(fn () => Livewire::actingAs($analyst)
        ->test('pages::health-accounts.accounts.index')
        ->call('reconcile', $account->id))
        ->toThrow(ModelNotFoundException::class);
});

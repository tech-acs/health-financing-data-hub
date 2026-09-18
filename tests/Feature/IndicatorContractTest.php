<?php

use App\Enums\IndicatorContractStatus;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Models\IndicatorContract;
use App\Models\IndicatorContractPreset;
use App\Models\ReferenceInput;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\User;
use App\Services\IndicatorContractService;
use Database\Seeders\IndicatorContractPresetSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(IndicatorContractPresetSeeder::class);
});

function indicatorApprover(string $action): User
{
    $approver = User::factory()->create();
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'actions' => [$action]]);
    $approver->assignRole('approver');

    return $approver;
}

function referenceAttributes(): array
{
    return [
        'series_key' => 'GDP_CURRENT_ETB', 'label' => 'Gross domestic product', 'source_name' => 'Ethiopian Statistics Service',
        'source_path' => 'https://example.test/ess/gdp', 'vintage' => '2026-01', 'period' => '2024', 'value' => 1000000,
        'unit' => 'ETB', 'currency_basis' => 'current prices', 'data_type' => 'REPORTED',
        'lineage' => ['document' => 'ess-gdp-2024'], 'approval_context' => ['review_notes' => 'Approved source document for the release.'], 'version' => 'reference-v1',
    ];
}

function contractAttributes(): array
{
    return [
        'code' => 'CHE_GDP', 'version' => 'indicator-v1', 'title' => 'Current health expenditure as % of GDP', 'domain' => 'Fiscal space',
        'definition' => 'Current health expenditure divided by GDP.', 'numerator' => 'Approved current health expenditure SHA account.',
        'denominator' => 'Approved GDP reference input.', 'unit' => 'PERCENT', 'period' => 'annual', 'source_path' => 'GHED and national SHA',
        'calculation_method' => 'Divide unrounded numerator by approved denominator and multiply by 100.', 'quality_rules' => ['approved' => true],
    ];
}

test('an indicator steward can register and approve an immutable reference input', function () {
    $steward = User::factory()->administrator()->create();
    $service = app(IndicatorContractService::class);
    $input = $service->createReferenceInput($steward, referenceAttributes());
    $service->submitReferenceForReview($input, $steward);
    $approved = $service->approveReferenceInput($input, indicatorApprover('approve:reference'));

    expect($approved->status)->toBe(ReferenceInputStatus::Approved)
        ->and(fn () => $approved->update(['value' => 2]))->toThrow(LogicException::class);
});

test('a contract approval requires an approved Ethiopia-scoped dependency path', function () {
    $steward = User::factory()->administrator()->create();
    $service = app(IndicatorContractService::class);
    $input = $service->createReferenceInput($steward, referenceAttributes());
    $service->submitReferenceForReview($input, $steward);
    $service->approveReferenceInput($input, indicatorApprover('approve:reference'));
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved, 'version' => 'sha-account-v1']);
    $contract = $service->createContract($steward, contractAttributes(), [
        ['type' => 'sha_account', 'id' => $account->id, 'role' => 'numerator'],
        ['type' => 'reference_input', 'id' => $input->id, 'role' => 'denominator'],
    ]);
    $service->submitContractForReview($contract, $steward);
    $approved = $service->approveContract($contract, indicatorApprover('approve:indicator'));

    expect($approved->status)->toBe(IndicatorContractStatus::Approved)
        ->and($approved->dependencies)->toHaveCount(2)
        ->and(fn () => $approved->update(['title' => 'Changed']))->toThrow(LogicException::class);
});

test('unapproved and foreign dependencies cannot be used to approve a contract', function () {
    $steward = User::factory()->administrator()->create();
    $service = app(IndicatorContractService::class);
    $foreign = ReferenceInput::factory()->create(['country_code' => 'UGA']);

    expect(fn () => $service->createContract($steward, contractAttributes(), [['type' => 'reference_input', 'id' => $foreign->id, 'role' => 'denominator']]))
        ->toThrow(ValidationException::class);

    $input = $service->createReferenceInput($steward, referenceAttributes());
    $contract = $service->createContract($steward, contractAttributes(), [['type' => 'reference_input', 'id' => $input->id, 'role' => 'denominator']]);
    $service->submitContractForReview($contract, $steward);

    expect(fn () => $service->approveContract($contract, indicatorApprover('approve:indicator')))
        ->toThrow(ValidationException::class);
});

test('self approval is blocked for indicator contracts', function () {
    $steward = User::factory()->administrator()->create();
    $service = app(IndicatorContractService::class);
    $input = ReferenceInput::factory()->create(['created_by_user_id' => $steward->id, 'status' => ReferenceInputStatus::Approved]);
    $contract = $service->createContract($steward, contractAttributes(), [['type' => 'reference_input', 'id' => $input->id, 'role' => 'denominator']]);
    $service->submitContractForReview($contract, $steward);

    expect(fn () => $service->approveContract($contract, $steward))->toThrow(AuthorizationException::class);
});

test('unsupported indicator contract codes are rejected before calculation', function () {
    $steward = User::factory()->administrator()->create();

    expect(fn () => app(IndicatorContractService::class)->createContract($steward, [...contractAttributes(), 'code' => 'UNSUPPORTED_PROXY'], []))
        ->toThrow(ValidationException::class);
});

test('indicator workspace is country scoped and exposes the contract registry', function () {
    $user = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($user, 'Indicator registry round');

    $this->actingAs($user)->get('/workspace/indicators/catalogue')
        ->assertSuccessful()
        ->assertSee('Indicator templates')
        ->assertDontSee('Evidence gated')
        ->assertSee('Reference inputs')
        ->assertSee('Derived indicators')
        ->assertDontSee('Approved indicator contracts')
        ->assertDontSee('Domain gaps and limitations');

    $this->actingAs($user)->get('/workspace/indicators/contracts')
        ->assertSuccessful()
        ->assertSee('Indicator contracts');

    $this->actingAs($user)->get('/workspace/indicators/reference-inputs')
        ->assertSuccessful()
        ->assertSee('Reference data');

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/indicators/derived-results')
        ->assertSuccessful()
        ->assertSee('Indicators');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/indicators/catalogue')
        ->assertForbidden();
});

test('the indicator catalogue gates presets on approved environment dependencies', function () {
    $user = User::factory()->administrator()->create();
    $preset = IndicatorContractPreset::query()->where('code', 'CHE_GDP')->firstOrFail();

    expect(app(IndicatorContractService::class)->presetReadiness($preset))
        ->ready->toBeFalse()
        ->missing->toContain('an approved SHA account', 'an approved reference input');

    Livewire::actingAs($user)
        ->test('pages::analytics.indicators.contracts.index')
        ->assertSee('Use preset')
        ->assertSee('Missing: an approved SHA account, an approved reference input')
        ->call('usePreset', 'CHE_GDP')
        ->assertHasErrors('preset');
});

test('a realizable preset pre-fills a contract draft with approved dependencies', function () {
    $user = User::factory()->administrator()->create();
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved]);
    $reference = ReferenceInput::factory()->create(['status' => ReferenceInputStatus::Approved]);

    Livewire::actingAs($user)
        ->test('pages::analytics.indicators.contracts.index')
        ->call('usePreset', 'CHE_GDP')
        ->assertSet('view', 'create-contract')
        ->assertSet('code', 'CHE_GDP')
        ->assertSet('title', 'Current health expenditure as % of GDP')
        ->assertSet('selectedShaAccountIds', [$account->id])
        ->assertSet('selectedReferenceInputId', $reference->id)
        ->assertSee('Preset loaded. Review the pinned dependencies before creating the draft.');
});

test('indicator forms expose progressive provenance and targeted draft feedback', function () {
    $user = User::factory()->administrator()->create();

    Livewire::actingAs($user)
        ->test('pages::analytics.indicators.contracts.index')
        ->call('createReferenceView')
        ->assertSet('view', 'create-reference')
        ->assertSee('Provenance and approval context')
        ->assertSee('Creating draft...')
        ->call('index')
        ->call('createContractView')
        ->assertSet('view', 'create-contract')
        ->assertSee('Creating draft...');
});

test('indicator contract registry filters all contract statuses in one view', function () {
    $user = User::factory()->administrator()->create();
    IndicatorContract::factory()->create(['code' => 'DRAFT_CHE', 'status' => IndicatorContractStatus::Draft, 'title' => 'Draft contract']);
    IndicatorContract::factory()->create(['code' => 'REVIEW_CHE', 'status' => IndicatorContractStatus::Review, 'title' => 'Review contract']);
    IndicatorContract::factory()->create(['code' => 'APPROVED_CHE', 'status' => IndicatorContractStatus::Approved, 'title' => 'Approved contract']);

    Livewire::actingAs($user)
        ->test('pages::analytics.indicators.contracts.index')
        ->set('view', 'contracts')
        ->set('statusFilter', 'REVIEW')
        ->assertSee('Indicator contract registry')
        ->assertSee('Review contract')
        ->assertDontSee('Draft contract')
        ->assertDontSee('Approved contract')
        ->set('statusFilter', 'all')
        ->assertSee('Draft contract')
        ->assertSee('Approved contract');
});

test('reference input values use configured currency precision in the registry', function () {
    $user = User::factory()->administrator()->create();
    ReferenceInput::factory()->create(['value' => 1234.5, 'unit' => 'ETB']);

    Livewire::actingAs($user)
        ->test('pages::analytics.indicators.contracts.index')
        ->set('view', 'reference-inputs')
        ->assertSee('1,234.50 ETB');
});

test('indicator workspace header actions match the active page', function () {
    $user = User::factory()->administrator()->create();

    Livewire::actingAs($user)
        ->test('pages::analytics.indicators.contracts.index')
        ->assertDontSee('Add contract')
        ->assertDontSee('Add reference')
        ->set('view', 'reference-inputs')
        ->assertSee('Add reference')
        ->assertDontSee('Add contract')
        ->set('view', 'contracts')
        ->assertSee('Add contract')
        ->assertDontSee('Add reference')
        ->set('view', 'derived-results')
        ->assertDontSee('Add contract')
        ->assertDontSee('Add reference');
});

<?php

use App\Enums\IndicatorContractStatus;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Livewire\IndicatorContractWorkspace;
use App\Models\ReferenceInput;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\User;
use App\Services\IndicatorContractService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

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
        'unit' => 'ETB', 'currency_basis' => 'current prices', 'data_type' => 'REPORTED', 'checksum' => hash('sha256', 'gdp'),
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
    $steward = User::factory()->instanceAdministrator()->create();
    $service = app(IndicatorContractService::class);
    $input = $service->createReferenceInput($steward, referenceAttributes());
    $service->submitReferenceForReview($input, $steward);
    $approved = $service->approveReferenceInput($input, indicatorApprover('approve:reference'));

    expect($approved->status)->toBe(ReferenceInputStatus::Approved)
        ->and(fn () => $approved->update(['value' => 2]))->toThrow(LogicException::class);
});

test('a contract approval requires an approved Ethiopia-scoped dependency path', function () {
    $steward = User::factory()->instanceAdministrator()->create();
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
    $steward = User::factory()->instanceAdministrator()->create();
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
    $steward = User::factory()->instanceAdministrator()->create();
    $service = app(IndicatorContractService::class);
    $input = ReferenceInput::factory()->create(['created_by_user_id' => $steward->id, 'status' => ReferenceInputStatus::Approved]);
    $contract = $service->createContract($steward, contractAttributes(), [['type' => 'reference_input', 'id' => $input->id, 'role' => 'denominator']]);
    $service->submitContractForReview($contract, $steward);

    expect(fn () => $service->approveContract($contract, $steward))->toThrow(AuthorizationException::class);
});

test('unsupported indicator contract codes are rejected before calculation', function () {
    $steward = User::factory()->instanceAdministrator()->create();

    expect(fn () => app(IndicatorContractService::class)->createContract($steward, [...contractAttributes(), 'code' => 'UNSUPPORTED_PROXY'], []))
        ->toThrow(ValidationException::class);
});

test('indicator workspace is country scoped and exposes the contract registry', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)->get('/workspace/indicators/catalogue')
        ->assertSuccessful()
        ->assertSeeLivewire(IndicatorContractWorkspace::class)
        ->assertSee('First-release candidate definitions')
        ->assertSee('Reference inputs');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/indicators/catalogue')
        ->assertForbidden();
});

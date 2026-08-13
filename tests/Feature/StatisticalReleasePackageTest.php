<?php

use App\Enums\DisclosureClearanceDecision;
use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Livewire\StatisticalReleasePackageWorkspace;
use App\Models\DerivedIndicator;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\DisclosureClearanceService;
use App\Services\StatisticalReleasePackageService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

function packageApprover(): User
{
    $approver = User::factory()->create();
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'actions' => ['approve:package']]);
    $approver->assignRole('approver');

    return $approver;
}

function packageAttributes(array $overrides = []): array
{
    return array_merge([
        'reference_period' => '2024', 'reference_periods' => ['2024'], 'version' => 'release-v1',
        'scope' => ['geography' => 'national'], 'is_partial' => false, 'quality_assessment' => ['status' => 'PASS'],
    ], $overrides);
}

function packageAccount(array $overrides = []): ShaAccount
{
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved, 'period' => '2024', 'geography' => 'national', ...$overrides]);
    ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'canonical_sha_fact_id' => null]);

    return $account;
}

function packageIndicator(array $overrides = []): DerivedIndicator
{
    $indicator = DerivedIndicator::factory()->create(['period' => '2024', 'geography' => 'national', ...$overrides]);
    $indicator->contract->update(['status' => 'APPROVED']);

    return $indicator->refresh();
}

test('a steward can assemble, submit, and approve a complete immutable release package', function () {
    $steward = User::factory()->instanceAdministrator()->create();
    $account = packageAccount();
    $indicator = packageIndicator();
    $service = app(StatisticalReleasePackageService::class);
    $package = $service->assemble($steward, packageAttributes(), [
        ['type' => 'sha_account', 'id' => $account->id],
        ['type' => 'derived_indicator', 'id' => $indicator->id],
    ]);
    $service->submitForReview($package, $steward);
    $approved = $service->approve($package, packageApprover());

    expect($approved->status)->toBe(StatisticalReleasePackageStatus::Approved)
        ->and($approved->is_current)->toBeTrue()
        ->and($approved->items)->toHaveCount(2)
        ->and(fn () => $approved->update(['version' => 'changed']))->toThrow(LogicException::class);
});

test('package approval blocks ineligible output and self approval', function () {
    $steward = User::factory()->instanceAdministrator()->create();
    $account = packageAccount(['status' => ShaAccountStatus::Draft]);
    $service = app(StatisticalReleasePackageService::class);
    $package = $service->assemble($steward, packageAttributes(), [['type' => 'sha_account', 'id' => $account->id]]);
    $service->submitForReview($package, $steward);

    expect(fn () => $service->approve($package, $steward))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->approve($package, packageApprover()))->toThrow(ValidationException::class);
});

test('partial packages require explicit exclusions, gaps, and limitations', function () {
    $steward = User::factory()->instanceAdministrator()->create();
    $account = packageAccount();
    $service = app(StatisticalReleasePackageService::class);

    expect(fn () => $service->assemble($steward, packageAttributes(['is_partial' => true]), [['type' => 'sha_account', 'id' => $account->id]]))
        ->toThrow(ValidationException::class);

    $package = $service->assemble($steward, packageAttributes(['is_partial' => true, 'excluded_outputs' => ['OOP_CHE'], 'domain_gaps' => ['No survey evidence'], 'limitations' => ['National scope only']]), [['type' => 'sha_account', 'id' => $account->id]]);
    $service->submitForReview($package, $steward);
    $approved = $service->approve($package, packageApprover());

    expect($approved->is_partial)->toBeTrue();
});

test('restricted derived outputs require audience clearance before package approval', function () {
    $steward = User::factory()->instanceAdministrator()->create();
    $indicator = packageIndicator(['is_restricted' => true]);
    $service = app(StatisticalReleasePackageService::class);
    $package = $service->assemble($steward, packageAttributes(), [['type' => 'derived_indicator', 'id' => $indicator->id]]);
    $service->submitForReview($package, $steward);
    $approver = packageApprover();

    expect(fn () => $service->approve($package, $approver))->toThrow(ValidationException::class);

    $clearanceService = app(DisclosureClearanceService::class);
    $clearance = $clearanceService->create($steward, ['artifact_type' => 'derived_indicator', 'artifact_id' => $indicator->id, 'output_type' => 'derived_indicator', 'output_id' => $indicator->id, 'audience' => 'private', 'assessment' => ['re_identification' => 'LOW', 'small_cell' => 'LOW', 'geography' => 'LOW', 'uniqueness' => 'LOW', 'sensitive_group' => 'LOW', 'differencing' => 'LOW', 'package_combination' => 'LOW', 'audience' => 'LOW', 'source_terms' => 'LOW'], 'source_terms' => ['publication_allowed' => true], 'manifest_linkage' => ['version' => $indicator->result_version]]);
    $clearanceService->decide($clearance, $steward, DisclosureClearanceDecision::Cleared);

    expect($service->approve($package, $approver)->status)->toBe(StatisticalReleasePackageStatus::Approved);
});

test('only one approved package is current for an Ethiopia reference period', function () {
    $steward = User::factory()->instanceAdministrator()->create();
    $service = app(StatisticalReleasePackageService::class);
    $account = packageAccount();
    $approver = packageApprover();

    $first = $service->assemble($steward, packageAttributes(), [['type' => 'sha_account', 'id' => $account->id]]);
    $service->submitForReview($first, $steward);
    $service->approve($first, $approver);
    $second = $service->assemble($steward, packageAttributes(['version' => 'release-v2']), [['type' => 'sha_account', 'id' => $account->id]]);
    $service->submitForReview($second, $steward);
    $service->approve($second, $approver);

    expect(StatisticalReleasePackage::query()->where('reference_period', '2024')->where('is_current', true)->count())->toBe(1)
        ->and($first->refresh()->is_current)->toBeFalse()
        ->and($second->refresh()->is_current)->toBeTrue();
});

test('release workspace is country scoped', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)->get('/workspace/releases/catalogue')
        ->assertSuccessful()
        ->assertSeeLivewire(StatisticalReleasePackageWorkspace::class)
        ->assertSee('Statistical release packages');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/releases/catalogue')
        ->assertForbidden();
});

<?php

use App\Enums\DisclosureClearanceDecision;
use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\DisclosureClearanceService;
use App\Services\StatisticalReleasePackageService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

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
        'reference_period' => '2024', 'version' => 'release-v1',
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
    $steward = User::factory()->administrator()->create();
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
        ->and($approved->reference_periods)->toBe(['2024'])
        ->and($approved->items)->toHaveCount(2)
        ->and($approved->quality_assessment['status'])->toBe('PASS')
        ->and(fn () => $approved->update(['version' => 'changed']))->toThrow(LogicException::class);
});

test('package approval blocks ineligible output and self approval', function () {
    $steward = User::factory()->administrator()->create();
    $account = packageAccount(['status' => ShaAccountStatus::Draft]);
    $service = app(StatisticalReleasePackageService::class);
    $package = $service->assemble($steward, packageAttributes(), [['type' => 'sha_account', 'id' => $account->id]]);
    $service->submitForReview($package, $steward);

    expect(fn () => $service->approve($package, $steward))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->approve($package, packageApprover()))->toThrow(ValidationException::class);
});

test('partial packages require explicit exclusions, gaps, and limitations', function () {
    $steward = User::factory()->administrator()->create();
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
    $steward = User::factory()->administrator()->create();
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
    $steward = User::factory()->administrator()->create();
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
    $user = User::factory()->administrator()->create();

    $this->actingAs($user)->get('/workspace/releases/catalogue')
        ->assertSuccessful()
        ->assertSee('Statistical release packages')
        ->assertSee('Statistical release packages')
        ->assertDontSee('Release governance')
        ->assertDontSee('Confirm withdrawal');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/releases/catalogue')
        ->assertForbidden();
});

test('release package register filters and paginates through URL state', function () {
    $administrator = User::factory()->administrator()->create();
    StatisticalReleasePackage::factory()
        ->count(16)
        ->sequence(fn (Sequence $sequence): array => [
            'status' => StatisticalReleasePackageStatus::Draft,
            'version' => 'release-filter-'.$sequence->index,
        ])
        ->create();

    Livewire::withQueryParams(['q' => 'release-filter', 'status' => 'DRAFT'])
        ->actingAs($administrator)
        ->test('pages::analytics.releases.packages.index')
        ->assertSet('search', 'release-filter')
        ->assertSet('statusFilter', 'DRAFT')
        ->assertSee('Page 1 of 2');
});

test('release creation derives geography from approved account outputs', function () {
    $administrator = User::factory()->administrator()->create();
    $account = packageAccount(['period' => '2019/20', 'geography' => 'ETH']);

    Livewire::actingAs($administrator)
        ->test('pages::analytics.releases.packages.index')
        ->call('create')
        ->assertSet('referencePeriod', '2019/20')
        ->assertSet('geography', 'ETH')
        ->assertSee('Reference period')
        ->assertDontSee('Declared period(s)')
        ->assertSee($account->version);
});

test('changing release scope clears output selections and shows only matching accounts', function () {
    $administrator = User::factory()->administrator()->create();
    $first = packageAccount(['period' => '2023', 'geography' => 'national', 'version' => 'sha-account-2023']);
    $second = packageAccount(['period' => '2024', 'geography' => 'national', 'version' => 'sha-account-2024']);

    Livewire::actingAs($administrator)
        ->test('pages::analytics.releases.packages.index')
        ->call('create')
        ->assertSet('referencePeriod', '2024')
        ->assertSee($second->version)
        ->assertDontSee($first->version)
        ->set('selectedAccounts', [$second->id])
        ->set('referencePeriod', '2023')
        ->assertSet('selectedAccounts', [])
        ->assertSee($first->version)
        ->assertDontSee($second->version);
});

test('release package service rejects caller-declared period collections', function () {
    $steward = User::factory()->administrator()->create();
    $account = packageAccount();
    $attributes = packageAttributes(['reference_periods' => ['2023', '2024']]);

    expect(fn () => app(StatisticalReleasePackageService::class)->assemble($steward, $attributes, [['type' => 'sha_account', 'id' => $account->id]]))
        ->toThrow(ValidationException::class);
});

test('release creation suggests the next available version for a reference period', function () {
    $administrator = User::factory()->administrator()->create();
    packageAccount();
    StatisticalReleasePackage::factory()->create(['reference_period' => '2024', 'version' => 'release-v1']);

    Livewire::actingAs($administrator)
        ->test('pages::analytics.releases.packages.index')
        ->call('create')
        ->assertSet('version', 'release-v2');
});

test('duplicate release versions produce a validation error', function () {
    $steward = User::factory()->administrator()->create();
    $account = packageAccount();
    $service = app(StatisticalReleasePackageService::class);
    $service->assemble($steward, packageAttributes(), [['type' => 'sha_account', 'id' => $account->id]]);

    expect(fn () => $service->assemble($steward, packageAttributes(), [['type' => 'sha_account', 'id' => $account->id]]))
        ->toThrow(ValidationException::class, 'already exists for the selected reference period');
});

test('release register uses one status filter and exposes package manifests inline', function () {
    $administrator = User::factory()->administrator()->create();
    $current = StatisticalReleasePackage::factory()->create([
        'status' => StatisticalReleasePackageStatus::Approved,
        'is_current' => true,
        'version' => 'release-current',
        'dependency_manifest' => [['type' => 'sha_account', 'version' => 'sha-account-v1', 'period' => '2024', 'geography' => 'ETH']],
    ]);
    StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Draft, 'version' => 'release-draft']);

    Livewire::actingAs($administrator)
        ->test('pages::analytics.releases.packages.index')
        ->set('statusFilter', 'CURRENT')
        ->assertSet('statusFilter', 'CURRENT')
        ->assertSee('release-current')
        ->assertDontSee('release-draft')
        ->assertSee('View manifest');

    $this->actingAs($administrator)
        ->get('/workspace/releases/catalogue')
        ->assertSee('Statistical release packages')
        ->assertDontSee('Draft packages')
        ->assertDontSee('Prepare release package')
        ->assertSee('href="'.route('workspace.release-outputs.package', ['package' => $current->id]).'"', false)
        ->assertSee('href="'.route('workspace.releases.view', ['releaseView' => 'catalogue'], false).'" wire:navigate data-sidebar-link', false)
        ->assertSee('aria-current="page"', false);
});

test('package governance fields open in a row-scoped modal', function () {
    $administrator = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);

    Livewire::actingAs($administrator)
        ->test('pages::analytics.releases.packages.index')
        ->call('openWithdrawModal', $package->id)
        ->assertSet('governanceAction', 'withdraw')
        ->assertSet('governancePackageId', $package->id)
        ->assertSee('Withdraw release package')
        ->assertSee('Confirm withdrawal')
        ->call('closeGovernanceModal')
        ->call('openSupersedeModal', $package->id)
        ->assertSet('governanceAction', 'supersede')
        ->assertSee('Supersede release package')
        ->assertSee('Replacement package');
});

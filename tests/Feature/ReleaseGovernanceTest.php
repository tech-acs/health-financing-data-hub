<?php

use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\ReleaseSupersession;
use App\Models\ReleaseWithdrawal;
use App\Models\RoleAssignment;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\StatisticalReleasePackageService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function governanceAccount(string $version = 'sha-account-v1', ?int $accountingRoundId = null): ShaAccount
{
    $account = ShaAccount::factory()->create(['accounting_round_id' => $accountingRoundId, 'status' => ShaAccountStatus::Approved, 'period' => '2024', 'geography' => 'national', 'version' => $version]);
    ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'canonical_sha_fact_id' => null]);

    return $account;
}

function governancePackage(User $steward, string $version): StatisticalReleasePackage
{
    $round = testActiveAccountingRound($steward, 'Governance '.$version);
    $account = governanceAccount('sha-'.$version, $round->id);
    $package = app(StatisticalReleasePackageService::class)->assemble($steward, ['reference_period' => '2024', 'version' => $version, 'scope' => ['geography' => 'national'], 'quality_assessment' => ['status' => 'PASS'], 'accounting_round_id' => $round->id], [['type' => 'sha_account', 'id' => $account->id]]);
    $service = app(StatisticalReleasePackageService::class);
    $service->submitForReview($package, $steward);
    $approver = User::factory()->create();
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'actions' => ['approve:package']]);
    $approver->assignRole('approver');

    return $service->approve($package, $approver);
}

test('materially changed releases supersede prior history without mutation', function () {
    $steward = User::factory()->administrator()->create();
    $old = governancePackage($steward, 'release-v1');
    $replacement = governancePackage($steward, 'release-v2');
    $service = app(StatisticalReleasePackageService::class);
    $approver = User::factory()->create();
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'actions' => ['approve:package']]);
    $approver->assignRole('approver');

    $record = $service->supersede($steward, $approver, $old, $replacement, ['reason' => 'Corrected source and denominator.', 'affected_scope' => ['geography' => 'national'], 'impact' => ['release_outputs' => 'replace'], 'affected_dependencies' => $old->dependency_manifest]);

    expect($record)->toBeInstanceOf(ReleaseSupersession::class)
        ->and($old->refresh()->status)->toBe(StatisticalReleasePackageStatus::Superseded)
        ->and($old->refresh()->is_current)->toBeFalse()
        ->and($replacement->refresh()->is_current)->toBeTrue()
        ->and($record->old_manifest)->not->toBeEmpty();
});

test('withdrawn releases are no longer current or eligible for publication', function () {
    $steward = User::factory()->administrator()->create();
    $package = governancePackage($steward, 'release-v1');
    $service = app(StatisticalReleasePackageService::class);
    $approver = User::factory()->create();
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'actions' => ['approve:package']]);
    $approver->assignRole('approver');

    $withdrawn = $service->withdraw($steward, $approver, $package, 'Integrity concern discovered after approval.', ['geography' => 'national'], $package->dependency_manifest);

    expect($withdrawn->status)->toBe(StatisticalReleasePackageStatus::Withdrawn)
        ->and($withdrawn->is_current)->toBeFalse()
        ->and(ReleaseWithdrawal::query()->where('package_id', $package->id)->exists())->toBeTrue()
        ->and(StatisticalReleasePackage::query()->where('status', 'APPROVED')->where('is_current', true)->whereKey($package->id)->exists())->toBeFalse();
});

test('supersession requires a distinct approved package for the same period', function () {
    $steward = User::factory()->administrator()->create();
    $old = governancePackage($steward, 'release-v1');
    $replacement = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Draft, 'reference_period' => '2025', 'version' => 'release-v2']);

    expect(fn () => app(StatisticalReleasePackageService::class)->supersede($steward, $steward, $old, $replacement, ['reason' => 'Invalid replacement.', 'affected_scope' => ['geography' => 'national'], 'impact' => ['replacement' => true], 'affected_dependencies' => []]))
        ->toThrow(ValidationException::class);
});

test('release rejection requires a reason in the governance workspace', function () {
    $reviewer = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($reviewer, 'Release review round');
    $account = governanceAccount('sha-release-review', $round->id);
    $package = app(StatisticalReleasePackageService::class)->assemble($reviewer, [
        'reference_period' => '2024',
        'version' => 'release-review',
        'scope' => ['geography' => 'national'],
        'quality_assessment' => ['status' => 'PASS'],
        'accounting_round_id' => $round->id,
    ], [['type' => 'sha_account', 'id' => $account->id]]);
    app(StatisticalReleasePackageService::class)->submitForReview($package, $reviewer);

    expect(fn () => app(StatisticalReleasePackageService::class)->reject($package, $reviewer, ''))
        ->toThrow(ValidationException::class);

    Livewire::actingAs($reviewer)
        ->test('pages::analytics.releases.packages.index')
        ->set('rejectionPackageId', $package->id)
        ->call('reject', $package->id)
        ->assertHasErrors('rejectionReason');
});

test('release status filter options render human-readable labels', function () {
    $reviewer = User::factory()->administrator()->create();

    Livewire::actingAs($reviewer)
        ->test('pages::analytics.releases.packages.index')
        ->assertDontSee('D R A F T');
});

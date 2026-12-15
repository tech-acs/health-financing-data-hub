<?php

use App\Models\AccountingRound;
use App\Models\ApprovalWork;
use App\Models\DerivedIndicator;
use App\Models\RoleAssignment;
use App\Models\SourceSubmission;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\CurrentReleaseService;
use Carbon\CarbonImmutable;

test('the dashboard presents live Ethiopia workspace signals', function () {
    $user = User::factory()->create();
    StatisticalReleasePackage::factory()->create([
        'status' => 'APPROVED',
        'is_current' => true,
        'version' => 'release-live',
        'decided_at' => CarbonImmutable::parse('2026-08-15'),
    ]);
    SourceSubmission::factory()->count(2)->create(['status' => 'STAGED']);
    DerivedIndicator::factory()->create(['quality_status' => 'PASS']);
    ApprovalWork::factory()->create(['owner_id' => $user->id]);
    AccountingRound::create([
        'round_id' => (string) str()->uuid(),
        'country_code' => config('health_financing.instance.country_code'),
        'name' => 'FY 2024/25 round',
        'purpose' => 'Official estimate.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'status' => 'OPEN',
        'created_by_user_id' => $user->id,
        'opened_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('release-live')
        ->assertSee('2')
        ->assertSee('100%')
        ->assertSee('My work')
        ->assertSee('Approval work you own')
        ->assertSee('Source datasets in catalogue')
        ->assertSee('Workspace overview')
        ->assertDontSee('Release cycle 2026.2');
});

test('current release resolver chooses the latest published package', function () {
    $older = StatisticalReleasePackage::factory()->create([
        'status' => 'APPROVED',
        'is_current' => true,
        'version' => 'release-older',
        'decided_at' => CarbonImmutable::parse('2026-08-01'),
    ]);
    StatisticalReleasePackage::factory()->create([
        'status' => 'APPROVED',
        'is_current' => true,
        'version' => 'release-newer',
        'reference_period' => '2025',
        'decided_at' => CarbonImmutable::parse('2026-08-15'),
    ]);

    expect(app(CurrentReleaseService::class)->latestPublishedForInstance()?->is($older))->toBeFalse()
        ->and(app(CurrentReleaseService::class)->latestPublishedForInstance()?->version)->toBe('release-newer');
});

test('dashboard summarizes owned approval work without an obsolete inbox badge', function () {
    $administrator = User::factory()->administrator()->create();
    $owner = User::factory()->create();

    RoleAssignment::factory()->create([
        'user_id' => $administrator->id,
        'actions' => ['approve:package'],
    ]);
    ApprovalWork::factory()->create([
        'owner_id' => $owner->id,
        'subject_type' => StatisticalReleasePackage::class,
        'subject_id' => 1,
        'action' => 'approve:package',
    ]);
    ApprovalWork::factory()->create([
        'owner_id' => $owner->id,
        'subject_type' => StatisticalReleasePackage::class,
        'subject_id' => 2,
        'action' => 'approve:source',
    ]);
    ApprovalWork::factory()->create([
        'owner_id' => $administrator->id,
        'subject_type' => StatisticalReleasePackage::class,
        'subject_id' => 3,
        'action' => 'approve:package',
    ]);
    ApprovalWork::factory()->create([
        'owner_id' => $owner->id,
        'action' => 'approve:package',
    ]);

    $this->actingAs($administrator)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('My work')
        ->assertDontSee('approvals awaiting action')
        ->assertSee('SHA')
        ->assertSee('Workspace overview');

    $this->actingAs($administrator)
        ->get(route('administration.authorization-grants'))
        ->assertSuccessful()
        ->assertSee('data-sidebar-link data-sidebar-active-paths', false)
        ->assertSee('sidebar-submenu-link block rounded', false);
});

test('the dashboard requires authentication', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

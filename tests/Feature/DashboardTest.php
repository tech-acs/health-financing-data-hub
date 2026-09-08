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
        ->assertSee('Working accounting round')
        ->assertSee('Current for 2024')
        ->assertSee('release-live')
        ->assertSee('Published Aug 15, 2026')
        ->assertSee('data-release-summary', false)
        ->assertSee('flex items-center justify-between gap-2', false)
        ->assertSee('Workspace overview')
        ->assertSee('>Overview<', false)
        ->assertDontSee('>Home<', false)
        ->assertSee('href="'.url('/').'"', false)
        ->assertSee('aria-label="Go to public site"', false)
        ->assertDontSee('M3 12h18M12 3c2.2 2.4 3.3 5.4', false)
        ->assertSee('class="flex h-5 items-center leading-none"', false)
        ->assertSee('border border-transparent px-2.5 text-sm font-semibold', false)
        ->assertSee('pl-3 pr-10', false)
        ->assertDontSee('px-3 py-2 text-xs text-foreground', false)
        ->assertSee('data-sidebar-scroll class="sidebar-scrollbar min-h-0 flex-1 overflow-y-auto px-3 py-5" wire:navigate:scroll', false)
        ->assertSee('class="flex h-16 shrink-0 items-center border-b border-border px-6"', false)
        ->assertSee('x-persist="sidebar"', false)
        ->assertSee('data-sidebar-context', false)
        ->assertSee('id="accounting-round-context"', false)
        ->assertDontSee('hidden max-w-52 sm:block', false)
        ->assertSee('href="/workspace/sources" wire:navigate', false)
        ->assertSee('wire:current.exact="bg-surface-muted font-semibold text-foreground"', false)
        ->assertSee('lg:sticky lg:top-0 lg:h-screen lg:translate-x-0', false)
        ->assertDontSee('lg:static', false)
        ->assertSee('class="sidebar-submenu ml-7 space-y-0.5"', false)
        ->assertDontSee('space-y-1 border-l border-border/80 pl-2')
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

test('sidebar explains when no published release exists', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('No open accounting rounds')
        ->assertSee('No published release')
        ->assertSee('The first approved package will appear here.');
});

test('sidebar approval inbox remains permission controlled without a badge', function () {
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
        ->assertSee('Approval inbox')
        ->assertDontSee('approvals awaiting action')
        ->assertSee('SHA')
        ->assertSee('bg-surface-muted px-6 py-3 text-xs text-muted', false)
        ->assertSee('border-transparent text-muted', false);

    $this->actingAs($administrator)
        ->get(route('administration.authorization-grants'))
        ->assertSuccessful()
        ->assertSee('data-sidebar-link data-sidebar-active-paths', false)
        ->assertSee('sidebar-submenu-link block rounded', false);
});

test('the dashboard requires authentication', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

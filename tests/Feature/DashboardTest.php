<?php

use App\Models\ApprovalWork;
use App\Models\DerivedIndicator;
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
    ]);
    SourceSubmission::factory()->count(2)->create(['status' => 'STAGED']);
    DerivedIndicator::factory()->create(['quality_status' => 'PASS']);
    ApprovalWork::factory()->create(['owner_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('release-live')
        ->assertSee('2')
        ->assertSee('100%')
        ->assertSee('My work')
        ->assertSee('Approval work you own')
        ->assertSee('Source datasets in catalogue')
        ->assertSee('Latest published release')
        ->assertSee('release-live')
        ->assertSee('Reference period 2024')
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
        ->assertSee('No published release')
        ->assertSee('The first approved package will appear here.');
});

test('the dashboard requires authentication', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

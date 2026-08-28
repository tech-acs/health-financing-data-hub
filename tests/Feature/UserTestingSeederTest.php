<?php

use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\ShaAccount;
use App\Models\SourceDecision;
use App\Models\SourceSubmission;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Database\Seeders\UserTestingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('seeds a complete user-testing fixture across the governed workflow', function () {
    $this->seed(UserTestingSeeder::class);

    expect(SourceSubmission::query()->where('status', 'STAGED')->count())->toBeGreaterThanOrEqual(3)
        ->and(SourceSubmission::query()->where('status', 'QUARANTINED')->count())->toBeGreaterThanOrEqual(1)
        ->and(SourceDecision::query()->where('status', 'APPROVED')->exists())->toBeTrue()
        ->and(SourceDecision::query()->where('status', 'BLOCKED')->exists())->toBeTrue()
        ->and(ShaAccount::query()->where('status', 'APPROVED')->exists())->toBeTrue()
        ->and(DerivedIndicator::query()->where('is_restricted', true)->exists())->toBeTrue()
        ->and(StatisticalReleasePackage::query()->where('is_current', true)->where('status', 'APPROVED')->exists())->toBeTrue()
        ->and(DisclosureClearance::query()->where('decision', 'CLEARED')->exists())->toBeTrue()
        ->and(DisclosureClearance::query()->where('decision', 'SUPPRESSED')->exists())->toBeTrue()
        ->and(DisclosureClearance::query()->where('decision', 'PENDING')->exists())->toBeTrue();

    $this->actingAs(User::query()->where('email', 'analyst@example.com')->firstOrFail())
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('Source-of-record decisions')
        ->assertSee('SHA')
        ->assertDontSee('System of Health Accounts')
        ->assertSee('Indicators')
        ->assertSee('Release packages')
        ->assertSee('Disclosure clearances')
        ->assertSee('Scenarios')
        ->assertDontSee('>System</p>', false);
});

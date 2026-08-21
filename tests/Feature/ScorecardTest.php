<?php

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\ScorecardService;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('published scorecard reads only the explicit current approved package', function () {
    $user = User::factory()->instanceAdministrator()->create();
    $current = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => false, 'version' => 'release-v2']);

    $package = app(ScorecardService::class)->packageFor($user, 'published');

    expect($package?->id)->toBe($current->id)
        ->and($package?->quality_assessment['status'])->toBe('PASS');
});

test('scorecard views and exports are Ethiopia scoped', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)->get('/workspace/scorecard/published')
        ->assertSuccessful()
        ->assertSee('Release scorecard')
        ->assertSee('Release scorecard')
        ->assertSee('Current published package')
        ->assertSee('Explore working, review, published, and historical views of governed statistical release packages.')
        ->assertSee('No current published package')
        ->assertSee('Release packages')
        ->assertSee('Release scorecard');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/scorecard/published')
        ->assertForbidden();
});

test('scorecard export requires an explicit current approved package', function () {
    $user = User::factory()->instanceAdministrator()->create();

    expect(fn () => app(ScorecardService::class)->export($user))->toThrow(HttpException::class);
});

test('scorecard consolidates package states behind one filter', function () {
    $user = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($user)
        ->test('pages::analytics.scorecard.index')
        ->assertSee('Release scorecard views')
        ->assertSee('Published')
        ->assertSee('Under review')
        ->assertSee('Drafts')
        ->assertSee('History')
        ->assertDontSee('id="scorecard-view"', false)
        ->assertSee('Draft packages')
        ->set('view', 'history')
        ->assertSee('Release history');

    $this->actingAs($user)
        ->get('/workspace/scorecard/published')
        ->assertSee('Release scorecard')
        ->assertSee('Analytics & Publication')
        ->assertDontSee('Analytics &amp;amp; Publication', false)
        ->assertDontSee('Working view')
        ->assertDontSee('Review view');
});

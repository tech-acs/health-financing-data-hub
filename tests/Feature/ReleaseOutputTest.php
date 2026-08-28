<?php

use App\Enums\StatisticalReleasePackageStatus;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\ReleaseOutputService;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('published release outputs read only the explicit current approved package', function () {
    $user = User::factory()->instanceAdministrator()->create();
    $current = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => false, 'version' => 'release-v2']);

    $package = app(ReleaseOutputService::class)->packageFor($user, 'published');

    expect($package?->id)->toBe($current->id)
        ->and($package?->quality_assessment['status'])->toBe('PASS');
});

test('release output views and exports are Ethiopia scoped', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)->get('/workspace/release-outputs/published')
        ->assertSuccessful()
        ->assertSee('Release outputs')
        ->assertSee('Release outputs')
        ->assertSee('Current published package')
        ->assertSee('Inspect draft, review, published, and historical outputs from governed statistical release packages.')
        ->assertSee('No current published package')
        ->assertSee('Release packages')
        ->assertSee('Release outputs');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/release-outputs/published')
        ->assertForbidden();
});

test('release output export requires an explicit current approved package', function () {
    $user = User::factory()->instanceAdministrator()->create();

    expect(fn () => app(ReleaseOutputService::class)->export($user))->toThrow(HttpException::class);
});

test('release outputs consolidate package states behind one filter', function () {
    $user = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($user)
        ->test('pages::analytics.releases.outputs.index')
        ->assertSee('Release output views')
        ->assertSee('Published')
        ->assertSee('Under review')
        ->assertSee('Drafts')
        ->assertSee('History')
        ->assertDontSee('id="release-output-view"', false)
        ->assertSee('Draft packages')
        ->set('view', 'history')
        ->assertSee('Release history');

    $this->actingAs($user)
        ->get('/workspace/release-outputs/published')
        ->assertSee('Release outputs')
        ->assertSee('Analytics & Publication')
        ->assertDontSee('Analytics &amp;amp; Publication', false)
        ->assertDontSee('Working view')
        ->assertDontSee('Review view');
});

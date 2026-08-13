<?php

use App\Enums\StatisticalReleasePackageStatus;
use App\Livewire\ScorecardWorkspace;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\ScorecardService;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('published scorecard reads only the explicit current approved package', function () {
    $user = User::factory()->instanceAdministrator()->create();
    $current = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => false, 'version' => 'release-v2']);

    expect(app(ScorecardService::class)->packageFor($user, 'published')?->id)->toBe($current->id);
});

test('scorecard views and exports are Ethiopia scoped', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)->get('/workspace/scorecard/published')
        ->assertSuccessful()
        ->assertSeeLivewire(ScorecardWorkspace::class)
        ->assertSee('Ethiopia scorecard');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/scorecard/published')
        ->assertForbidden();
});

test('scorecard export requires an explicit current approved package', function () {
    $user = User::factory()->instanceAdministrator()->create();

    expect(fn () => app(ScorecardService::class)->export($user))->toThrow(HttpException::class);
});

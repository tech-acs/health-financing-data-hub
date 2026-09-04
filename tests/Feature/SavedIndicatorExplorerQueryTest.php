<?php

use App\Enums\PresentationModule;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\PresentationIndicatorFeature;
use App\Models\PresentationModuleFeature;
use App\Models\ReleasePackageItem;
use App\Models\SavedIndicatorExplorerQuery;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Services\SavedIndicatorExplorerQueryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function savedQueryExplorerFixture(): DerivedIndicator
{
    $package = StatisticalReleasePackage::factory()->create(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true]);
    $indicator = DerivedIndicator::factory()->create(['code' => 'CHE_GDP', 'period' => '2024', 'geography' => 'national']);
    ReleasePackageItem::factory()->create(['statistical_release_package_id' => $package->id, 'output_type' => 'derived_indicator', 'derived_indicator_id' => $indicator->id, 'sha_account_id' => null]);
    PresentationModuleFeature::factory()->create(['module' => PresentationModule::IndicatorExplorer, 'statistical_release_package_id' => $package->id]);
    PresentationIndicatorFeature::factory()->create(['statistical_release_package_id' => $package->id, 'derived_indicator_id' => $indicator->id]);

    return $indicator;
}

test('a permitted user can save and reopen a validated explorer query', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('save:indicator-explorer-queries');
    savedQueryExplorerFixture();
    $filters = ['period' => '2024', 'geography' => 'national', 'indicators' => ['CHE_GDP']];

    $query = app(SavedIndicatorExplorerQueryService::class)->save($user, 'GDP view', $filters);

    expect($query)->toBeInstanceOf(SavedIndicatorExplorerQuery::class)
        ->and($query->name)->toBe('GDP view')
        ->and($query->filters)->toBe($filters)
        ->and(app(SavedIndicatorExplorerQueryService::class)->list($user)->pluck('id')->all())->toContain($query->id)
        ->and(app(SavedIndicatorExplorerQueryService::class)->restore($user, $query->id)['filters'])->toBe($filters);
});

test('saved queries are owned and scoped to the active country', function () {
    savedQueryExplorerFixture();
    $owner = User::factory()->create();
    $owner->givePermissionTo('save:indicator-explorer-queries');
    $query = app(SavedIndicatorExplorerQueryService::class)->save($owner, 'Private view', []);
    $otherUser = User::factory()->create();
    $otherUser->givePermissionTo('save:indicator-explorer-queries');

    expect(app(SavedIndicatorExplorerQueryService::class)->list($otherUser))->toBeEmpty()
        ->and(fn () => app(SavedIndicatorExplorerQueryService::class)->update($otherUser, $query->id, 'Stolen view'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(SavedIndicatorExplorerQueryService::class)->restore($otherUser, $query->id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(SavedIndicatorExplorerQueryService::class)->delete($otherUser, $query->id))->toThrow(ModelNotFoundException::class);
});

test('saved queries reject unsupported state and invalid names', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('save:indicator-explorer-queries');
    $service = app(SavedIndicatorExplorerQueryService::class);

    savedQueryExplorerFixture();

    expect(fn () => $service->save($user, '', []))->toThrow(ValidationException::class)
        ->and(fn () => $service->save($user, 'Invalid filter', ['unknown' => 'value']))->toThrow(ValidationException::class);
});

test('restoring a saved query reports indicators that are no longer available', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('save:indicator-explorer-queries');
    $indicator = savedQueryExplorerFixture();
    $query = app(SavedIndicatorExplorerQueryService::class)->save($user, 'Later view', ['indicators' => [$indicator->code]]);
    PresentationIndicatorFeature::query()->delete();

    $restored = app(SavedIndicatorExplorerQueryService::class)->restore($user, $query->id);

    expect($restored['filters'])->toBe(['indicators' => []])
        ->and($restored['unavailable_indicators'])->toBe([$indicator->code]);
});

test('a permitted user can manage saved queries from the explorer page', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('save:indicator-explorer-queries');
    savedQueryExplorerFixture();

    Livewire::actingAs($user)
        ->test('pages::presentation.explorer.index')
        ->set('queryName', 'Annual view')
        ->call('saveQuery')
        ->assertSee('Annual view')
        ->call('beginRename', SavedIndicatorExplorerQuery::query()->firstOrFail()->id, 'Annual view')
        ->set('editingQueryName', 'Renamed view')
        ->call('renameQuery')
        ->assertSee('Renamed view');
});

test('the explorer shows feedback when a saved indicator is no longer available', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('save:indicator-explorer-queries');
    $indicator = savedQueryExplorerFixture();
    $query = app(SavedIndicatorExplorerQueryService::class)->save($user, 'Later view', ['indicators' => [$indicator->code]]);
    PresentationIndicatorFeature::query()->delete();

    Livewire::actingAs($user)
        ->test('pages::presentation.explorer.index')
        ->call('restoreQuery', $query->id)
        ->assertSee('Some saved indicators are no longer available');
});

test('public users cannot persist explorer queries', function () {
    expect(fn () => app(SavedIndicatorExplorerQueryService::class)->save(User::factory()->create(), 'Public view', []))
        ->toThrow(AuthorizationException::class);
});

test('a permitted user from another country cannot persist explorer queries', function () {
    $user = User::factory()->create(['country_code' => 'KEN']);
    $user->givePermissionTo('save:indicator-explorer-queries');

    expect(fn () => app(SavedIndicatorExplorerQueryService::class)->save($user, 'Other country', []))
        ->toThrow(AuthorizationException::class);
});

test('a permitted user can remove an owned saved query', function () {
    savedQueryExplorerFixture();
    $user = User::factory()->create();
    $user->givePermissionTo('save:indicator-explorer-queries');
    $query = app(SavedIndicatorExplorerQueryService::class)->save($user, 'Remove me', []);

    app(SavedIndicatorExplorerQueryService::class)->delete($user, $query->id);

    expect(app(SavedIndicatorExplorerQueryService::class)->list($user))->toBeEmpty();
});

<?php

use App\Enums\SourceAuthorizationGrantStatus;
use App\Exceptions\SourceAuthorizationGrantTransitionException;
use App\Livewire\SourceAuthorizationGrants;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationGrantEvent;
use App\Models\SourceOwner;
use App\Models\User;
use App\Services\SourceAuthorizationGrantService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

test('an instance administrator can create a draft source authorization grant in Livewire', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $owner = SourceOwner::factory()->create(['owner_type' => 'MoF']);
    $submitter = User::factory()->create();

    Livewire::actingAs($administrator)
        ->test(SourceAuthorizationGrants::class)
        ->set('sourceOwnerId', $owner->id)
        ->set('sourceName', 'Ethiopia IFMIS health expenditure export')
        ->set('sourceFamily', 'treasury')
        ->set('concepts', 'total_health_expenditure')
        ->set('periods', '2024')
        ->set('geographies', 'national')
        ->set('operations', ['access', 'staging', 'review'])
        ->set('authorizedUserIds', [$submitter->id])
        ->set('retentionTerms', 'Retain for seven years')
        ->set('reuseTerms', 'Internal Ethiopia analytical reuse')
        ->set('publicationTerms', 'No publication without owner clearance')
        ->set('effectiveFrom', '2024-01-01')
        ->set('effectiveUntil', '2026-12-31')
        ->set('evidenceUri', 'https://example.test/mof/ifmis-grant')
        ->set('reason', 'Authorized treasury source for the first release')
        ->call('createGrant')
        ->assertHasNoErrors()
        ->assertDispatched('grant-created');

    $grant = SourceAuthorizationGrant::query()->firstOrFail();

    expect($grant->status)->toBe(SourceAuthorizationGrantStatus::Draft)
        ->and($grant->country_code)->toBe('ETH')
        ->and($grant->source_owner_id)->toBe($owner->id)
        ->and($grant->authorizedUsers()->whereKey($submitter->id)->exists())->toBeTrue()
        ->and(SourceAuthorizationGrantEvent::query()->where('event_type', 'grant_created')->exists())->toBeTrue();
});

test('a source authorization grant follows the governed lifecycle', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id]);
    $replacement = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'source_owner_id' => fn () => $grant->source_owner_id,
    ]);
    $service = app(SourceAuthorizationGrantService::class);

    $service->submitForReview($grant, $administrator);
    $service->activate($grant, $administrator);
    $service->expire($grant, $administrator);

    expect($grant->fresh()->status)->toBe(SourceAuthorizationGrantStatus::Expired);

    $service->supersede($grant, $replacement, $administrator, 'Replacement grant has updated owner terms.');

    expect($grant->fresh()->status)->toBe(SourceAuthorizationGrantStatus::Superseded)
        ->and($replacement->fresh()->status)->toBe(SourceAuthorizationGrantStatus::Draft)
        ->and(SourceAuthorizationGrantEvent::query()->whereIn('event_type', ['submitted_for_review', 'activated', 'expired', 'superseded'])->count())->toBe(4);
});

test('a valid grant authorizes the requested operation and revoked grants do not', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $submitter = User::factory()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addYear(),
        'status' => SourceAuthorizationGrantStatus::Active,
        'concepts' => ['total_health_expenditure'],
        'periods' => ['2024'],
        'geographies' => ['national'],
        'operations' => ['access', 'staging'],
    ]);
    $grant->authorizedUsers()->attach($submitter);
    $service = app(SourceAuthorizationGrantService::class);

    expect($service->authorizeForStaging($submitter, [
        'grant_id' => $grant->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
    ])->id)->toBe($grant->id);

    expect(fn () => $service->authorize($submitter, [
        'grant_id' => $grant->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'operation' => 'publish',
    ]))->toThrow(ValidationException::class);

    $service->revoke($grant, $administrator, 'Source owner revoked reuse permission.');

    expect(fn () => $service->authorize($submitter, [
        'grant_id' => $grant->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'operation' => 'staging',
    ]))->toThrow(AuthorizationException::class);
});

test('the source authorization workspace is limited to its permission', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/sources/authorization')
        ->assertSuccessful()
        ->assertSeeLivewire(SourceAuthorizationGrants::class);

    $this->actingAs(User::factory()->create())
        ->get('/sources/authorization')
        ->assertForbidden();
});

test('source authorization grant events are immutable', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id]);
    $event = SourceAuthorizationGrantEvent::create([
        'source_authorization_grant_id' => $grant->id,
        'source_owner_id' => $grant->source_owner_id,
        'actor_user_id' => $administrator->id,
        'country_code' => 'ETH',
        'event_type' => 'grant_created',
        'to_status' => SourceAuthorizationGrantStatus::Draft->value,
    ]);

    expect(fn () => $event->update(['reason' => 'Changed']))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class)
        ->and($grant->fresh()->status)->toBe(SourceAuthorizationGrantStatus::Draft);
});

test('the grant service rejects unauthorized administrators and out of scope grants', function () {
    $service = app(SourceAuthorizationGrantService::class);
    $user = User::factory()->create();
    $owner = SourceOwner::factory()->create();

    expect(fn () => $service->create($user, [
        'source_owner_id' => $owner->id,
        'source_name' => 'Unauthorized source',
        'source_family' => 'treasury',
        'concepts' => ['total_health_expenditure'],
        'periods' => ['2024'],
        'geographies' => ['national'],
        'operations' => ['staging'],
        'authorized_user_ids' => [$user->id],
        'retention_terms' => 'Seven years',
        'reuse_terms' => 'Internal',
        'publication_terms' => 'Restricted',
        'effective_from' => '2024-01-01',
        'effective_until' => '2026-12-31',
        'reason' => 'Should be denied',
    ]))->toThrow(AuthorizationException::class);

    $administrator = User::factory()->instanceAdministrator()->create();
    $outOfScopeOwner = SourceOwner::factory()->create(['country_code' => 'UGA']);
    $outOfScopeGrant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'source_owner_id' => $outOfScopeOwner->id,
        'country_code' => 'UGA',
        'status' => SourceAuthorizationGrantStatus::Active,
    ]);

    expect(fn () => $service->revoke($outOfScopeGrant, $administrator, 'Should be denied'))
        ->toThrow(AuthorizationException::class);
});

test('invalid grant lifecycle transitions throw a domain exception', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id]);

    expect(fn () => app(SourceAuthorizationGrantService::class)->activate($grant, $administrator))
        ->toThrow(SourceAuthorizationGrantTransitionException::class);
});

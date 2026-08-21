<?php

use App\Enums\SourceAuthorizationGrantStatus;
use App\Exceptions\SourceAuthorizationGrantTransitionException;
use App\Models\DataSource;
use App\Models\RoleAssignment;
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
    $owner = SourceOwner::factory()->create();
    $dataSource = DataSource::factory()->create(['source_owner_id' => $owner->id]);
    $submitter = User::factory()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.authorization-grants.index')
        ->set('dataSourceId', $dataSource->id)
        ->set('sourceName', 'Ethiopia IFMIS health expenditure export')
        ->set('concepts', ['total_health_expenditure'])
        ->set('periods', ['2024'])
        ->set('geographies', ['national'])
        ->set('grains', ['national_total'])
        ->set('operations', ['access', 'staging', 'review'])
        ->set('authorizedUserIds', [$submitter->id])
        ->set('retentionTerms', 'Retain for seven years')
        ->set('reuseTerms', 'Internal Ethiopia analytical reuse')
        ->set('publicationTerms', 'No publication without owner clearance')
        ->set('revocationContact', 'source-owner@example.test')
        ->set('effectiveFrom', '2024-01-01')
        ->set('effectiveUntil', '2026-12-31')
        ->set('evidenceUri', 'https://example.test/mof/ifmis-grant')
        ->set('reason', 'Authorized treasury source for the first release')
        ->call('createGrant')
        ->assertHasNoErrors()
        ->assertSet('message', 'Source-data authorization grant draft created.')
        ->assertDispatched('grant-created');

    $grant = SourceAuthorizationGrant::query()->firstOrFail();

    expect($grant->status)->toBe(SourceAuthorizationGrantStatus::Draft)
        ->and($grant->country_code)->toBe('ETH')
        ->and($grant->data_source_id)->toBe($dataSource->id)
        ->and($grant->source_owner_id)->toBe($owner->id)
        ->and($grant->authorizedUsers()->whereKey($submitter->id)->exists())->toBeTrue()
        ->and(SourceAuthorizationGrantEvent::query()->where('event_type', 'grant_created')->exists())->toBeTrue();
});

test('a source authorization grant follows the governed lifecycle', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $approver = User::factory()->instanceAdministrator()->create();
    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'actions' => ['approve:grant'],
    ]);
    $grant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id]);
    $replacement = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'data_source_id' => fn () => $grant->data_source_id,
    ]);
    $service = app(SourceAuthorizationGrantService::class);

    $service->submitForReview($grant, $administrator);
    expect(fn () => $service->activate($grant, $administrator))->toThrow(AuthorizationException::class);
    $service->activate($grant, $approver);
    $service->expire($grant, $approver);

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
        'grains' => ['national_total'],
        'operations' => ['access', 'staging'],
    ]);
    $grant->authorizedUsers()->attach($submitter);
    $service = app(SourceAuthorizationGrantService::class);

    expect($service->authorizeForStaging($submitter, [
        'grant_id' => $grant->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'grain' => 'national_total',
    ])->id)->toBe($grant->id);

    expect(fn () => $service->authorize($submitter, [
        'grant_id' => $grant->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'grain' => 'national_total',
        'operation' => 'publish',
    ]))->toThrow(ValidationException::class);

    $service->revoke($grant, $administrator, 'Source owner revoked reuse permission.');

    expect(fn () => $service->authorize($submitter, [
        'grant_id' => $grant->id,
        'concept' => 'total_health_expenditure',
        'period' => '2024',
        'geography' => 'national',
        'grain' => 'national_total',
        'operation' => 'staging',
    ]))->toThrow(AuthorizationException::class);
});

test('the source authorization workspace is limited to its permission', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants')
        ->assertSuccessful()
        ->assertSee('Grant register')
        ->assertSee('Notifications')
        ->assertSee('Help')
        ->assertSee('English')
        ->assertSee('French')
        ->assertSeeHtml('wire:navigate');

    $this->actingAs(User::factory()->create())
        ->get('/administration/authorization-grants')
        ->assertForbidden();
});

test('authorization creation and provider management have separate route-backed workflows', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants')
        ->assertSuccessful()
        ->assertSee('Grant register')
        ->assertDontSee('Create source authorization grant');

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants/create')
        ->assertSuccessful()
        ->assertSee('Create source authorization grant');

    $this->actingAs($administrator)
        ->get('/administration/data-providers')
        ->assertSuccessful()
        ->assertSee('Data providers')
        ->assertSee('Add provider')
        ->assertDontSee('Grant register');

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants')
        ->assertSuccessful()
        ->assertDontSee('Manage providers');
});

test('source data and system submenus follow the ingestion lifecycle', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants')
        ->assertSuccessful()
        ->assertSeeInOrder([
            'Source datasets',
            'Source-of-record decisions',
            'Source registry',
            'Data providers',
            'Data provider types',
            'Source authorization grants',
            'Ingestion pipelines',
            'Access control',
            'Role assignment',
            'Authorization & audit',
        ])
        ->assertSee('aria-label="Toggle Sources submenu"', false)
        ->assertSee('aria-controls="sidebar-sources-children"', false)
        ->assertSee('aria-label="Toggle Source registry submenu"', false)
        ->assertSee('aria-controls="sidebar-system-source-registry-children"', false)
        ->assertSee('aria-label="Toggle Ingestion controls submenu"', false)
        ->assertSee('aria-controls="sidebar-system-ingestion-controls-children"', false)
        ->assertSee('aria-label="Toggle Access control submenu"', false)
        ->assertSee('aria-controls="sidebar-system-access-children"', false);
});

test('the system submenus auto-expand for the active section', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/ingestion-pipelines')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'system-ingestion-controls\') expanded = false"', false)
        ->assertSee('x-data="{ expanded: false }" @sidebar-menu-open.window="if ($event.detail !== \'system-access\') expanded = false"', false);

    $this->actingAs($administrator)
        ->get('/administration/roles')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: false }" @sidebar-menu-open.window="if ($event.detail !== \'system-ingestion-controls\') expanded = false"', false)
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'system-access\') expanded = false"', false);
});

test('parent product menus stay expanded on nested create routes', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/workspace/statistical-accounts/create')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'statistical-accounts\') expanded = false"', false)
        ->assertSee('aria-current="page"', false);

    $this->actingAs($administrator)
        ->get('/workspace/indicators/contracts/create')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'indicators\') expanded = false"', false)
        ->assertSee('aria-current="page"', false);

    $this->actingAs($administrator)
        ->get('/workspace/simulator/runs/create')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'simulator\') expanded = false"', false)
        ->assertSee('aria-current="page"', false);
});

test('data provider management is limited to its permission', function () {
    $this->actingAs(User::factory()->instanceAdministrator()->create())
        ->get('/administration/data-providers')
        ->assertSuccessful()
        ->assertSee('Add provider');

    $this->actingAs(User::factory()->create())
        ->get('/administration/data-providers')
        ->assertForbidden();
});

test('the grant register filters and paginates results through Livewire URL state', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    SourceAuthorizationGrant::factory()->count(15)->create([
        'status' => SourceAuthorizationGrantStatus::Active,
        'source_name' => 'Target source supporting entry',
    ]);
    SourceAuthorizationGrant::factory()->create([
        'status' => SourceAuthorizationGrantStatus::Active,
        'source_name' => 'Target source register entry',
    ]);

    Livewire::withQueryParams(['q' => 'Target source', 'status' => 'ACTIVE'])
        ->actingAs($administrator)
        ->test('pages::administration.authorization-grants.index')
        ->assertSet('search', 'Target source')
        ->assertSet('statusFilter', 'ACTIVE')
        ->assertSee('Target source supporting entry')
        ->assertSee('Page 1 of 2');
});

test('status tabs render human-readable labels and counts', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.authorization-grants.index')
        ->assertSee('Draft')
        ->assertSee('(0)')
        ->assertDontSee('D R A F T');
});

test('grant action links are not double-encoded', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => SourceAuthorizationGrantStatus::Active,
    ]);

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants')
        ->assertSuccessful()
        ->assertSee('action=supersede&amp;grant='.$grant->id, false)
        ->assertSee('action=revoke&amp;grant='.$grant->id, false)
        ->assertDontSee('&amp;amp;');
});

test('the supersede action renders the supersession modal', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => SourceAuthorizationGrantStatus::Active,
    ]);

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants?action=supersede&grant='.$grant->id)
        ->assertSuccessful()
        ->assertSee('Supersede authorization grant')
        ->assertSee('Confirm supersession');
});

test('supersede executes through the modal form', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => SourceAuthorizationGrantStatus::Active,
    ]);
    $replacement = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'data_source_id' => $grant->data_source_id,
    ]);

    Livewire::withQueryParams(['action' => 'supersede', 'grant' => $grant->id])
        ->actingAs($administrator)
        ->test('pages::administration.authorization-grants.index')
        ->set('replacementId', $replacement->id)
        ->set('actionReason', 'Replacement grant reflects updated owner terms.')
        ->call('executeAction')
        ->assertRedirect(route('administration.authorization-grants'));

    expect($grant->fresh()->status)->toBe(SourceAuthorizationGrantStatus::Superseded);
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

test('the grant form uses data sources and tag inputs for scope fields', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants/create')
        ->assertSuccessful()
        ->assertSee('Data source')
        ->assertDontSee('Select owner')
        ->assertSee('Type a period and press Enter')
        ->assertSee('Type a concept and press Enter')
        ->assertSee('Type a geography and press Enter')
        ->assertSee('Type a grain and press Enter')
        ->assertDontSee('Source family');
});

test('the grant service rejects unauthorized administrators and out of scope grants', function () {
    $service = app(SourceAuthorizationGrantService::class);
    $user = User::factory()->create();
    $owner = SourceOwner::factory()->create();

    expect(fn () => $service->create($user, [
        'source_owner_id' => $owner->id,
        'source_name' => 'Unauthorized source',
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

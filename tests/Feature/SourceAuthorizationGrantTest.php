<?php

use App\Enums\SourceAuthorizationGrantStatus;
use App\Exceptions\SourceAuthorizationGrantTransitionException;
use App\Models\AccountingRound;
use App\Models\DataSource;
use App\Models\RoleAssignment;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationGrantEvent;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceOwner;
use App\Models\User;
use App\Services\SourceAuthorizationGrantService;
use App\View\Components\Layout\Sidebar;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function sourceAuthorizationActiveRound(User $creator): AccountingRound
{
    return AccountingRound::query()->create([
        'round_id' => (string) str()->uuid(),
        'country_code' => config('health_financing.instance.country_code'),
        'name' => 'Navigation test round',
        'purpose' => 'Exercise round-scoped navigation.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'status' => 'OPEN',
        'created_by_user_id' => $creator->id,
        'opened_at' => now(),
    ]);
}

test('an administrator can create a draft source authorization grant in Livewire', function () {
    $administrator = User::factory()->administrator()->create();
    $owner = SourceOwner::factory()->create();
    $dataSource = DataSource::factory()->create(['source_owner_id' => $owner->id]);
    $submitter = User::factory()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.authorization-grants.index')
        ->set('dataSourceId', $dataSource->id)
        ->set('sourceName', 'Ethiopia IFMIS health expenditure export')
        ->set('operations', ['access', 'staging', 'review'])
        ->set('authorizedUserIds', [$submitter->id])
        ->set('dataUsageTerms', 'Retain for seven years. Internal Ethiopia analytical reuse. No publication without owner clearance.')
        ->set('evidenceReference', 'Grant agreement GRANT-001')
        ->set('effectiveFrom', '2024-01-01')
        ->set('effectiveUntil', '2026-12-31')
        ->call('createGrant')
        ->assertHasNoErrors()
        ->assertSet('message', 'Source-data authorization grant draft created.')
        ->assertDispatched('grant-created');

    $grant = SourceAuthorizationGrant::query()->firstOrFail();

    expect($grant->status)->toBe(SourceAuthorizationGrantStatus::Draft)
        ->and($grant->source_wide)->toBeTrue()
        ->and($grant->concepts)->toBe([])
        ->and($grant->country_code)->toBe('ETH')
        ->and($grant->data_source_id)->toBe($dataSource->id)
        ->and($grant->source_owner_id)->toBe($owner->id)
        ->and($grant->data_usage_terms)->toBe('Retain for seven years. Internal Ethiopia analytical reuse. No publication without owner clearance.')
        ->and($grant->authorizedUsers()->whereKey($submitter->id)->exists())->toBeTrue()
        ->and(SourceAuthorizationGrantEvent::query()->where('event_type', 'grant_created')->exists())->toBeTrue();
});

test('the grant creation page does not request reporting dimensions', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)->get(route('administration.authorization-grants.create'))
        ->assertSuccessful()
        ->assertDontSee('id="grant-periods"', false)
        ->assertDontSee('id="grant-concepts"', false)
        ->assertDontSee('id="grant-geographies"', false)
        ->assertSee('all data from this source');
});

test('the grant form marks supporting evidence as required', function () {
    $administrator = User::factory()->administrator()->create();
    $html = $this->actingAs($administrator)->get(route('administration.authorization-grants.create'))
        ->assertSuccessful()->getContent();
    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);

    expect($xpath->query('//input[@id="evidence-reference"][@required]')->length)->toBe(1)
        ->and($xpath->query('//label[@for="evidence-reference"]//span[contains(text(), "(required)")]')->length)->toBe(1);
});

test('the grant form rejects missing supporting evidence', function () {
    $administrator = User::factory()->administrator()->create();
    $source = DataSource::factory()->create();

    Livewire::actingAs($administrator)->test('pages::administration.authorization-grants.index')
        ->set('dataSourceId', $source->id)->set('grantName', 'Source-wide authorization')
        ->set('authorizedUserIds', [$administrator->id])
        ->set('dataUsageTerms', 'Internal collection and access.')
        ->call('createGrant')->assertHasErrors(['evidenceReference' => 'required']);

    expect(SourceAuthorizationGrant::query()->count())->toBe(0);
});

test('a draft grant can be created before its source system has an active pipeline', function () {
    $administrator = User::factory()->administrator()->create();
    $dataSource = DataSource::factory()->create();

    $grant = app(SourceAuthorizationGrantService::class)->create($administrator, [
        'data_source_id' => $dataSource->id,
        'name' => 'IFMIS authorization draft',
        'concepts' => ['total_health_expenditure'],
        'periods' => ['FY 2024/25'],
        'geographies' => ['national'],
        'operations' => ['staging'],
        'authorized_user_ids' => [$administrator->id],
        'data_usage_terms' => 'Internal use.',
        'evidence_reference' => 'Grant agreement GRANT-002',
        'effective_from' => '2024-01-01',
        'effective_until' => '2026-12-31',
    ]);

    expect($grant->status)->toBe(SourceAuthorizationGrantStatus::Draft);
    expect(fn () => app(SourceAuthorizationGrantService::class)->submitForReview($grant, $administrator))
        ->toThrow(ValidationException::class);
});

test('a grant cannot enter review without supporting evidence', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id]);
    $grant->update(['evidence_reference' => null]);
    SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id,
        'status' => 'ACTIVE',
    ]);

    expect(fn () => app(SourceAuthorizationGrantService::class)->submitForReview($grant, $administrator))
        ->toThrow(ValidationException::class);

    expect($grant->fresh()->status)->toBe(SourceAuthorizationGrantStatus::Draft);
});

test('a grant cannot be revoked without a reason', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'created_by_user_id' => $administrator->id,
        'status' => SourceAuthorizationGrantStatus::Active,
    ]);

    expect(fn () => app(SourceAuthorizationGrantService::class)->revoke($grant, $administrator, '   '))
        ->toThrow(ValidationException::class);
});

test('a source authorization grant follows the governed lifecycle', function () {
    $administrator = User::factory()->administrator()->create();
    $approver = User::factory()->administrator()->create();
    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'actions' => ['approve:grant'],
    ]);
    $grant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id]);
    SourceIngestionPipeline::factory()->create([
        'data_source_id' => $grant->data_source_id,
        'status' => 'ACTIVE',
    ]);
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
    $administrator = User::factory()->administrator()->create();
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
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants')
        ->assertSuccessful()
        ->assertSee('Grant register')
        ->assertSee('Notifications')
        ->assertSee('Guidance &amp; Reference', false)
        ->assertSee('English')
        ->assertSee('French')
        ->assertSeeHtml('wire:navigate');

    $this->actingAs(User::factory()->create())
        ->get('/administration/authorization-grants')
        ->assertForbidden();
});

test('authorization creation and provider management have separate route-backed workflows', function () {
    $administrator = User::factory()->administrator()->create();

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
        ->assertSee('Providers')
        ->assertSee('Add provider')
        ->assertDontSee('Grant register');

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants')
        ->assertSuccessful()
        ->assertDontSee('Manage providers');
});

test('grant creation presents provider as a readonly field', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants/create')
        ->assertSuccessful()
        ->assertSee('id="grant-provider"', false)
        ->assertSee('Provider')
        ->assertSee('readonly', false)
        ->assertSee('The date this grant becomes valid.')
        ->assertSee('Leave empty for an open-ended grant with no expiry date.')
        ->assertSee('md:col-span-2', false)
        ->assertDontSee('Derived from source system');
});

test('system submenus follow setup dependency order', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants')
        ->assertSuccessful()
        ->assertSeeInOrder([
            'Source datasets',
            'Source-of-record decisions',
            'SHA accounts',
            'Derived indicators',
            'Reference inputs',
            'Access control',
            'Users',
            'Roles',
            'Authorization & audit',
            'Reference catalogues',
            'Domain concepts',
            'Geographies',
            'Reporting periods',
            'Sources & ingestion',
            'Provider types',
            'Providers',
            'Source systems',
            'Ingestion pipelines',
            'Source authorization grants',
            'Presentation & exports',
            'SDMX mapping profiles',
            'WHO GHED profiles',
        ])
        ->assertSee('aria-label="Toggle Sources submenu"', false)
        ->assertSee('aria-controls="sidebar-sources-children"', false)
        ->assertSee('aria-label="Toggle Reference catalogues submenu"', false)
        ->assertSee('M12 15.5a3.5', false)
        ->assertSee('aria-controls="sidebar-system-reference-catalogues-children"', false)
        ->assertSee('aria-label="Toggle Sources &amp; ingestion submenu"', false)
        ->assertSee('aria-controls="sidebar-system-sources-ingestion-children"', false)
        ->assertSee('aria-label="Toggle Access control submenu"', false)
        ->assertSee('aria-controls="sidebar-system-access-children"', false)
        ->assertSee('aria-label="Toggle Presentation &amp; exports submenu"', false)
        ->assertSee('aria-controls="sidebar-system-presentation-exports-children"', false);
});

test('supporting reference registries share one permission-filtered system group', function () {
    $administrator = User::factory()->administrator()->create();
    $this->actingAs($administrator);

    $groups = collect(app(Sidebar::class)->systemGroups);
    $references = $groups->firstWhere('label', 'Reference catalogues');
    $sources = $groups->firstWhere('label', 'Sources');

    expect(collect($references['children'])->pluck('label')->all())->toBe([
        'Domain concepts', 'Geographies', 'Reporting periods', 'Provider types',
    ])->and(collect($sources['children'])->pluck('label')->all())->not->toContain('Provider types');

    $this->get(route('administration.reporting-periods'))
        ->assertSuccessful()
        ->assertSee('aria-label="Toggle Reference catalogues submenu"', false);
});

test('the system submenus auto-expand for the active section', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/ingestion-pipelines')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'system-sources-ingestion\') expanded = false"', false)
        ->assertSee('x-data="{ expanded: false }" @sidebar-menu-open.window="if ($event.detail !== \'system-access\') expanded = false"', false);

    $this->actingAs($administrator)
        ->get('/administration/roles')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: false }" @sidebar-menu-open.window="if ($event.detail !== \'system-sources-ingestion\') expanded = false"', false)
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'system-access\') expanded = false"', false);

    $this->actingAs($administrator)
        ->get('/administration/sdmx-mapping-profiles')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'system-presentation-exports\') expanded = false"', false)
        ->assertSee('System')
        ->assertSee('Presentation &amp; exports', false)
        ->assertSee('SDMX mapping profiles');
});

test('parent product menus stay expanded on nested create routes', function () {
    $administrator = User::factory()->administrator()->create();
    $round = sourceAuthorizationActiveRound($administrator);

    $this->actingAs($administrator)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/statistical-accounts/create')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'statistical-accounts\') expanded = false"', false)
        ->assertSee('data-sidebar-link data-sidebar-active-paths', false)
        ->assertSee('aria-current="page"', false);

    $response = $this->actingAs($administrator)
        ->get('/workspace/indicators/contracts/create')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'indicators\') expanded = false"', false)
        ->assertSee('data-sidebar-link data-sidebar-active-paths', false)
        ->assertSee('aria-current="page"', false);

    expect($response->getContent())
        ->toMatch('~href="/workspace/indicators/contracts"[^>]+aria-current="page"[^>]+sidebar-submenu-link-active~')
        ->not->toMatch('~href="/workspace/indicators/catalogue"[^>]+aria-current="page"~');

    $this->actingAs($administrator)
        ->get('/workspace/simulator/runs/create')
        ->assertSuccessful()
        ->assertSee('x-data="{ expanded: true }" @sidebar-menu-open.window="if ($event.detail !== \'simulator\') expanded = false"', false)
        ->assertSee('data-sidebar-link data-sidebar-active-paths', false)
        ->assertSee('aria-current="page"', false);
});

test('base product routes highlight their default sidebar children', function () {
    $administrator = User::factory()->administrator()->create();
    $round = sourceAuthorizationActiveRound($administrator);

    $this->actingAs($administrator)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/sources/cross-walks')
        ->assertSee('aria-current="page"', false);

    $this->actingAs($administrator)
        ->get('/workspace/simulator')
        ->assertSee('aria-current="page"', false);
});

test('data provider management is limited to its permission', function () {
    $this->actingAs(User::factory()->administrator()->create())
        ->get('/administration/data-providers')
        ->assertSuccessful()
        ->assertSee('Add provider');

    $this->actingAs(User::factory()->create())
        ->get('/administration/data-providers')
        ->assertForbidden();
});

test('the grant register filters and paginates results through Livewire URL state', function () {
    $administrator = User::factory()->administrator()->create();
    SourceAuthorizationGrant::factory()->count(15)->create([
        'status' => SourceAuthorizationGrantStatus::Active,
        'name' => 'Target source supporting entry',
    ]);
    SourceAuthorizationGrant::factory()->create([
        'status' => SourceAuthorizationGrantStatus::Active,
        'name' => 'Target source register entry',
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
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.authorization-grants.index')
        ->assertSee('Draft')
        ->assertSee('(0)')
        ->assertDontSee('D R A F T');
});

test('grant action links are not double-encoded', function () {
    $administrator = User::factory()->administrator()->create();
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
    $administrator = User::factory()->administrator()->create();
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
    $administrator = User::factory()->administrator()->create();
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
    $administrator = User::factory()->administrator()->create();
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

test('the grant form identifies source users operations and terms', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/authorization-grants/create')
        ->assertSuccessful()
        ->assertSee('Source system')
        ->assertDontSee('Select owner')
        ->assertSee('Data usage terms')
        ->assertSee('Describe retention requirements, permitted reuse, and conditions for publishing or sharing the data or derived outputs.')
        ->assertDontSee('Revocation contact')
        ->assertSee('Choose the actions this grant allows.')
        ->assertSeeInOrder(['Authorized users', 'Permitted operations'])
        ->assertSeeInOrder(['Permitted operations', '</fieldset>', 'Choose the actions this grant allows.'])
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
        'data_usage_terms' => 'Retention, reuse, and publication are restricted.',
        'effective_from' => '2024-01-01',
        'effective_until' => '2026-12-31',
    ]))->toThrow(AuthorizationException::class);

    $administrator = User::factory()->administrator()->create();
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
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create(['created_by_user_id' => $administrator->id]);

    expect(fn () => app(SourceAuthorizationGrantService::class)->activate($grant, $administrator))
        ->toThrow(SourceAuthorizationGrantTransitionException::class);
});

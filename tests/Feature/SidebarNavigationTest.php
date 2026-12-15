<?php

use App\Models\User;

test('the sidebar presents the reorganized navigation for administrators', function () {
    $this->actingAs(User::factory()->administrator()->create())
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSeeInOrder([
            'Data lake', 'Collected datasets', 'Data processing', 'Built-in pipelines', 'Custom workflows',
            'Data warehouse', 'Catalogue', 'Applications', 'NHA', 'Dashboard', 'Tables',
            'System', 'Access control', 'Users', 'Roles', 'Authorization & audit',
            'Reference catalogues', 'Domain concepts', 'Geographies', 'Reporting periods', 'Provider types',
            'Sources', 'Providers', 'Source systems', 'Authorization grants', 'Ingestion pipelines',
        ])
        ->assertSee('href="'.route('applications.nha.dashboard', [], false).'"', false)
        ->assertSee('href="'.route('applications.nha.tables', [], false).'"', false)
        ->assertDontSee('href="/applications/nha/report"', false)
        ->assertDontSee('href="'.route('workspace.sha.accounts', [], false).'"', false)
        ->assertDontSee('HSA')
        ->assertDontSee('data-sidebar-context', false)
        ->assertDontSee('data-release-summary', false)
        ->assertDontSee('sidebar-system-presentation-exports-children', false);
});

test('the legacy dataset-only NHA report and exports are unavailable', function () {
    $this->actingAs(User::factory()->administrator()->create());

    $this->get('/applications/nha/report')->assertNotFound();
    $this->get('/applications/nha/report/1/csv')->assertNotFound();
    $this->get('/applications/nha/report/1/pdf')->assertNotFound();
});

test('sidebar navigation respects existing permissions', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('href="'.route('processing.workflows.index', [], false).'"', false)
        ->assertDontSee('sidebar-system-access-children', false)
        ->assertDontSee('href="'.route('workspace.sha.accounts', [], false).'"', false)
        ->assertDontSee('sidebar-applications-nha-children', false)
        ->assertDontSee('HSA');
});

test('direct navigation marks the current workspace as active', function () {
    $response = $this->actingAs(User::factory()->administrator()->create())
        ->get(route('processing.pipelines.index'))
        ->assertSuccessful();

    expect($response->getContent())->toMatch('~href="'.preg_quote(route('processing.pipelines.index', [], false), '~').'"[^>]*data-sidebar-direct-link[^>]*aria-current="page"~');

    $workflowPage = $this->get(route('processing.workflows.index'))->assertSuccessful();
    expect($workflowPage->getContent())->toMatch('~href="'.preg_quote(route('processing.workflows.index', [], false), '~').'"[^>]*data-sidebar-direct-link[^>]*aria-current="page"~');
});

test('data foundation pages use the canonical layer names', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)->get(route('warehouse.datasets.index'))
        ->assertSuccessful()->assertSee('Data lake')->assertSee('Collected datasets');

    $this->actingAs($administrator)->get(route('exchange.datasets.index'))
        ->assertSuccessful()->assertSee('Data warehouse')->assertSee('Dataset catalogue');

    $this->actingAs($administrator)->get(route('processing.workflows.index'))
        ->assertSuccessful()->assertSee('Data lake inputs')->assertSee('Custom workflows');
});

test('dataset journeys use paths matching their data layer', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)->get('/data-lake/datasets')
        ->assertSuccessful()->assertSee('Collected datasets');
    $this->get('/data-lake/datasets/create')->assertSuccessful()->assertSee('Collect');
    $this->get('/data-warehouse/datasets')->assertSuccessful()->assertSee('Dataset catalogue');
    $this->get('/data-warehouse/reviews')->assertSuccessful()->assertSee('Admission reviews');

    $this->get(route('dashboard'))
        ->assertSee('href="/data-lake/datasets"', false)
        ->assertSee('href="/data-warehouse/datasets"', false);
});

test('legacy dataset links redirect to the appropriate layer and retain query parameters', function (string $old, string $new) {
    $this->actingAs(User::factory()->administrator()->create())
        ->get($old.'?from=bookmark')
        ->assertRedirect($new.'?from=bookmark');
})->with([
    ['/warehouse/datasets', '/data-lake/datasets'],
    ['/warehouse/datasets/create', '/data-lake/datasets/create'],
    ['/warehouse/datasets/7', '/data-lake/datasets/7'],
    ['/warehouse/datasets/7/download', '/data-lake/datasets/7/download'],
    ['/exchange/datasets', '/data-warehouse/datasets'],
    ['/exchange/datasets/7', '/data-warehouse/datasets/7'],
    ['/exchange/datasets/7/export', '/data-warehouse/datasets/7/export'],
    ['/exchange/reviews', '/data-warehouse/reviews'],
    ['/exchange/reviews/7', '/data-warehouse/reviews/7'],
]);

test('legacy dataset links require authentication', function () {
    $this->get('/warehouse/datasets/7/download')->assertRedirect(route('login'));
    $this->get('/exchange/datasets/7/export')->assertRedirect(route('login'));
});

test('legacy detail links retain query parameters that share the path parameter name', function (string $old, string $new) {
    $this->actingAs(User::factory()->administrator()->create())
        ->get($old)
        ->assertRedirect($new);
})->with([
    ['/warehouse/datasets/7?version=2', '/data-lake/datasets/7?version=2'],
    ['/exchange/datasets/7/export?dataset=2', '/data-warehouse/datasets/7/export?dataset=2'],
    ['/exchange/reviews/7?review=2', '/data-warehouse/reviews/7?review=2'],
]);

test('legacy links retain encoded path segments and repeated query parameters', function () {
    $this->actingAs(User::factory()->administrator()->create())
        ->get('/exchange/datasets/7%3Fx%3D1?tag=a&tag=b')
        ->assertRedirect('/data-warehouse/datasets/7%3Fx%3D1?tag=a&tag=b');
});

<?php

use App\Models\User;

test('the sidebar presents the reorganized navigation for administrators', function () {
    $this->actingAs(User::factory()->administrator()->create())
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSeeInOrder([
            'Data lake', 'Collected datasets', 'Data processing', 'Workflows & runs',
            'Data warehouse', 'Catalogue', 'Applications', 'NHA', 'HSA', 'Unavailable',
            'System', 'Access control', 'Users', 'Roles', 'Authorization & audit',
            'Reference catalogues', 'Domain concepts', 'Geographies', 'Sources',
            'Provider types', 'Providers', 'Source systems', 'Authorization grants', 'Ingestion pipelines',
        ])
        ->assertSee('href="'.route('workspace.sha.accounts', [], false).'"', false)
        ->assertDontSee('data-sidebar-context', false)
        ->assertDontSee('data-release-summary', false)
        ->assertDontSee('sidebar-system-presentation-exports-children', false);
});

test('sidebar navigation respects existing permissions', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertDontSee('sidebar-system-access-children', false)
        ->assertDontSee('href="'.route('workspace.sha.accounts', [], false).'"', false)
        ->assertSee('HSA');
});

test('direct navigation marks the current workspace as active', function () {
    $response = $this->actingAs(User::factory()->administrator()->create())
        ->get(route('processing.workflows.index'))
        ->assertSuccessful();

    expect($response->getContent())->toMatch('~href="'.preg_quote(route('processing.workflows.index', [], false), '~').'"[^>]*data-sidebar-direct-link[^>]*aria-current="page"~');
});

test('data foundation pages use the canonical layer names', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)->get(route('warehouse.datasets.index'))
        ->assertSuccessful()->assertSee('Data lake')->assertSee('Collected datasets');

    $this->actingAs($administrator)->get(route('exchange.datasets.index'))
        ->assertSuccessful()->assertSee('Data warehouse')->assertSee('Dataset catalogue');

    $this->actingAs($administrator)->get(route('processing.workflows.index'))
        ->assertSuccessful()->assertSee('grant-backed data lake versions');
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

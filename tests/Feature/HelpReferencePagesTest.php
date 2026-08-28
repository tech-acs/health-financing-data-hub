<?php

use App\Models\IchaCode;
use App\Models\User;
use Livewire\Livewire;

test('help references require authentication', function (string $routeName) {
    $this->get(route($routeName, absolute: false))
        ->assertRedirect(route('login', absolute: false));
})->with([
    'How the Data Hub Works' => 'help.how-the-data-hub-works',
    'SHA 2011 primer' => 'help.sha-2011-primer',
    'ICHA codes' => 'help.icha-codes',
]);

test('authenticated users can open the How the Data Hub Works reference', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('help.how-the-data-hub-works', absolute: false))
        ->assertSuccessful()
        ->assertSee('How the Data Hub Works')
        ->assertSee('Data Hub artifact pipeline')
        ->assertSee('Intake validation')
        ->assertSee('QUARANTINED')
        ->assertSee('Source-of-record decision')
        ->assertSee('Canonical SHA facts')
        ->assertSee('Accounting round')
        ->assertSee('Reconciliation and quality')
        ->assertSee('Release manifest')
        ->assertSee('Release outputs')
        ->assertSee('MODELED / PROJECTED')
        ->assertSee('What enters')
        ->assertSee('What happens')
        ->assertSee('What can block progress')
        ->assertDontSee('Gate or return path')
        ->assertSee(route('help.sha-2011-primer'), false)
        ->assertSee(route('help.icha-codes'), false)
        ->assertSee('Documentation')
        ->assertDontSee('Report an issue');
});

test('the help menu exposes the guide and keeps documentation unavailable', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dashboard', absolute: false))
        ->assertSuccessful()
        ->assertSee('Guide')
        ->assertSee('Getting started')
        ->assertSee('Health Financing Data Hub Workflow Guide')
        ->assertSee('Register and authorize sources')
        ->assertSee('Validate and stage the source')
        ->assertSee('Approve and publish the release')
        ->assertSee('What to do')
        ->assertSee('Register the provider and source.')
        ->assertSee('Submit source evidence')
        ->assertSee('Workspace unavailable');
});

test('authenticated users can open both help references from the help menu', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('help.sha-2011-primer', absolute: false))
        ->assertSuccessful()
        ->assertSee('SHA 2011 Primer')
        ->assertSee('One expenditure, three connected views')
        ->assertSee('HC x HF')
        ->assertSee(route('help.icha-codes'), false)
        ->assertSee('Documentation')
        ->assertDontSee('Report an issue');

    $this->actingAs($user)
        ->get(route('help.icha-codes', absolute: false))
        ->assertSuccessful()
        ->assertSee('ICHA Codes')
        ->assertSee('Supported catalogue')
        ->assertSee(route('help.sha-2011-primer'), false);
});

test('the ICHA catalogue shows all supported verified codes', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::help.icha-codes.index')
        ->assertSee(IchaCode::query()->count().' codes')
        ->assertSee('HC.1.3')
        ->assertSee('Outpatient curative care')
        ->assertSee('HP.3.1')
        ->assertSee('HF.1.1')
        ->assertSee('FS.7.2.1.1');
});

test('users can search ICHA codes by code or description', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::help.icha-codes.index')
        ->set('search', 'Outpatient curative')
        ->assertSee('HC.1.3')
        ->assertDontSee('HC.1.2')
        ->set('search', 'FS.7.2.1.1')
        ->assertSee('Direct bilateral aid in goods')
        ->assertDontSee('Outpatient curative care');
});

test('users can filter ICHA codes by classification and clear empty results', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::help.icha-codes.index')
        ->set('dimension', 'HP')
        ->assertSee('HP.1')
        ->assertDontSee('HC.1')
        ->set('search', 'not-a-real-icha-code')
        ->assertSee('No matching ICHA codes')
        ->call('clearFilters')
        ->assertSet('search', '')
        ->assertSet('dimension', 'all')
        ->assertSee('HC.1');
});

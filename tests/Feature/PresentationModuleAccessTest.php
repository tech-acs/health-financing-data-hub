<?php

use App\Enums\PresentationAccessLevel;
use App\Models\AuthorizationEvent;
use App\Models\PresentationModuleSetting;
use App\Models\User;
use Livewire\Livewire;

test('presentation modules are enabled for guests by default', function () {
    $this->get('/policy-dashboard')
        ->assertSuccessful()
        ->assertSee('Executive Policy Dashboard')
        ->assertSee('Indicator Data Explorer');
});

test('an administrator can make a module authenticated and audit the change', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.presentation-modules.index')
        ->set('accessLevels.executive-policy-dashboard', 'authenticated')
        ->call('save')
        ->assertHasNoErrors();

    expect(PresentationModuleSetting::query()->where('module', 'executive-policy-dashboard')->value('access_level'))->toBe(PresentationAccessLevel::Authenticated);

    auth()->logout();
    $this->get('/')->assertDontSee('Executive Policy Dashboard');
    $this->get('/policy-dashboard')->assertRedirectToRoute('login');
    $this->actingAs($administrator)->get('/policy-dashboard')->assertSuccessful();

    expect(AuthorizationEvent::query()->where('event_type', 'presentation_module_updated')->exists())->toBeTrue();
});

test('a user with the module permission can access an authenticated module', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('view executive policy dashboard');
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.presentation-modules.index')
        ->set('accessLevels.executive-policy-dashboard', 'authenticated')
        ->call('save');

    $this->actingAs($user)->get('/policy-dashboard')->assertSuccessful();
});

test('an authenticated module requires its dedicated permission', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.presentation-modules.index')
        ->set('accessLevels.executive-policy-dashboard', 'authenticated')
        ->call('save');

    $this->actingAs(User::factory()->create())
        ->get('/policy-dashboard')
        ->assertForbidden();
});

test('disabled modules are hidden from the public navigation and return not found', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.presentation-modules.index')
        ->set('enabled.executive-policy-dashboard', false)
        ->call('save');

    expect(PresentationModuleSetting::query()->where('module', 'executive-policy-dashboard')->value('enabled'))->toBeFalse();
    auth()->logout();
    $this->get('/')->assertDontSee('Executive Policy Dashboard');
    $this->get('/policy-dashboard')->assertNotFound();
});

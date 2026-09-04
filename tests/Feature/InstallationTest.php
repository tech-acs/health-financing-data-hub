<?php

use App\Models\ApplicationInstance;
use App\Models\DataSource;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

beforeEach(function (): void {
    User::query()->delete();
    ApplicationInstance::query()->delete();
});

test('an uninstalled application exposes only the setup page', function () {
    $this->get('/setup')
        ->assertSuccessful()
        ->assertSee('Set up this Data Hub')
        ->assertSee('class="flex justify-end border-t border-border pt-6"', false);
    $this->get('/dashboard')->assertRedirectToRoute('installation.create');
    $this->getJson('/api/v1/product-contract?country=ETH')->assertServiceUnavailable();
});

test('setup creates immutable country identity and the first administrator', function () {
    $response = $this->post('/setup', [
        'country_code' => 'GHA',
        'instance_name' => 'Ghana Hub',
        'default_locale' => 'en',
        'timezone' => 'Africa/Accra',
        'currency_code' => 'GHS',
        'fiscal_year_start_month' => 7,
        'name' => 'First Administrator',
        'email' => 'admin@ghana.test',
        'password' => 'password-password',
        'password_confirmation' => 'password-password',
    ]);

    $response->assertRedirectToRoute('dashboard');
    $administrator = User::query()->where('email', 'admin@ghana.test')->firstOrFail();

    $this->assertAuthenticatedAs($administrator);
    expect($administrator->email_verified_at)->not->toBeNull();

    $this->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('Workspace overview');

    $instance = ApplicationInstance::query()->firstOrFail();
    expect($instance->country_code)->toBe('GHA')
        ->and($instance->timezone)->toBe('Africa/Accra')
        ->and($instance->currency_code)->toBe('GHS')
        ->and(Hash::check('password-password', User::query()->firstOrFail()->password))->toBeTrue();

    expect(DataSource::query()->count())->toBe(0);

    $this->get('/setup')->assertNotFound();
    $this->post('/setup', [
        'country_code' => 'ETH',
        'default_locale' => 'en',
        'timezone' => 'UTC',
        'name' => 'Second Administrator',
        'email' => 'second@example.test',
        'password' => 'password-password',
        'password_confirmation' => 'password-password',
    ])->assertNotFound();
});

test('country identity cannot be changed after installation', function () {
    $instance = ApplicationInstance::create([
        'instance_id' => (string) str()->uuid(),
        'country_code' => 'ETH',
        'default_locale' => 'en',
        'timezone' => 'UTC',
        'currency_code' => 'ETB',
        'installed_at' => now(),
    ]);

    expect(fn () => $instance->update(['country_code' => 'GHA']))
        ->toThrow(LogicException::class);
});

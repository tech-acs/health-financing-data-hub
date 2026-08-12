<?php

use App\Models\AccessDecision;
use App\Models\User;

test('an authenticated Ethiopia user receives an Ethiopia-scoped session', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    expect(session('country_scope'))->toBe('ETH');

    $this->get('/dashboard')->assertSuccessful();

    $decision = AccessDecision::query()->latest('id')->first();

    expect($decision)
        ->not->toBeNull()
        ->and($decision->decision)->toBe('allowed')
        ->and($decision->country_code)->toBe('ETH')
        ->and($decision->user_id)->toBe($user->id);
});

test('a user without Ethiopia authorization is denied before workspace access', function () {
    $user = User::factory()->create(['country_code' => 'UGA']);

    $this->actingAs($user)->get('/dashboard')->assertForbidden();

    $decision = AccessDecision::query()->latest('id')->first();

    expect($decision)
        ->not->toBeNull()
        ->and($decision->decision)->toBe('denied')
        ->and($decision->reason)->toBe('country_not_authorized')
        ->and($decision->user_id)->toBe($user->id);
});

test('a user with no country scope is denied before workspace access', function () {
    $user = User::factory()->create(['country_code' => null]);

    $this->actingAs($user)->get('/workspace/scorecard')->assertForbidden();

    $decision = AccessDecision::query()->latest('id')->first();

    expect($decision)
        ->not->toBeNull()
        ->and($decision->decision)->toBe('denied')
        ->and($decision->reason)->toBe('country_scope_missing')
        ->and($decision->user_id)->toBe($user->id);
});

test('the authenticated workspace has no route for another country scope', function () {
    $this->actingAs(User::factory()->create())
        ->get('/workspace/uga/scorecard')
        ->assertNotFound();
});

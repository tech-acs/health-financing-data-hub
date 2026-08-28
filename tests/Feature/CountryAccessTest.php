<?php

use App\Models\AccessDecision;
use App\Models\SourceSubmission;
use App\Models\User;

test('an authenticated Ethiopia user receives an Ethiopia-scoped session', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    expect(session('country_scope'))->toBe('ETH');

    $this->get('/dashboard')->assertSuccessful();

    $decision = AccessDecision::query()->withoutInstanceScope()->latest('id')->first();

    expect($decision)
        ->not->toBeNull()
        ->and($decision->decision)->toBe('allowed')
        ->and($decision->country_code)->toBe('ETH')
        ->and($decision->user_id)->toBe($user->id);
});

test('a user without Ethiopia authorization is denied before workspace access', function () {
    $user = User::factory()->create(['country_code' => 'UGA']);

    $this->actingAs($user)->get('/dashboard')->assertForbidden();

    $decision = AccessDecision::query()->withoutInstanceScope()->latest('id')->first();

    expect($decision)
        ->not->toBeNull()
        ->and($decision->decision)->toBe('denied')
        ->and($decision->reason)->toBe('country_not_authorized')
        ->and($decision->user_id)->toBe($user->id);
});

test('a user with no country scope is denied before workspace access', function () {
    $user = User::factory()->create(['country_code' => null]);

    $this->actingAs($user)->get('/workspace/release-outputs')->assertForbidden();

    $decision = AccessDecision::query()->withoutInstanceScope()->latest('id')->first();

    expect($decision)
        ->not->toBeNull()
        ->and($decision->decision)->toBe('denied')
        ->and($decision->reason)->toBe('country_scope_missing')
        ->and($decision->user_id)->toBe($user->id);
});

test('the authenticated workspace has no route for another country scope', function () {
    $this->actingAs(User::factory()->create())
        ->get('/workspace/uga/release-outputs')
        ->assertNotFound();
});

test('country-owned models are globally scoped to the current instance', function () {
    $ethiopiaSubmission = SourceSubmission::factory()->create(['country_code' => 'ETH']);
    $ugandaSubmission = SourceSubmission::factory()->create(['country_code' => 'UGA']);

    expect(SourceSubmission::query()->pluck('id')->all())
        ->toContain($ethiopiaSubmission->id)
        ->not->toContain($ugandaSubmission->id)
        ->and(SourceSubmission::query()->withoutInstanceScope()->pluck('id')->all())
        ->toContain($ugandaSubmission->id);
});

<?php

use App\Models\User;

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertSuccessful()
        ->assertSee('Sign in to the Data Hub')
        ->assertSee('Continue your work across source data, SHA 2011 accounts, and governed publication.')
        ->assertSee('Need an account?');
});

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertSuccessful()
        ->assertSee('Create your Data Hub account')
        ->assertSee('Set up your account to participate in governed health-financing data work.')
        ->assertSee('Already registered?');
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('users cannot authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});
